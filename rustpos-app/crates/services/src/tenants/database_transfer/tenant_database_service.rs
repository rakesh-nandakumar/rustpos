//! `App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService`: exporting a business's data,
//! and replacing it with a file's, all of it or nothing.
//!
//! A replacement keeps the business's identity and address. The rows get new ids, and the data it
//! replaces is saved as a backup first.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::crypt;
use laravel::db::{Values, col, values};
use laravel::http::{IntoResponse, Response};
use laravel::model::create;
use laravel::str;
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::morphs::MORPH_TABLES;
use super::rows::{self, Row, Side, hex, text};
use super::sql_archive::{self, Archive, Tables, is_numeric};
use super::transfer_schema::{Table, TransferSchema, USER_CLASS};
use super::{
    FIXED_STATUSES, FOLDER, JSON_IDS, POLYMORPHIC, TRANSFER, disk, max_rows, refused, streaming_tenant_exporter,
    transfer_files,
};
use crate::models::central::{CentralAdmin, Tenant, TenantDatabaseBackup};
use crate::support::json::{PhpJson, encode};
use crate::support::{cache_lock, clock, exceptions, php_cache, shared};
use crate::tenants::data_purge::{purge_caches, purge_config};

const MFA: [&str; 2] = ["two_factor_secret", "two_factor_recovery_codes"];
const UNDECRYPTABLE: &str = "Existing MFA data cannot be decrypted. Check this installation’s application key before transferring the database.";
const SECONDS: i64 = 7200;

/// Old id by table, then new id.
type Maps = HashMap<String, HashMap<String, String>>;
/// Ids by table.
type Ids = HashMap<String, HashSet<String>>;
/// A shared catalog's ids by everything else in their rows.
type ByValues = HashMap<BTreeMap<String, Option<Vec<u8>>>, Vec<String>>;

pub async fn export(
    tenant: &Tenant,
    admin: &CentralAdmin,
    progress: Option<&streaming_tenant_exporter::Progress>,
    export_id: Option<&str>,
) -> laravel::Result<TenantDatabaseBackup> {
    with_tenant_lock(tenant.id, false, export_id, async || {
        streaming_tenant_exporter::export(tenant, admin, progress, export_id).await
    })
    .await
}

/// Reads and checks a file without changing anything.
pub async fn inspect(sql: &[u8]) -> laravel::Result<Archive> {
    let schema = TransferSchema::load(&Side::shared()).await?;
    let archive = sql_archive::decode(&schema, sql).await?;
    validate(&schema, &archive.rows).await?;

    Ok(archive)
}

/// Full replacement, preserving the destination's identity and URL.
pub async fn import(
    tenant: &Tenant,
    sql: &[u8],
    admin: &CentralAdmin,
    backup_existing: bool,
) -> laravel::Result<Option<TenantDatabaseBackup>> {
    let schema = TransferSchema::load(&Side::shared()).await?;
    let archive = sql_archive::decode(&schema, sql).await?;
    validate(&schema, &archive.rows).await?;

    let backup = with_tenant_lock(tenant.id, true, None, async || {
        // Persist the recovery point before the replacement. Failed imports keep it too.
        let mut snapshot = Tables::new();
        let backup = shared::transaction(async |_| {
            snapshot = capture(&schema, tenant.id, true).await?;
            validate(&schema, &snapshot).await?;
            if !backup_existing {
                return Ok(None);
            }

            save_backup(
                &schema,
                &snapshot,
                tenant,
                admin,
                "before_import",
                Some(&archive.business),
            )
            .await
            .map(Some)
        })
        .await?;

        let replaced = shared::transaction(async |_| {
            lock_tenant(&schema, tenant.id).await?;
            let before = capture(&schema, tenant.id, true).await?;
            if before != snapshot {
                return Err(refused(
                    "The destination changed while its backup was being saved. Retry the import.",
                ));
            }
            // Refuse a race between saving the recovery point and taking write locks.
            let maps = validate(&schema, &archive.rows).await?;
            wipe(&schema, tenant.id, &before, true).await?;
            insert(&schema, &archive.rows, maps, tenant.id).await?;
            if let Some(backup) = &backup {
                set_status(backup.id, "import_completed").await?;
            }

            Ok(())
        })
        .await;
        if let Err(error) = replaced {
            if let Some(backup) = &backup {
                set_status(backup.id, "import_failed").await?;
            }
            tracing::error!(error = ?error, "Database transfer failed");
            let saved = if backup.is_some() {
                "The previous database is saved in Database Backups. "
            } else {
                ""
            };
            return Err(refused(format!(
                "Import failed and all database changes were rolled back. {saved}{}",
                safe_reason(&error)
            )));
        }
        tenant.flush_entitlement_cache().await?;
        purge_caches::flush(tenant.id).await?;

        Ok(backup)
    })
    .await?;

    Ok(backup)
}

