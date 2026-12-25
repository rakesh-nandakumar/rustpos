//! `App\Services\Tenancy\DatabaseTransfer\TransferSchema`: the tables a business's data is
//! in, read from the database's own constraints.
//!
//! Also ports `App\Services\Tenancy\DatabaseTransfer\MySqlTransferMetadata`: the columns,
//! foreign keys and indexes are read once for the whole database.
//!
//! The purge's and the transfer's settings name the
//! links that have none.
//!
//! What is read is encoded into the fingerprint exactly as PHP encodes its arrays, so that both
//! apps agree on whether a file fits a database.

use std::collections::BTreeMap;

use indexmap::IndexMap;
use laravel::db::{self, Builder, Driver, col};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::rows::{self, Side};
use super::{EXCLUDED, IMPLICIT_FOREIGN_KEYS, JSON_IDS, POLYMORPHIC, REFERENCES, refused};
use crate::support::json::encode;
use crate::tenants::data_purge::purge_config;
use crate::tenants::table_topology;

/// What `(new User)->getMorphClass()` is.
pub const USER_CLASS: &str = "App\\Models\\User";

/// Progress tracking changes no business tables, so files stay readable across it.
const IGNORED_MIGRATION: &str = "2026_11_19_100000_create_tenant_database_exports_table";

#[derive(Clone, Debug)]
pub struct Column {
    pub nullable: bool,
    pub kind: String,
}

#[derive(Clone, Debug)]
pub struct Unique {
    /// `None` for an indexed expression.
    pub columns: Vec<Option<String>>,
    pub primary: bool,
}

#[derive(Clone, Debug, Default)]
pub struct Table {
    pub columns: BTreeMap<String, Column>,
    /// Column, then the table whose ids it holds.
    pub fks: IndexMap<String, String>,
    pub scoped: bool,
    pub unique: Vec<Unique>,
    /// For a table without `tenant_id`: the column and owned table that give a row its business.
    pub anchor: Option<(String, String)>,
    pub owner_type: Option<&'static str>,
}

impl Table {
    pub fn required(&self, column: &str) -> bool {
        self.columns.get(column).is_some_and(|column| !column.nullable)
    }

    fn value(&self) -> Value {
        let mut columns = Map::new();
        for (name, column) in &self.columns {
            columns.insert(
                name.clone(),
                json!({ "nullable": column.nullable, "type": column.kind }),
            );
        }
        let mut fks = Map::new();
        for (column, parent) in &self.fks {
            fks.insert(column.clone(), json!(parent));
        }
        let unique: Vec<Value> = self
            .unique
            .iter()
            .map(|index| json!({ "columns": index.columns, "primary": index.primary }))
            .collect();

        let mut value = Map::new();
        value.insert("columns".into(), Value::Object(columns));
        value.insert("fks".into(), Value::Object(fks));
        value.insert("scoped".into(), json!(self.scoped));
        value.insert("unique".into(), Value::Array(unique));
        if let Some((column, parent)) = &self.anchor {
            value.insert("anchor".into(), json!([column, parent]));
        }
        if let Some(owner) = self.owner_type {
            value.insert("owner_type".into(), json!(owner));
        }

        Value::Object(value)
    }
}

#[derive(Clone, Debug)]
pub struct TransferSchema {
    pub tables: BTreeMap<String, Table>,
    pub references: BTreeMap<String, Table>,
    /// The tables, parents before children.
    pub order: Vec<String>,
    side: Side,
}

/// Every table of the database, in the server's order, which decides the anchors.
struct Catalog {
    tables: IndexMap<String, Table>,
    engines: BTreeMap<String, String>,
}

