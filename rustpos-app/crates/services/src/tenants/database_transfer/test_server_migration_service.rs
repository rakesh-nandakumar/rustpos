//! `App\Services\Tenancy\DatabaseTransfer\TestServerMigrationService`: Master Control → tenant →
//! "Migrate to test server".
//!
//! Replaces one business's data on the test server (the `test_instance` connection) with a copy of
//! its live data. Nothing else on the test server is touched: its other businesses, its users, its
//! platform settings, permissions, Master Control admins and schema all stay as they are.
//!
//! - The business is matched on the test server by its slug. It is created if it isn't there, and
//!   otherwise its `tenants` row is updated from live and keeps its test-server id.
//! - Its business rows on the test server are deleted and live's inserted, by the same definition
//!   of a business's data and the same code as "Import database".
//! - Everything on the test server happens in one transaction. Live is only read, inside one.
//!
//! The test server's database must already have the tables, and must not be behind live: a table or
//! column with live data that it doesn't have is refused, rather than silently dropped.

use std::collections::BTreeMap;

use laravel::config::database::{ConnectionConfig, Source};
use laravel::db::{self, Driver, Values, col};

use super::refused;
use super::rows::{self, Row, Side, text};
use super::sql_archive::Tables;
use super::tenant_database_service::{self, safe_reason};
use super::transfer_schema::{Table, TransferSchema};
use crate::models::central::Tenant;
use crate::support::shared::{SHARED, TEST_INSTANCE};

/// The tables of the live database and those being made on the test server.
type Pair<'a> = (&'a BTreeMap<String, Table>, &'a mut BTreeMap<String, Table>);

pub const CONNECTION: &str = TEST_INSTANCE;

/// The confirm button stays locked this long; the server enforces it too.
pub const CONFIRM_SECONDS: u64 = 5;

/// Offered only on the live instance, with a separate test database configured: not when this code
/// runs on the test server.
pub fn available() -> bool {
    let connections = &laravel::config().database.connections;
    match (connections.get(SHARED), connections.get(CONNECTION)) {
        (Some(live), Some(test)) => {
            let (live, test) = (address(live), address(test));

            !test.database.is_empty() && live != test
        }
        _ => false,
    }
}

pub fn test_database_name() -> String {
    laravel::config()
        .database
        .connections
        .get(CONNECTION)
        .map(|test| address(test).database)
        .unwrap_or_default()
}

#[derive(PartialEq, Eq, Debug)]
struct Address {
    host: String,
    port: String,
    database: String,
}

/// Where a `mysql://user:password@host:port/database` URL leads, comparable.
fn address(config: &ConnectionConfig) -> Address {
    match &config.source {
        Source::Url(url) => parse(url),
        _ => parse(""),
    }
}

fn parse(url: &str) -> Address {
    let rest = url.split_once("://").map_or("", |(_, rest)| rest);
    let rest = rest.split(['?', '#']).next().unwrap_or_default();
    let (authority, database) = rest.split_once('/').unwrap_or((rest, ""));
    let host = authority.rsplit_once('@').map_or(authority, |(_, host)| host);
    let (host, port) = match host.rsplit_once(':') {
        Some((host, port)) if port.bytes().all(|byte| byte.is_ascii_digit()) => (host, port),
        _ => (host, "3306"),
    };
    let host = host.trim().to_lowercase();
    let host = if matches!(host.as_str(), "localhost" | "::1" | "[::1]" | "") {
        "127.0.0.1".to_owned()
    } else {
        host
    };

    Address {
        host,
        port: port.to_owned(),
        database: database.to_lowercase(),
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Migrated {
    pub tables: usize,
    pub rows: u64,
}

pub async fn migrate(tenant: &Tenant) -> laravel::Result<Migrated> {
    if !available() {
        return Err(refused(
            "Migrating to the test server is only available on the live instance.",
        ));
    }
    let live = Side::snapshot();
    let test = Side::named(CONNECTION);
    if !matches!(live.connection()?.driver(), Driver::MySql | Driver::MariaDb) {
        return Err(refused("Migrating to the test server needs MySQL."));
    }
    let unreachable = |error: laravel::Error| {
        tracing::error!(error = ?error, "Database transfer failed");

        refused(format!(
            "Cannot connect to the test database ({}). Check the T_DB_* settings in .env.",
            test_database_name()
        ))
    };
    // Settings can alias (localhost and 127.0.0.1, a socket). Ask the servers themselves.
    if identity(&test).await.map_err(unreachable)? == identity(&live).await? {
        return Err(refused(
            "The test connection points at the live database. Nothing was changed.",
        ));
    }

    tenant_database_service::with_tenant_lock(tenant.id, false, None, async || run(&live, &test, tenant.id).await).await
}

async fn identity(side: &Side) -> laravel::Result<Vec<rows::Row>> {
    let query = side
        .table("information_schema.schemata")
        .filter(col("schema_name").eq(db::raw!("DATABASE()")));
    let selected = [
        db::raw!("HEX(@@hostname)"),
        db::raw!("HEX(CAST(@@port AS CHAR))"),
        db::raw!("HEX(DATABASE())"),
    ];
    let found = query.select(selected).get::<crate::support::raw_row::TextRow>().await?;

    Ok(found
        .into_iter()
        .map(|row| {
            row.0
                .into_iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), value.map(String::into_bytes)))
                .collect()
        })
        .collect())
}