/// The business's rows, and the shared catalogs that they point at, in the shape that
/// [`replace`] takes. It takes no row locks: run it inside a transaction for one moment's view.
pub async fn snapshot(schema: &TransferSchema, tenant_id: u64) -> laravel::Result<Tables> {
    capture(schema, tenant_id, false).await
}

/// Replaces only this business's rows with `rows`, in one transaction and without a backup. Every
/// other business's rows and all platform data are left as they are; the rows get new ids, so they
/// cannot collide with anyone else's.
///
/// `wipe_schema` describes the destination's full tables when `schema` was narrowed to the columns
/// that the source has. Returns how many of the business's rows were inserted.
pub async fn replace(
    schema: &TransferSchema,
    tenant_id: u64,
    rows: &Tables,
    wipe_schema: Option<&TransferSchema>,
) -> laravel::Result<u64> {
    let wipe_schema = wipe_schema.unwrap_or(schema);
    let maps = validate(schema, rows).await?;

    schema
        .side()
        .connection()?
        .transaction(async |_| {
            let existing = existing_ids(wipe_schema, tenant_id).await?;
            wipe(wipe_schema, tenant_id, &existing, false).await?;
            insert(schema, rows, maps, tenant_id).await?;

            Ok(schema
                .tables
                .keys()
                .map(|table| rows_of(rows, table).len() as u64)
                .sum())
        })
        .await
}

/// The ids that [`wipe`] needs, locked, without reading (or decrypting) the rows themselves.
async fn existing_ids(schema: &TransferSchema, tenant_id: u64) -> laravel::Result<Tables> {
    let mut ids = Tables::new();
    for (table, definition) in &schema.tables {
        let found = if definition.columns.contains_key("id") {
            let query = schema
                .owned(table, tenant_id)?
                .lock_for_update()
                .order_by(col("id").asc());

            rows::get(query, &["id".to_owned()]).await?
        } else {
            Vec::new()
        };
        ids.insert(table.clone(), found);
    }

    Ok(ids)
}

/// The file of a backup, checked against its checksum, as a download.
pub async fn download(backup: &TenantDatabaseBackup) -> laravel::Result<Response> {
    let disk = disk()?;
    if !disk.exists(&backup.path).await? {
        return Err(refused("The backup file is missing."));
    }
    let path = disk
        .path(&backup.path)?
        .ok_or_else(|| refused("The backup could not be read."))?;
    if file_hash(path).await? != backup.sha256 {
        return Err(refused("The backup failed its integrity check."));
    }
    let name = format!(
        "{}-{}.sql",
        crate::support::ascii::slug(&backup.tenant_name, '-'),
        backup.uuid
    );

    Ok(disk
        .download(&backup.path)?
        .name(name)
        .content_type("application/sql")
        .with_header("cache-control", "private, no-store"))
}

/// A file's SHA-256, without holding the file.
pub async fn file_hash(path: std::path::PathBuf) -> laravel::Result<String> {
    laravel::task::spawn_blocking(move || {
        let mut file = std::fs::File::open(path)?;
        let mut hash = Sha256::new();
        let mut buffer = vec![0; 1 << 16];
        loop {
            let read = std::io::Read::read(&mut file, &mut buffer)?;
            if read == 0 {
                break;
            }
            hash.update(&buffer[..read]);
        }

        laravel::Result::Ok(hex(&hash.finalize()))
    })
    .await?
}

/// Keeps every other transfer of this business out, in both apps. With `maintenance`, its users
/// are kept out too.
pub async fn with_tenant_lock<T>(
    tenant_id: u64,
    maintenance: bool,
    owner: Option<&str>,
    callback: impl AsyncFnOnce() -> laravel::Result<T>,
) -> laravel::Result<T> {
    let name = format!("tenant-data-operation:{tenant_id}");
    cache_lock::attempt_as(&name, SECONDS, owner, async || {
        let marker = format!("tenant-database-maintenance:{tenant_id}");
        if maintenance {
            php_cache::put_value(&marker, &Value::Bool(true), SECONDS).await?;
        }
        let result = callback().await;
        if maintenance {
            php_cache::forget(&marker).await?;
        }

        result
    })
    .await?
    .ok_or_else(|| refused("Another database operation is running for this tenant. Try again when it finishes."))
}

/// The rows of a table, or none.
fn rows_of<'a>(rows: &'a Tables, table: &str) -> &'a [Row] {
    rows.get(table).map(Vec::as_slice).unwrap_or_default()
}

fn ids_of<'a>(rows: &'a [Row]) -> impl Iterator<Item = String> + 'a {
    rows.iter().filter_map(|row| text(row, "id").map(str::to_owned))
}

/// A column that names who did something, and may name nobody.
pub(super) fn is_actor(definition: &Table, column: &str, parent: &str) -> bool {
    parent == "users" && !definition.required(column) && (column == "actor_id" || column.ends_with("_by"))
}

/// Whether a link may be empty and holds a whole number, so that 0 in it names nobody.
pub(super) fn may_be_zero(definition: &Table, column: &str) -> bool {
    definition
        .columns
        .get(column)
        .is_some_and(|column| column.nullable && column.kind.contains("int"))
}

