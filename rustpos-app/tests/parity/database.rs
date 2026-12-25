//! What a scenario changed in the database.

use std::collections::BTreeMap;

use crate::args::scalar;
use app::support::shared;
use laravel::db;
use serde_json::{Map, Value, json};

/// Framework tables, which PHP's runner leaves out too.
const EXCLUDED: [&str; 6] = ["cache", "cache_locks", "sessions", "jobs", "job_batches", "failed_jobs"];

type Row = Map<String, Value>;

/// Every row of every table, each value as text.
pub struct Snapshot(BTreeMap<String, Table>);

struct Table {
    key: Vec<String>,
    rows: Vec<Row>,
}

async fn text_rows(sql: String) -> laravel::Result<Vec<Vec<Option<String>>>> {
    let rows = shared::connection()?.query(db::AssertSqlSafe(sql)).select().await?;

    rows.iter()
        .map(|row| (0..row.len()).map(|index| row.try_get(index)).collect())
        .collect()
}

pub async fn statement(sql: String) -> laravel::Result<()> {
    shared::connection()?.query(db::AssertSqlSafe(sql)).unprepared().await?;

    Ok(())
}

async fn write(start: String, values: &Row, key: &Row) -> laravel::Result<()> {
    let assign = |row: &Row, separator| {
        row.keys()
            .map(|name| format!("`{name}` = ?"))
            .collect::<Vec<_>>()
            .join(separator)
    };
    let mut sql = format!("{start} {}", assign(values, ", "));
    if !key.is_empty() {
        sql += &format!(" WHERE {}", assign(key, " AND "));
    }
    let mut query = shared::connection()?.query(db::AssertSqlSafe(sql));
    for value in values.values().chain(key.values()) {
        query = query.bind(scalar(value));
    }
    query.update().await?;

    Ok(())
}

/// Stops the database's own clock (`NOW()`), like the application's.
pub async fn freeze_clock(timestamp: i64) -> laravel::Result<()> {
    statement(format!("SET timestamp = {timestamp}")).await
}

/// Sets the tables' next ids, where 1 means "after the last row". A rollback keeps the counters,
/// so without this the next scenario's ids would differ from PHP's.
pub async fn set_auto_increment(tables: impl Iterator<Item = (&String, u64)>) -> laravel::Result<()> {
    for (table, id) in tables {
        statement(format!("ALTER TABLE `{table}` AUTO_INCREMENT = {id}")).await?;
    }

    Ok(())
}

/// The next id of every table. A refused scenario leaves no rows, but it did use up ids.
pub async fn next_ids() -> laravel::Result<BTreeMap<String, u64>> {
    statement("SET SESSION information_schema_stats_expiry = 0".into()).await?;
    let rows = text_rows(
        "SELECT table_name, CAST(auto_increment AS CHAR) FROM information_schema.tables \
         WHERE table_schema = DATABASE() AND auto_increment IS NOT NULL"
            .into(),
    )
    .await?;

    Ok(rows
        .into_iter()
        .filter_map(|row| Some((row[0].clone()?, row[1].as_ref()?.parse().ok()?)))
        .collect())
}

impl Snapshot {
    pub async fn take() -> laravel::Result<Self> {
        let columns = text_rows(
            "SELECT c.table_name, c.column_name, IF(c.column_key = 'PRI', '1', '0') \
             FROM information_schema.columns c JOIN information_schema.tables t \
             ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' \
             WHERE c.table_schema = DATABASE() ORDER BY c.table_name, c.ordinal_position"
                .into(),
        )
        .await?;
        let mut tables: BTreeMap<String, (Vec<String>, Vec<String>)> = BTreeMap::new();
        for column in columns {
            let [Some(table), Some(name), Some(primary)] = &column[..] else {
                panic!("information_schema has no nulls here");
            };
            if EXCLUDED.contains(&table.as_str()) {
                continue;
            }
            let entry = tables.entry(table.clone()).or_default();
            entry.0.push(name.clone());
            if primary == "1" {
                entry.1.push(name.clone());
            }
        }

        let mut snapshot = BTreeMap::new();
        for (table, (columns, key)) in tables {
            let list: Vec<_> = columns.iter().map(|name| format!("CAST(`{name}` AS CHAR)")).collect();
            let rows = text_rows(format!("SELECT {} FROM `{table}`", list.join(", "))).await?;
            let rows = rows
                .into_iter()
                .map(|row| {
                    columns
                        .iter()
                        .cloned()
                        .zip(row.into_iter().map(|text| json!(text)))
                        .collect()
                })
                .collect();
            snapshot.insert(table, Table { key, rows });
        }

        Ok(Self(snapshot))
    }