async fn run(live: &Side, test: &Side, tenant_id: u64) -> laravel::Result<Migrated> {
    let outcome = copy(live, test, tenant_id).await;
    let (migrated, destination, old_users) = outcome.map_err(|error| {
        tracing::error!(error = ?error, "Database transfer failed");

        refused(format!(
            "Nothing was changed on the test server or on live. {}",
            safe_reason(&error)
        ))
    })?;
    forget_test_server_caches(test, destination, &old_users).await;

    Ok(migrated)
}

/// What was copied, the business's id on the test server and its users there before the copy.
async fn copy(live: &Side, test: &Side, tenant_id: u64) -> laravel::Result<(Migrated, u64, Vec<String>)> {
    // 1. Read live: one moment's view, no locks, nothing written.
    let live_schema = TransferSchema::load(live).await?;
    let (tenant_row, rows) = live
        .connection()?
        .transaction(async |_| {
            let tenant_row = tenant_row(live, tenant_id)
                .await?
                .ok_or_else(|| refused("This tenant no longer exists on live."))?;
            let rows = tenant_database_service::snapshot(&live_schema, tenant_id).await?;

            Ok((tenant_row, rows))
        })
        .await?;

    // 2. Write the test server.
    let test_schema = TransferSchema::load(test).await?;
    let (insert_schema, rows) = align(&live_schema, &test_schema, rows)?;

    let copied = test
        .connection()?
        .transaction(async |_| {
            let destination = destination_tenant(test, &tenant_row).await?;
            let old_users: Vec<String> = if test_schema.tables.contains_key("users") {
                let users = rows::get(test_schema.owned("users", destination)?, &["id".to_owned()]).await?;
                users
                    .iter()
                    .filter_map(|row| text(row, "id").map(str::to_owned))
                    .collect()
            } else {
                Vec::new()
            };
            let inserted =
                tenant_database_service::replace(&insert_schema, destination, &rows, Some(&test_schema)).await?;
            let migrated = Migrated {
                tables: insert_schema.tables.len(),
                rows: inserted,
            };

            Ok((migrated, destination, old_users))
        })
        .await?;

    Ok(copied)
}

/// Every column of the tenant's row.
async fn tenant_row(side: &Side, tenant_id: u64) -> laravel::Result<Option<Row>> {
    let columns = columns_of(side, "tenants").await?;
    let found = rows::get(side.table("tenants").filter(col("id").eq(tenant_id)), &columns).await?;

    Ok(found.into_iter().next())
}

async fn columns_of(side: &Side, table: &str) -> laravel::Result<Vec<String>> {
    let query = side
        .table("information_schema.columns")
        .filter(col("table_schema").eq(db::raw!("DATABASE()")))
        .filter(col("table_name").eq(table.to_owned()))
        .order_by(col("ordinal_position").asc());
    let columns = rows::get(query, &["column_name".to_owned()]).await?;

    Ok(columns
        .iter()
        .filter_map(|row| text(row, "column_name").map(str::to_owned))
        .collect())
}