/// Empties links that hold 0. PHP saves 0 as the customer of a serial number sold to a walk-in
/// customer, and then refuses to export the whole business for a missing reference.
pub(super) fn drop_zero_links(definition: &Table, row: &mut Row) {
    for column in definition.fks.keys() {
        if may_be_zero(definition, column) && text(row, column) == Some("0") {
            row.insert(column.clone(), None);
        }
    }
}

pub(super) fn decrypt_mfa(row: &mut Row) -> laravel::Result<()> {
    for column in MFA {
        if let Some(Some(value)) = row.get(column) {
            let plain = std::str::from_utf8(value)
                .ok()
                .and_then(|value| crypt::decrypt_string(value).ok())
                .ok_or_else(|| refused(UNDECRYPTABLE))?;
            row.insert(column.to_owned(), Some(plain.into_bytes()));
        }
    }

    Ok(())
}

async fn capture(schema: &TransferSchema, tenant_id: u64, lock: bool) -> laravel::Result<Tables> {
    let mut captured = Tables::new();
    let mut total: u64 = 0;
    for (table, definition) in schema.all() {
        let columns = schema.columns(table)?;
        let owned = schema.tables.contains_key(table);
        let mut query = if owned {
            schema.owned(table, tenant_id)?
        } else {
            schema.side().table(table)
        };
        if lock && owned {
            query = query.lock_for_update();
        }
        let order = if definition.columns.contains_key("id") {
            vec!["id".to_owned()]
        } else {
            columns.clone()
        };
        for column in order {
            query = query.order_by(col(column).asc());
        }
        // One row past the limit is enough to refuse.
        let mut read = rows::get(query.limit(max_rows() - total + 1), &columns).await?;
        total += read.len() as u64;
        if total > max_rows() {
            return Err(refused("The database exceeds the configured row limit."));
        }
        for row in &mut read {
            drop_zero_links(definition, row);
            if table == "users" {
                decrypt_mfa(row)?;
            }
            transfer_files::rewrite(row, None)?;
        }
        captured.insert(table.clone(), read);
    }

    // Legacy attribution can refer to removed users or a different workspace. Keep every business
    // record, but do not export those users or their ids.
    let users: HashSet<String> = ids_of(rows_of(&captured, "users")).collect();
    for (table, definition) in &schema.tables {
        for (column, parent) in &definition.fks {
            if !is_actor(definition, column, parent) {
                continue;
            }
            for row in captured.get_mut(table).into_iter().flatten() {
                if text(row, column).is_some_and(|id| !users.contains(id)) {
                    row.insert(column.clone(), None);
                }
            }
        }
    }

    Ok(captured)
}

async fn save_backup(
    schema: &TransferSchema,
    rows: &Tables,
    tenant: &Tenant,
    admin: &CentralAdmin,
    reason: &str,
    source: Option<&str>,
) -> laravel::Result<TenantDatabaseBackup> {
    let sql = sql_archive::encode(schema, rows, &tenant.name).await?;
    let uuid = str::uuid().to_string();
    let path = format!("{FOLDER}/{uuid}.sql");
    let disk = disk()?;
    if let Err(error) = disk.put(&path, sql.as_str()).await {
        tracing::error!(error = ?error, "Database transfer failed");
        return Err(refused("The recovery backup could not be saved. Nothing was imported."));
    }
    let hash = hex(&Sha256::digest(sql.as_bytes()));
    let recorded: laravel::Result<TenantDatabaseBackup> = async {
        let saved = disk
            .path(&path)?
            .ok_or_else(|| refused("The saved recovery backup failed verification. Nothing was imported."))?;
        if file_hash(saved).await? != hash {
            return Err(refused(
                "The saved recovery backup failed verification. Nothing was imported.",
            ));
        }
        let summary: Map<String, Value> = rows
            .iter()
            .map(|(table, rows)| (table.clone(), json!(rows.len())))
            .collect();

        create!(TenantDatabaseBackup {
            uuid: uuid.clone(),
            tenant_id: tenant.id,
            tenant_name: tenant.name.clone(),
            tenant_slug: tenant.slug.clone(),
            central_admin_id: Some(admin.id),
            reason: reason.to_owned(),
            source_name: source.map(str::to_owned),
            path: path.clone(),
            bytes: sql.len() as u64,
            sha256: hash.clone(),
            summary: PhpJson(Value::Object(summary)),
        })
        .await
    }
    .await;

    match recorded {
        Ok(backup) => Ok(backup),
        Err(error) => {
            if let Err(cleanup) = disk.delete(&path).await {
                tracing::error!(error = ?cleanup, "A database file could not be deleted");
            }
            if exceptions::is(&error, TRANSFER) {
                return Err(error);
            }
            tracing::error!(error = ?error, "Database transfer failed");

            Err(refused(
                "The recovery backup could not be verified or recorded. Nothing was imported.",
            ))
        }
    }
}