impl TransferSchema {
    pub async fn load(side: &Side) -> laravel::Result<Self> {
        if !matches!(side.connection()?.driver(), Driver::MySql | Driver::MariaDb) {
            return Err(refused("Database transfers need MySQL or MariaDB."));
        }
        let Catalog { tables: all, engines } = read(side).await?;
        let shared = |name: &str| EXCLUDED.contains(&name) || REFERENCES.contains(&name);

        let mut tables: BTreeMap<String, Table> = all
            .iter()
            .filter(|(name, table)| table.scoped && !shared(name))
            .map(|(name, table)| (name.clone(), table.clone()))
            .collect();
        // Include non-scoped business children and pivots, anchored to one owned parent.
        loop {
            let mut added = false;
            for (name, table) in &all {
                if tables.contains_key(name) || name == "sessions" || shared(name) {
                    continue;
                }
                // Optional audit actors do not establish ownership (a permission override
                // belongs to user_id, not to granted_by).
                let anchor = table
                    .fks
                    .iter()
                    .find(|(column, parent)| table.required(column) && tables.contains_key(*parent));
                if let Some((column, parent)) = anchor {
                    let anchor = Some((column.clone(), parent.clone()));
                    tables.insert(
                        name.clone(),
                        Table {
                            anchor,
                            ..table.clone()
                        },
                    );
                    added = true;
                }
            }
            if !added {
                break;
            }
        }
        // Notifications inherit ownership through a morph, rather than a physical key.
        if let Some(mut notifications) = all.get("notifications").cloned() {
            notifications.fks.insert("notifiable_id".into(), "users".into());
            notifications.anchor = Some(("notifiable_id".into(), "users".into()));
            notifications.owner_type = Some(USER_CLASS);
            tables.insert("notifications".into(), notifications);
        }

        let mut references = BTreeMap::new();
        let mut wanted: Vec<String> = tables
            .values()
            .flat_map(|table| table.fks.values())
            .filter(|parent| !tables.contains_key(*parent))
            .cloned()
            .collect();
        wanted.reverse();
        while let Some(name) = wanted.pop() {
            if references.contains_key(&name) {
                continue;
            }
            let reference = all
                .get(&name)
                .filter(|_| REFERENCES.contains(&name.as_str()))
                .ok_or_else(|| {
                    refused(format!(
                        "Unclassified shared relationship to {name}; export refused to protect platform data."
                    ))
                })?;
            wanted.extend(reference.fks.values().rev().cloned());
            references.insert(name, reference.clone());
        }

        let required = ["tenants", "tenant_database_backups", "sessions"];
        for name in tables.keys().map(String::as_str).chain(required) {
            if engines.get(name).map(String::as_str) != Some("innodb") {
                return Err(refused(format!(
                    "{name} must use InnoDB before atomic database transfers are available."
                )));
            }
        }

        let dependencies: Vec<(&str, Vec<&str>)> = tables
            .iter()
            .map(|(name, table)| {
                let parents = table
                    .fks
                    .iter()
                    .filter(|(column, _)| table.required(column))
                    .map(|(_, parent)| parent.as_str())
                    .collect();

                (name.as_str(), parents)
            })
            .collect();
        let order = table_topology::order(&dependencies)
            .into_iter()
            .map(str::to_owned)
            .collect();

        Ok(Self {
            tables,
            references,
            order,
            side: side.clone(),
        })
    }

    pub fn side(&self) -> &Side {
        &self.side
    }

    /// The table's description, owned or shared.
    pub fn definition(&self, table: &str) -> laravel::Result<&Table> {
        self.tables
            .get(table)
            .or_else(|| self.references.get(table))
            .ok_or_else(|| crate::support::exceptions::runtime(format!("{table} is not part of a transfer.")))
    }

    /// The shared tables, then the business's own: the order of a file.
    pub fn all(&self) -> impl Iterator<Item = (&String, &Table)> {
        self.references.iter().chain(&self.tables)
    }

    /// The business's rows of one of its tables.
    pub fn owned(&self, table: &str, tenant_id: u64) -> laravel::Result<Builder> {
        let definition = self.definition(table)?;
        let query = self.side.table(table);
        if definition.scoped {
            return Ok(query.filter(col("tenant_id").eq(tenant_id)));
        }
        let Some((column, parent)) = &definition.anchor else {
            return Err(crate::support::exceptions::runtime(format!("{table} has no owner.")));
        };
        let query = match definition.owner_type {
            Some(owner) => query.filter(col("notifiable_type").eq(owner)),
            None => query,
        };
        let parents = self.owned(parent, tenant_id)?.select(["id"]);

        Ok(query.filter(col(column.clone()).is_in(parents)))
    }

    /// The columns that a file holds: all but the business's id.
    pub fn columns(&self, table: &str) -> laravel::Result<Vec<String>> {
        Ok(self
            .definition(table)?
            .columns
            .keys()
            .filter(|column| column.as_str() != "tenant_id")
            .cloned()
            .collect())
    }

    pub fn integer_key(&self, table: &str) -> bool {
        self.definition(table)
            .ok()
            .and_then(|table| table.columns.get("id"))
            .is_some_and(|id| id.kind.contains("int"))
    }

    pub async fn fingerprint(&self) -> laravel::Result<String> {
        let migrations: Vec<String> = self
            .side
            .table("migrations")
            .filter(col("migration").ne(IGNORED_MIGRATION))
            .order_by(col("migration").asc())
            .pluck("migration")
            .await?;
        let definitions = |tables: &BTreeMap<String, Table>| {
            Value::Object(
                tables
                    .iter()
                    .map(|(name, table)| (name.clone(), table.value()))
                    .collect(),
            )
        };
        let mut polymorphic = Map::new();
        for (table, kind, id) in POLYMORPHIC {
            polymorphic.insert(table.into(), json!({ "type": kind, "id": id }));
        }
        let mut json_ids = Map::new();
        for (table, column, parent) in JSON_IDS {
            json_ids.insert(table.into(), json!({ column: parent }));
        }
        let described = json!([
            definitions(&self.tables),
            definitions(&self.references),
            polymorphic,
            json_ids,
            migrations,
        ]);

        Ok(super::rows::hex(&Sha256::digest(encode(&described).as_bytes())))
    }
}