/// Fits live's rows to the test server's tables: the schema to insert with (the test server's,
/// narrowed to the columns live has) and the rows, with none for a table that live doesn't have.
fn align(live: &TransferSchema, test: &TransferSchema, mut rows: Tables) -> laravel::Result<(TransferSchema, Tables)> {
    let filled = |table: &str, rows: &Tables| rows.get(table).is_some_and(|rows| !rows.is_empty());

    let mut missing = Vec::new();
    for (live_tables, test_tables) in [(&live.tables, &test.tables), (&live.references, &test.references)] {
        for (table, definition) in live_tables {
            if !filled(table, &rows) {
                continue;
            }
            let Some(there) = test_tables.get(table) else {
                missing.push(table.clone());
                continue;
            };
            for column in definition.columns.keys() {
                if !there.columns.contains_key(column) {
                    missing.push(format!("{table}.{column}"));
                }
            }
        }
    }
    if !missing.is_empty() {
        let shown = missing.len().min(8);
        let more = if missing.len() > shown {
            format!(" and {} more", missing.len() - shown)
        } else {
            String::new()
        };

        return Err(refused(format!(
            "The test server's database is behind live (it has no {}{more}). Deploy the same code to the test server and run \"php artisan migrate\" there, then try again.",
            missing[..shown].join(", ")
        )));
    }

    let mut insert = test.clone();
    let mut aligned = Tables::new();
    let pairs: [Pair; 2] = [
        (&live.tables, &mut insert.tables),
        (&live.references, &mut insert.references),
    ];
    for (live_tables, insert_tables) in pairs {
        for (table, definition) in insert_tables.iter_mut() {
            let Some(here) = live_tables.get(table) else {
                aligned.insert(table.clone(), Vec::new());
                continue;
            };
            let found = rows.swap_remove(table).unwrap_or_default();
            // Columns that only the test server has are left to their defaults.
            definition.columns.retain(|column, _| here.columns.contains_key(column));
            if let Some((anchor, _)) = &definition.anchor
                && !definition.columns.contains_key(anchor)
                && !found.is_empty()
            {
                return Err(refused(format!(
                    "{table} belongs to a business differently on live and on the test server. Deploy the same code to both, then try again."
                )));
            }
            let columns = &definition.columns;
            definition.fks.retain(|column, _| columns.contains_key(column));
            aligned.insert(table.clone(), found);
        }
    }

    Ok((insert, aligned))
}

/// The tenant's row on the test server, found by slug: updated from live if it is there (keeping
/// its test-server id), created if it is not. Returns its id there.
async fn destination_tenant(test: &Side, live_row: &Row) -> laravel::Result<u64> {
    let columns = columns_of(test, "tenants").await?;
    if columns.is_empty() {
        return Err(refused(
            "The test server's database has no tenants table. Run \"php artisan migrate\" on the test server first.",
        ));
    }
    let values = || {
        live_row
            .iter()
            .filter(|(column, _)| column.as_str() != "id" && columns.contains(column))
            .fold(Values::new(), |values, (column, value)| {
                tenant_database_service::set(values, column, value.as_deref())
            })
    };
    let live_id: u64 = text(live_row, "id")
        .and_then(|id| id.parse().ok())
        .ok_or_else(|| refused("This tenant no longer exists on live."))?;
    let slug = text(live_row, "slug").unwrap_or_default().to_owned();

    let found = rows::get(
        test.table("tenants").filter(col("slug").eq(slug)).lock_for_update(),
        &["id".to_owned()],
    )
    .await?;
    if let Some(id) = found.first().and_then(|row| text(row, "id")?.parse().ok()) {
        test.table("tenants").filter(col("id").eq(id)).update(values()).await?;
        return Ok(id);
    }
    // Keep live's id when it is free, so that both servers agree.
    if !test.table("tenants").filter(col("id").eq(live_id)).exists().await? {
        test.table("tenants").insert(values().set("id", live_id)).await?;
        return Ok(live_id);
    }

    Ok(test
        .table("tenants")
        .insert_get_id(values(), "id")
        .await?
        .unsigned_abs())
}

/// The test server caches this business's settings, entitlements and its users' permissions. When
/// that cache is the database store in the test database, those entries are dropped so that the
/// test server reads the new data at once. Best effort: any other store's entries expire on their
/// own.
async fn forget_test_server_caches(test: &Side, tenant_id: u64, users: &[String]) {
    let cleared: laravel::Result<()> = async {
        if !test.connection()?.schema().has_table("cache").await? {
            return Ok(());
        }
        let mut endings = vec![
            format!("tenant:{tenant_id}:settings"),
            format!("tenant:{tenant_id}:entitlements"),
        ];
        for user in users {
            endings.push(format!("user:{user}:permissions"));
            endings.push(format!("user:{user}:full_admin"));
        }
        let mut patterns: Vec<String> = endings.iter().map(|ending| format!("%{ending}")).collect();
        patterns.push(format!("%ai_recommendations:{tenant_id}:%"));
        for chunk in patterns.chunks(200) {
            let matches = chunk
                .iter()
                .map(|pattern| col("key").like(pattern.clone()))
                .reduce(|either, one| either | one);
            if let Some(matches) = matches {
                test.table("cache").filter(matches).delete().await?;
            }
        }

        Ok(())
    }
    .await;
    if let Err(error) = cleared {
        tracing::error!(error = ?error, "Database transfer failed");
    }
}

#[cfg(test)]
mod tests {
    use super::parse;

    #[test]
    fn two_urls_of_one_database_are_one_address() {
        let live = parse("mysql://app:secret@localhost/POS");
        assert_eq!(live, parse("mysql://other:p%40ss@127.0.0.1:3306/pos?ssl-mode=required"));
        assert_ne!(live, parse("mysql://app:secret@localhost:3307/pos"));
        assert_ne!(live, parse("mysql://app:secret@test.example.com/pos"));
    }
}