async fn set_status(backup_id: u64, status: &str) -> laravel::Result<()> {
    shared::table("tenant_database_backups")
        .filter(col("id").eq(backup_id))
        .update(values! { status: status, updated_at: clock::now() })
        .await?;

    Ok(())
}

async fn lock_tenant(schema: &TransferSchema, tenant_id: u64) -> laravel::Result<()> {
    let found = rows::get(
        schema
            .side()
            .table("tenants")
            .filter(col("id").eq(tenant_id))
            .lock_for_update(),
        &["id".to_owned()],
    )
    .await?;
    if found.is_empty() {
        return Err(exceptions::runtime("This tenant no longer exists."));
    }

    Ok(())
}

/// A link that the database can't check: the id's table and the id, giving what the id becomes.
type Link<'a> = dyn FnMut(&str, &Value) -> Option<Value> + 'a;

/// The id as PHP's array key: a whole number or a text.
fn key(id: &Value) -> Option<String> {
    match id {
        Value::String(text) => Some(text.clone()),
        Value::Number(number) if !number.is_f64() => Some(number.to_string()),
        _ => None,
    }
}

/// An array of PHP, decoded and encoded again: keys that count from zero make it a list.
fn php_array(value: Value) -> Value {
    match value {
        Value::Array(items) => Value::Array(items.into_iter().map(php_array).collect()),
        Value::Object(map) => {
            let list = map.keys().enumerate().all(|(index, key)| *key == index.to_string());
            if list {
                Value::Array(map.into_iter().map(|(_, value)| php_array(value)).collect())
            } else {
                Value::Object(map.into_iter().map(|(key, value)| (key, php_array(value))).collect())
            }
        }
        other => other,
    }
}

/// Every id inside `value`, through `link`, which must know it.
struct Embedded<'a, 'b> {
    table: &'a str,
    link: &'a mut Link<'b>,
}

impl Embedded<'_, '_> {
    fn invalid(&self) -> laravel::Error {
        refused(format!("Invalid embedded relationship in {}.", self.table))
    }

    fn required(&mut self, parent: &str, id: &Value) -> laravel::Result<Value> {
        if key(id).is_none() {
            return Err(self.invalid());
        }

        (self.link)(parent, id)
            .ok_or_else(|| refused(format!("Missing embedded reference in {} to {parent}.", self.table)))
    }

    /// `array_map` over an array: a list or a map keeps its keys.
    fn each(
        &mut self,
        items: &mut Value,
        change: &mut impl FnMut(&mut Self, &mut Value) -> laravel::Result<()>,
    ) -> laravel::Result<()> {
        match items {
            Value::Array(items) => items.iter_mut().try_for_each(|item| change(self, item)),
            Value::Object(map) => map.values_mut().try_for_each(|item| change(self, item)),
            _ => Err(self.invalid()),
        }
    }

    fn ids(&mut self, parent: &str, items: &mut Value) -> laravel::Result<()> {
        self.each(items, &mut |this, id| {
            *id = this.required(parent, id)?;

            Ok(())
        })
    }

    /// The ids of a queued sale, however deep.
    fn walk(&mut self, value: &mut Value) -> laravel::Result<()> {
        match value {
            Value::Array(items) => items.iter_mut().try_for_each(|item| self.walk(item)),
            Value::Object(map) => map.iter_mut().try_for_each(|(key, item)| self.field(key, item)),
            _ => Ok(()),
        }
    }

    fn field(&mut self, key: &str, item: &mut Value) -> laravel::Result<()> {
        let parent = match key {
            "product_id" => Some("products"),
            "bundle_id" | "product_bundle_id" => Some("product_bundles"),
            "unit_id" => Some("unit_of_measures"),
            "batch_id" | "stock_batch_id" => Some("stock_batches"),
            "main_category_id" => Some("main_categories"),
            "sub_category_id" => Some("sub_categories"),
            "customer_id" => Some("customers"),
            "payment_method_id" => Some("payment_methods"),
            "adjustment_id" => Some("stock_adjustments"),
            "invoice_id" => Some("invoices"),
            "branch_id" => Some("warehouses"),
            "till_id" => Some("tills"),
            "pos_session_id" => Some("pos_sessions"),
            _ => None,
        };
        if let Some(parent) = parent
            && !item.is_null()
            && item.as_str() != Some("")
        {
            *item = self.required(parent, item)?;

            return Ok(());
        }
        let is_array = item.is_array() || item.is_object();
        let parent = match key {
            "serial_ids" => Some("product_serials"),
            "credit_note_ids" => Some("credit_notes"),
            "lot_by_line" => Some("stock_batches"),
            _ => None,
        };
        match parent {
            Some(parent) if is_array => self.ids(parent, item),
            _ if key == "serials_by_line" && is_array => {
                self.each(item, &mut |this, ids| this.ids("product_serials", ids))
            }
            _ if is_array => self.walk(item),
            _ => Ok(()),
        }
    }
}