/// How a file names a table.
pub fn external_name(table: &str) -> &str {
    match table {
        "tenant_settings" => "business_settings",
        "tenant_permissions" => "business_permissions",
        _ => table,
    }
}

async fn catalog(side: &Side, view: &str, columns: &[&str], order: &[&str]) -> laravel::Result<Vec<rows::Row>> {
    let mut query: Builder = side
        .table(&format!("information_schema.{view}"))
        .filter(col("table_schema").eq(db::raw!("DATABASE()")));
    for column in order {
        query = query.order_by(col(*column).asc());
    }
    let columns: Vec<String> = columns.iter().map(|column| (*column).to_owned()).collect();

    rows::get(query, &columns).await
}

/// One query for each kind of metadata, rather than one for each table.
async fn read(side: &Side) -> laravel::Result<Catalog> {
    let value = |row: &rows::Row, column: &str| rows::text(row, column).unwrap_or_default().to_owned();

    let mut tables: IndexMap<String, Table> = IndexMap::new();
    let mut engines = BTreeMap::new();
    let listed = catalog(
        side,
        "tables",
        &["table_name", "engine", "table_type"],
        &["table_schema", "table_name"],
    )
    .await?;
    for row in &listed {
        if !matches!(value(row, "table_type").as_str(), "BASE TABLE" | "SYSTEM VERSIONED") {
            continue;
        }
        engines.insert(value(row, "table_name"), value(row, "engine").to_lowercase());
        tables.insert(value(row, "table_name"), Table::default());
    }

    let columns = catalog(
        side,
        "columns",
        &["table_name", "column_name", "column_type", "is_nullable"],
        &["table_name", "ordinal_position"],
    )
    .await?;
    for row in &columns {
        let Some(table) = tables.get_mut(&value(row, "table_name")) else {
            continue;
        };
        let column = Column {
            nullable: value(row, "is_nullable") == "YES",
            kind: value(row, "column_type"),
        };
        table.columns.insert(value(row, "column_name"), column);
    }

    // A constraint's columns follow each other.
    let keys = catalog(
        side,
        "key_column_usage",
        &[
            "table_name",
            "constraint_name",
            "column_name",
            "referenced_table_name",
            "referenced_column_name",
        ],
        &["table_name", "constraint_name", "ordinal_position"],
    )
    .await?;
    let constraint = |row: &rows::Row| (value(row, "table_name"), value(row, "constraint_name"));
    let keys: Vec<&rows::Row> = keys
        .iter()
        .filter(|row| row.get("referenced_table_name").is_some_and(Option::is_some))
        .collect();
    for key in keys.chunk_by(|a, b| constraint(a) == constraint(b)) {
        let name = value(key[0], "table_name");
        let Some(table) = tables.get_mut(&name) else {
            continue;
        };
        if key.len() == 1 && value(key[0], "column_name") == "tenant_id" {
            continue;
        }
        if key.len() != 1 || value(key[0], "referenced_column_name") != "id" {
            return Err(refused(format!(
                "Unsupported relationship in {name}; export requires a schema update."
            )));
        }
        table
            .fks
            .insert(value(key[0], "column_name"), value(key[0], "referenced_table_name"));
    }

    let indexes = catalog(
        side,
        "statistics",
        &["table_name", "index_name", "column_name", "non_unique"],
        &["table_name", "index_name", "seq_in_index"],
    )
    .await?;
    let index_of = |row: &rows::Row| (value(row, "table_name"), value(row, "index_name"));
    for index in indexes.chunk_by(|a, b| index_of(a) == index_of(b)) {
        let Some(table) = tables.get_mut(&value(&index[0], "table_name")) else {
            continue;
        };
        if value(&index[0], "non_unique") != "0" {
            continue;
        }
        let columns: Vec<Option<String>> = index
            .iter()
            .map(|part| rows::text(part, "column_name").map(str::to_owned))
            .filter(|column| column.as_deref() != Some("tenant_id"))
            .collect();
        if !columns.is_empty() {
            let primary = value(&index[0], "index_name").eq_ignore_ascii_case("primary");
            table.unique.push(Unique { columns, primary });
        }
    }

    for (name, table) in &mut tables {
        let mut implicit = BTreeMap::new();
        for (key, parent) in IMPLICIT_FOREIGN_KEYS.iter().chain(purge_config::IMPLICIT_FOREIGN_KEYS) {
            implicit.insert(*key, *parent);
        }
        for (key, parent) in implicit {
            if let Some((child, column)) = key.split_once('.')
                && child == name
                && table.columns.contains_key(column)
            {
                table.fks.insert(column.to_owned(), parent.to_owned());
            }
        }
        table.fks.sort_keys();
        table.scoped = table.columns.contains_key("tenant_id");
    }

    Ok(Catalog { tables, engines })
}