    /// Makes the changes that a golden file's `db` lists. The rows are PHP's, so constraints that
    /// only hold once all of them are in place aren't checked on the way.
    pub async fn replay(&self, changes: &Value) -> laravel::Result<()> {
        statement("SET FOREIGN_KEY_CHECKS = 0".into()).await?;
        for (table, changes) in changes.as_object().into_iter().flatten() {
            let list = |name: &str| changes[name].as_array().into_iter().flatten();
            let key = |row: &Value| {
                self.0[table]
                    .key
                    .iter()
                    .map(|name| (name.clone(), row[name].clone()))
                    .collect::<Row>()
            };
            for row in list("deleted") {
                write(format!("DELETE FROM `{table}`"), &Row::new(), &key(row)).await?;
            }
            for row in list("updated") {
                let values = row["changes"].as_object().expect("an update has changes");
                let values = values
                    .iter()
                    .map(|(name, change)| (name.clone(), change[1].clone()))
                    .collect();
                write(format!("UPDATE `{table}` SET"), &values, &key(&row["key"])).await?;
            }
            for row in list("inserted") {
                write(
                    format!("INSERT INTO `{table}` SET"),
                    row.as_object().expect("a row has columns"),
                    &Row::new(),
                )
                .await?;
            }
        }

        statement("SET FOREIGN_KEY_CHECKS = 1".into()).await
    }

    /// The changes in the shape of a golden file's `db`.
    pub fn changes(&self, after: &Self) -> BTreeMap<String, Value> {
        let mut changes = BTreeMap::new();
        for (name, after) in &after.0 {
            let change = self.0[name].changes(after);
            if !change.is_empty() {
                changes.insert(name.clone(), Value::Object(change));
            }
        }
        changes
    }
}

impl Table {
    fn identity(&self, row: &Row) -> String {
        if self.key.is_empty() {
            return Value::Object(row.clone()).to_string();
        }

        self.key
            .iter()
            .map(|column| row[column].to_string())
            .collect::<Vec<_>>()
            .join("|")
    }

    fn changes(&self, after: &Self) -> Map<String, Value> {
        let old: BTreeMap<_, _> = self.rows.iter().map(|row| (self.identity(row), row)).collect();
        let new: BTreeMap<_, _> = after.rows.iter().map(|row| (self.identity(row), row)).collect();
        let (mut inserted, mut updated, mut deleted) = (Vec::new(), Vec::new(), Vec::new());
        for row in &after.rows {
            match old.get(&self.identity(row)) {
                None => inserted.push(json!(row)),
                Some(before) if *before != row => {
                    let changes: Row = row
                        .iter()
                        .filter(|(column, value)| before[*column] != **value)
                        .map(|(column, value)| (column.clone(), json!([before[column], value])))
                        .collect();
                    let key: Row = self
                        .key
                        .iter()
                        .map(|column| (column.clone(), row[column].clone()))
                        .collect();
                    updated.push(json!({ "key": key, "changes": changes }));
                }
                Some(_) => {}
            }
        }
        for row in &self.rows {
            if !new.contains_key(&self.identity(row)) {
                deleted.push(json!(row));
            }
        }

        [("inserted", inserted), ("updated", updated), ("deleted", deleted)]
            .into_iter()
            .filter(|(_, rows)| !rows.is_empty())
            .map(|(name, rows)| (name.to_owned(), Value::Array(rows)))
            .collect()
    }
}