/// The columns of `row` whose embedded ids `link` changes. A required link that it doesn't know
/// is refused.
pub(super) fn remap_extras(table: &str, row: &Row, tenant_id: u64, link: &mut Link<'_>) -> laravel::Result<Row> {
    let mut changes = Row::new();
    let mut embedded = Embedded { table, link };
    let decode = |column: &str| row.get(column).and_then(Option::as_deref);
    let changed = |value: Value| Some(encode(&php_array(value)).into_bytes());

    for (_, column, parent) in JSON_IDS.iter().filter(|(owner, ..)| *owner == table) {
        let Some(json) = decode(column) else {
            continue;
        };
        let invalid = || refused(format!("Invalid JSON relationship in {table}.{column}."));
        let mut values: Value = serde_json::from_slice(json).map_err(|_| invalid())?;
        if !values.is_array() && !values.is_object() {
            return Err(invalid());
        }
        embedded.ids(parent, &mut values)?;
        changes.insert((*column).to_owned(), changed(values));
    }
    if table == "queued_sales" {
        for column in ["payload", "snapshot", "resolution"] {
            let Some(json) = decode(column) else {
                continue;
            };
            let mut value: Value =
                serde_json::from_slice(json).map_err(|_| refused(format!("Invalid queued sale {column} JSON.")))?;
            if !value.is_array() && !value.is_object() {
                return Err(refused(format!("Invalid queued sale {column}.")));
            }
            embedded.walk(&mut value)?;
            changes.insert(column.to_owned(), changed(value));
        }
    }
    if table == "loyalty_earn_rules"
        && let Some(scope) = text(row, "scope_id")
    {
        let parent = match text(row, "scope_type") {
            Some("product") => "products",
            Some("sub_category") => "sub_categories",
            Some("main_category") => "main_categories",
            _ => return Err(refused("Invalid loyalty rule scope.")),
        };
        let id = embedded.required(parent, &json!(scope))?;
        changes.insert("scope_id".to_owned(), key(&id).map(String::into_bytes));

        return Ok(changes);
    }
    let Some((_, type_column, id_column)) = POLYMORPHIC.iter().find(|(owner, ..)| *owner == table) else {
        return Ok(changes);
    };
    let truthy = |column: &str| text(row, column).filter(|value| !matches!(*value, "" | "0"));
    let (Some(class), Some(id)) = (truthy(type_column), truthy(id_column)) else {
        return Ok(changes);
    };
    let id = json!(id);
    let new = if class == "App\\Models\\Central\\Tenant" {
        Some(tenant_id.to_string())
    } else if let Some((_, parent)) = MORPH_TABLES.iter().find(|(model, _)| *model == class) {
        // Audit and ledger subjects may already have been purged. Never keep an old id that could
        // name another business's row after a transfer.
        (embedded.link)(parent, &id).as_ref().and_then(key)
    } else {
        // Historical text references (such as "invoice") remain historical text.
        let target = purge_config::LOOSE_EDGES
            .iter()
            .filter(|edge| edge.child == table)
            .flat_map(|edge| edge.targets)
            .find(|(kind, _)| *kind == class);

        target.and_then(|(_, parent)| (embedded.link)(parent, &id).as_ref().and_then(key))
    };
    changes.insert((*id_column).to_owned(), new.map(String::into_bytes));

    Ok(changes)
}

/// What the columns of a value may hold, as its type says.
struct Rule {
    numeric: bool,
    length: Option<usize>,
    json: bool,
}

fn rule(kind: &str) -> Rule {
    let lower = kind.to_lowercase();
    // `char(n)` and `varchar(n)`.
    let length = lower
        .find("char(")
        .and_then(|at| lower[at + 5..].split_once(')'))
        .and_then(|(length, _)| length.parse().ok());

    // Only the type's name. PHP looks for these words anywhere in the type, so that
    // `enum('internal','external')` counts as a number and no business with a stock transfer
    // can be exported.
    let name = lower.split(['(', ' ']).next().unwrap_or_default();

    Rule {
        numeric: ["int", "decimal", "numeric", "real", "double", "float"]
            .iter()
            .any(|word| name.contains(word)),
        length,
        json: kind.starts_with("json"),
    }
}

pub(super) fn rules<'a>(definition: &Table, columns: &'a [String]) -> Vec<(&'a String, bool, RuleOf)> {
    columns
        .iter()
        .map(|column| {
            let meta = &definition.columns[column];

            (column, meta.nullable, RuleOf(rule(&meta.kind)))
        })
        .collect()
}

pub(super) struct RuleOf(Rule);

/// Whether a row's values fit their columns.
pub(super) fn check_values(table: &str, row: &Row, rules: &[(&String, bool, RuleOf)]) -> laravel::Result<()> {
    for (column, nullable, RuleOf(rule)) in rules {
        let Some(value) = row.get(*column).and_then(Option::as_deref) else {
            if !nullable {
                return Err(refused(format!("Required value missing: {table}.{column}.")));
            }
            continue;
        };
        if rule.numeric && !is_numeric(value) {
            return Err(refused(format!("Invalid numeric value: {table}.{column}.")));
        }
        if rule
            .length
            .is_some_and(|length| String::from_utf8_lossy(value).chars().count() > length)
        {
            return Err(refused(format!("Value too long: {table}.{column}.")));
        }
        if rule.json && serde_json::from_slice::<serde::de::IgnoredAny>(value).is_err() {
            return Err(refused(format!("Invalid JSON value: {table}.{column}.")));
        }
    }

    Ok(())
}

pub(super) fn valid_key(id: &str, integer: bool) -> bool {
    if integer {
        return id.bytes().all(|byte| byte.is_ascii_digit()) && id.parse::<u64>().is_ok_and(|id| id > 0);
    }

    // `Str::isUuid()`.
    id.len() == 36
        && id.bytes().enumerate().all(|(at, byte)| match at {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

/// Validates the whole graph before any destination row changes, and returns the ids that the
/// shared catalogs have there.
async fn validate(schema: &TransferSchema, rows: &Tables) -> laravel::Result<Maps> {
    let mut ids = Ids::new();
    for (table, definition) in schema.all() {
        let columns = schema.columns(table)?;
        let rules = rules(definition, &columns);
        let integer = schema.integer_key(table);
        let found = ids.entry(table.clone()).or_default();
        for row in rows_of(rows, table) {
            check_values(table, row, &rules)?;
            transfer_files::rewrite(&mut row.clone(), Some(1))?;
            if definition.columns.contains_key("id") {
                let id = text(row, "id").unwrap_or_default();
                if !valid_key(id, integer) || !found.insert(id.to_owned()) {
                    return Err(refused(format!("Invalid or duplicate primary key in {table}.")));
                }
            }
            if definition.owner_type.is_some() && text(row, "notifiable_type") != Some(USER_CLASS) {
                return Err(refused("Invalid notification ownership type."));
            }
        }
    }
    let known = |parent: &str, id: &str| ids.get(parent).is_some_and(|ids| ids.contains(id));
    for (table, definition) in schema.all() {
        for row in rows_of(rows, table) {
            for (column, parent) in &definition.fks {
                if text(row, column).is_some_and(|id| !known(parent, id)) {
                    return Err(refused(format!(
                        "Missing or foreign business reference: {table}.{column} -> {parent}."
                    )));
                }
            }
            remap_extras(table, row, 1, &mut |parent, id| {
                key(id).filter(|id| known(parent, id)).map(|_| id.clone())
            })?;
        }
    }

    reference_maps(schema, rows).await
}

/// A shared catalog's row without what differs between installations.
fn signature(row: &Row, columns: &[String]) -> BTreeMap<String, Option<Vec<u8>>> {
    columns
        .iter()
        .filter(|column| !matches!(column.as_str(), "id" | "tenant_id" | "created_at" | "updated_at"))
        .map(|column| (column.clone(), row.get(column).cloned().flatten()))
        .collect()
}

/// Finds each row of the file's shared catalogs in the destination's, by everything but its id.
async fn reference_maps(schema: &TransferSchema, rows: &Tables) -> laravel::Result<Maps> {
    let mut source: HashMap<&str, HashMap<&str, &Row>> = HashMap::new();
    let mut destination: HashMap<&str, ByValues> = HashMap::new();
    for table in schema.references.keys() {
        for row in rows_of(rows, table) {
            source
                .entry(table)
                .or_default()
                .insert(text(row, "id").unwrap_or_default(), row);
        }
        let columns = schema.columns(table)?;
        for record in rows::get(schema.side().table(table), &columns).await? {
            destination
                .entry(table)
                .or_default()
                .entry(signature(&record, &columns))
                .or_default()
                .push(text(&record, "id").unwrap_or_default().to_owned());
        }
    }

    let mut maps = Maps::new();
    let mut resolving = HashSet::new();
    let resolver = Resolver {
        schema,
        source: &source,
        destination: &destination,
    };
    for table in schema.references.keys() {
        for row in rows_of(rows, table) {
            resolver.resolve(table, text(row, "id").unwrap_or_default(), &mut maps, &mut resolving)?;
        }
    }

    Ok(maps)
}

struct Resolver<'a> {
    schema: &'a TransferSchema,
    source: &'a HashMap<&'a str, HashMap<&'a str, &'a Row>>,
    destination: &'a HashMap<&'a str, ByValues>,
}

impl Resolver<'_> {
    fn resolve(
        &self,
        table: &str,
        id: &str,
        maps: &mut Maps,
        resolving: &mut HashSet<(String, String)>,
    ) -> laravel::Result<String> {
        if let Some(found) = maps.get(table).and_then(|ids| ids.get(id)) {
            return Ok(found.clone());
        }
        if !resolving.insert((table.to_owned(), id.to_owned())) {
            return Err(refused(format!("Cyclic shared reference data in {table}.")));
        }
        let differs = || {
            refused(format!(
                "Shared reference data differs ({table}). Synchronize reference catalogs before importing."
            ))
        };
        let mut row = (*self
            .source
            .get(table)
            .and_then(|rows| rows.get(id))
            .ok_or_else(differs)?)
        .clone();
        for (column, parent) in &self.schema.references[table].fks {
            if let Some(old) = text(&row, column).map(str::to_owned) {
                let new = self.resolve(parent, &old, maps, resolving)?;
                row.insert(column.clone(), Some(new.into_bytes()));
            }
        }
        let columns = self.schema.columns(table)?;
        let found = self
            .destination
            .get(table)
            .and_then(|rows| rows.get(&signature(&row, &columns)));
        let Some([found]) = found.map(Vec::as_slice) else {
            return Err(differs());
        };
        if FIXED_STATUSES.contains(&table) && found != id {
            return Err(refused(format!("Fixed application status IDs differ in {table}.")));
        }
        resolving.remove(&(table.to_owned(), id.to_owned()));
        maps.entry(table.to_owned())
            .or_default()
            .insert(id.to_owned(), found.clone());

        Ok(found.clone())
    }
}

async fn wipe(schema: &TransferSchema, tenant_id: u64, before: &Tables, flush_caches: bool) -> laravel::Result<()> {
    let ids = |table: &str| ids_of(rows_of(before, table)).collect::<Vec<_>>();

    // Keep cascades and SET NULL from changing another business, even if legacy data is corrupt.
    for (table, definition) in &schema.tables {
        for (column, parent) in &definition.fks {
            if !schema.tables.contains_key(parent) {
                continue;
            }
            let own = ids(table);
            for chunk in ids(parent).chunks(500) {
                let mut query = schema
                    .side()
                    .table(table)
                    .filter(col(column.clone()).is_in(chunk.to_vec()));
                if definition.owner_type.is_some() {
                    query = query.filter(col("notifiable_type").eq(USER_CLASS));
                }
                if definition.scoped {
                    query = query.filter(col("tenant_id").is_null() | col("tenant_id").ne(tenant_id));
                } else if definition.columns.contains_key("id") {
                    query = query.filter(col("id").is_not_in(own.clone()));
                } else if let Some((anchor, anchored_to)) = &definition.anchor {
                    query = query.filter(col(anchor.clone()).is_not_in(ids(anchored_to)));
                }
                if query.exists().await? {
                    return Err(refused(
                        "Cross-business relationships exist in the destination. Repair these before importing.",
                    ));
                }
            }
        }
    }
    // Null the optional links first, to break cycles without turning the foreign keys off.
    for (table, definition) in &schema.tables {
        let anchor = definition.anchor.as_ref().map(|(column, _)| column);
        let nulls = definition
            .fks
            .iter()
            .filter(|(column, parent)| {
                schema.tables.contains_key(*parent) && !definition.required(column) && anchor != Some(*column)
            })
            .fold(None, |nulls: Option<Values>, (column, _)| {
                Some(nulls.unwrap_or_default().set(column, None::<String>))
            });
        if let Some(nulls) = nulls {
            schema.owned(table, tenant_id)?.update(nulls).await?;
        }
    }
    for table in schema.order.iter().rev() {
        schema.owned(table, tenant_id)?.delete().await?;
    }
    for user in ids("users") {
        // Not when the destination is another server's database: this cache is not that server's,
        // and the ids are not this app's users.
        if flush_caches {
            php_cache::forget(&format!("user:{user}:permissions")).await?;
            php_cache::forget(&format!("user:{user}:full_admin")).await?;
        }
        schema
            .side()
            .table("sessions")
            .filter(col("user_id").eq(user))
            .delete()
            .await?;
    }

    Ok(())
}

/// A value as a bound parameter: text where it is text, so that JSON columns take it.
pub(super) fn set(values: Values, column: &str, value: Option<&[u8]>) -> Values {
    match value {
        None => values.set(column, None::<String>),
        Some(bytes) => match std::str::from_utf8(bytes) {
            Ok(text) => values.set(column, text.to_owned()),
            Err(_) => values.set(column, bytes.to_vec()),
        },
    }
}

fn to_values(row: &Row) -> Values {
    row.iter().fold(Values::new(), |values, (column, value)| {
        set(values, column, value.as_deref())
    })
}

/// A row that was inserted, with what is still to be linked.
struct Pending<'a> {
    table: &'a str,
    id: String,
    original: &'a Row,
    deferred: Vec<(String, String, String)>,
}

async fn insert(schema: &TransferSchema, rows: &Tables, mut maps: Maps, tenant_id: u64) -> laravel::Result<()> {
    let side = schema.side();
    let mut pending: Vec<Pending<'_>> = Vec::new();
    let mut uuids: HashMap<String, String> = HashMap::new();
    let mut collisions: HashSet<String> = HashSet::new();
    for (table, definition) in &schema.tables {
        if !definition.columns.contains_key("uuid") {
            continue;
        }
        let wanted: Vec<String> = rows_of(rows, table)
            .iter()
            .filter_map(|row| text(row, "uuid").map(str::to_owned))
            .collect();
        for chunk in wanted.chunks(500) {
            let taken: Vec<String> = side
                .table(table)
                .filter(col("uuid").is_in(chunk.to_vec()))
                .pluck("uuid")
                .await?;
            collisions.extend(taken);
        }
    }
    for table in &schema.order {
        let definition = &schema.tables[table];
        let integer = schema.integer_key(table);
        // Retry self references parents first; fail closed on cycles that can't be null.
        let mut remaining: Vec<&Row> = rows_of(rows, table).iter().collect();
        while !remaining.is_empty() {
            let mut later = Vec::new();
            let before = remaining.len();
            for original in remaining {
                let mut row = original.clone();
                transfer_files::rewrite(&mut row, Some(tenant_id))?;
                let mut deferred = Vec::new();
                let mut blocked = false;
                for (column, parent) in &definition.fks {
                    let Some(old) = text(&row, column).map(str::to_owned) else {
                        continue;
                    };
                    if let Some(new) = maps.get(parent).and_then(|ids| ids.get(&old)) {
                        row.insert(column.clone(), Some(new.clone().into_bytes()));
                    } else if !definition.required(column) {
                        deferred.push((column.clone(), parent.clone(), old));
                        row.insert(column.clone(), None);
                    } else {
                        blocked = true;
                        break;
                    }
                }
                if blocked {
                    later.push(original);
                    continue;
                }
                row.remove("id");
                if definition.scoped {
                    row.insert("tenant_id".into(), Some(tenant_id.to_string().into_bytes()));
                }
                if let Some(uuid) = text(&row, "uuid").map(str::to_owned) {
                    let new = uuids.entry(uuid.clone()).or_insert_with(|| {
                        if collisions.contains(&uuid) {
                            str::ulid().to_string()
                        } else {
                            uuid
                        }
                    });
                    row.insert("uuid".into(), Some(new.clone().into_bytes()));
                }
                // Physical device credentials must never work in two workspaces.
                if table == "device_tokens" {
                    let token = hex(&Sha256::digest(str::random(64).as_bytes()));
                    row.insert("token_hash".into(), Some(token.into_bytes()));
                }
                if table == "passkeys"
                    && let Some(credential) = text(&row, "credential_id").map(str::to_owned)
                    && side
                        .table("passkeys")
                        .filter(col("credential_id").eq(credential))
                        .exists()
                        .await?
                {
                    let credential = format!("imported-{}", str::uuid());
                    row.insert("credential_id".into(), Some(credential.into_bytes()));
                }
                if table == "users" {
                    row.insert("remember_token".into(), None);
                    for column in MFA {
                        if let Some(plain) = text(&row, column) {
                            let sealed = crypt::encrypt_string(plain)?;
                            row.insert(column.to_owned(), Some(sealed.into_bytes()));
                        }
                    }
                }
                if !definition.columns.contains_key("id") {
                    if !deferred.is_empty() {
                        return Err(refused(format!("Unsupported deferred pivot reference in {table}.")));
                    }
                    side.table(table).insert(to_values(&row)).await?;
                    continue;
                }
                let id = if integer {
                    side.table(table)
                        .insert_get_id(to_values(&row), "id")
                        .await?
                        .to_string()
                } else {
                    let id = str::uuid().to_string();
                    row.insert("id".into(), Some(id.clone().into_bytes()));
                    side.table(table).insert(to_values(&row)).await?;
                    id
                };
                maps.entry(table.clone())
                    .or_default()
                    .insert(text(original, "id").unwrap_or_default().to_owned(), id.clone());
                pending.push(Pending {
                    table,
                    id,
                    original,
                    deferred,
                });
            }
            if later.len() == before {
                return Err(refused(format!("Unresolvable required relationship cycle in {table}.")));
            }
            remaining = later;
        }
    }
    for Pending {
        table,
        id,
        original,
        deferred,
    } in pending
    {
        let mut changes = remap_extras(table, original, tenant_id, &mut |parent, id| {
            let new = maps.get(parent)?.get(&key(id)?)?;

            Some(new.parse::<u64>().map_or_else(|_| json!(new), |number| json!(number)))
        })?;
        for (column, parent, old) in deferred {
            let new = maps
                .get(&parent)
                .and_then(|ids| ids.get(&old))
                .ok_or_else(|| refused(format!("Unresolved relationship in {table}.")))?;
            changes.insert(column, Some(new.clone().into_bytes()));
        }
        if !changes.is_empty() {
            side.table(table)
                .filter(col("id").eq(id))
                .update(to_values(&changes))
                .await?;
        }
    }
    for table in schema.tables.keys() {
        if schema.owned(table, tenant_id)?.count().await? != rows_of(rows, table).len() as u64 {
            return Err(refused(format!("Row count verification failed for {table}.")));
        }
    }

    Ok(())
}

/// What an operator may be told about why.
pub(super) fn safe_reason(error: &laravel::Error) -> String {
    if exceptions::is(error, TRANSFER) {
        error.to_string()
    } else {
        "Check the server log for details.".to_owned()
    }
}
