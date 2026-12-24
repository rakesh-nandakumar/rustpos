//! `PurgeGraph`: how a tenant's tables hang together, read from the database's own foreign keys
//! and adjusted by [`purge_config`](super::purge_config).

use std::collections::HashMap;

use laravel::db::{self, Builder, Driver, FromRow, Row, Values, col};
use serde_json::{Map, Value};

use super::purge_config::{ANCHORED, BELONGS_TO, IMPLICIT_FOREIGN_KEYS, LABELS, LOOSE_EDGES, OWNERS, PROTECTED};
use crate::support::{exceptions, shared};
use crate::tenants::table_topology;

/// A row as the backup stores it, with its columns in the table's order.
pub type JsonRow = Map<String, Value>;

#[derive(Clone, Debug)]
pub struct Column {
    pub name: String,
    pub nullable: bool,
    /// PHP reads these as numbers, and everything else as text.
    integer: bool,
}

#[derive(Clone, Debug)]
pub struct ForeignKey {
    pub column: String,
    pub parent: String,
    pub nullable: bool,
    sets_null: bool,
}

/// What happens to a child row when its parent is deleted.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Policy {
    /// It's deleted too.
    Cascade,
    /// It stays, without its link.
    Nullify,
}

#[derive(Clone, Debug)]
pub struct Edge {
    pub child: String,
    pub column: String,
    pub parent: String,
    pub policy: Policy,
    pub nullable: bool,
}

/// Rows of `child` whose type column says `type_value` hang off the parent by id.
#[derive(Clone, Copy, Debug)]
pub struct LooseLink {
    pub child: &'static str,
    pub type_column: &'static str,
    pub id_column: &'static str,
    pub type_value: &'static str,
}

struct Table {
    name: String,
    columns: Vec<Column>,
    foreign_keys: Vec<ForeignKey>,
}

/// The tables as they were when it was loaded. Load it once per operation: it takes two queries.
pub struct PurgeGraph {
    /// Every table of the database, in the database's order, which PHP's follow too.
    tables: Vec<Table>,
    index: HashMap<String, usize>,
    scope: Vec<String>,
    edges: Vec<Edge>,
}

impl PurgeGraph {
    pub async fn load() -> laravel::Result<Self> {
        let mut tables = introspect().await?;
        let index: HashMap<_, _> = tables
            .iter()
            .enumerate()
            .map(|(index, table)| (table.name.clone(), index))
            .collect();

        for (key, parent) in IMPLICIT_FOREIGN_KEYS {
            let (child, column) = key.split_once('.').expect("the key is `table.column`");
            let Some(table) = index.get(child).filter(|_| index.contains_key(*parent)) else {
                continue;
            };
            let table = &mut tables[*table];
            let Some(nullable) = table
                .columns
                .iter()
                .find(|item| item.name == column)
                .map(|item| item.nullable)
            else {
                continue;
            };
            table.foreign_keys.push(ForeignKey {
                column: column.to_owned(),
                parent: (*parent).to_owned(),
                nullable,
                sets_null: nullable,
            });
        }

        let mut graph = Self {
            tables,
            index,
            scope: Vec::new(),
            edges: Vec::new(),
        };
        graph.scope = graph
            .tables
            .iter()
            .map(|table| &table.name)
            .filter(|name| graph.has_tenant_column(name) || anchor_column(name).is_some())
            .filter(|name| !PROTECTED.contains(&name.as_str()))
            .cloned()
            .collect();
        graph.edges = graph.read_edges();

        Ok(graph)
    }

    /// The tables that a purge may delete from.
    pub fn scope_tables(&self) -> &[String] {
        &self.scope
    }

    pub fn is_scope(&self, table: &str) -> bool {
        self.scope.iter().any(|name| name == table)
    }

    pub fn has_tenant_column(&self, table: &str) -> bool {
        self.columns(table).iter().any(|column| column.name == "tenant_id")
    }

    pub fn columns(&self, table: &str) -> &[Column] {
        self.table(table).map_or(&[], |table| &table.columns)
    }

    /// Every foreign key of a table that has one column, without the one to the tenant itself.
    pub fn foreign_keys(&self, table: &str) -> &[ForeignKey] {
        self.table(table).map_or(&[], |table| &table.foreign_keys)
    }

    fn table(&self, name: &str) -> Option<&Table> {
        self.index.get(name).map(|index| &self.tables[*index])
    }

    /// The rows of `table` that belong to the tenant.
    pub fn owned_by(&self, table: &str, tenant_id: u64) -> laravel::Result<Builder> {
        let query = shared::table(table);
        if self.has_tenant_column(table) {
            return Ok(query.filter(col(format!("{table}.tenant_id")).eq(tenant_id)));
        }
        let (column, parent) = self.anchor(table)?;

        Ok(query.filter(col(format!("{table}.{column}")).is_in(tenant_ids(parent, tenant_id))))
    }

    /// How many of the rows belong to another tenant, or to none.
    pub async fn foreign_count(&self, table: &str, ids: &[u64], tenant_id: u64) -> laravel::Result<u64> {
        if ids.is_empty() {
            return Ok(0);
        }
        let query = shared::table(table).filter(col("id").is_in(ids));
        if self.has_tenant_column(table) {
            let foreign = col("tenant_id").is_null() | col("tenant_id").ne(tenant_id);

            return query.filter(foreign).count().await;
        }
        let (column, parent) = self.anchor(table)?;

        query
            .filter(col(column).is_not_in(tenant_ids(parent, tenant_id)))
            .count()
            .await
    }

    pub fn edges(&self) -> &[Edge] {
        &self.edges
    }

    fn read_edges(&self) -> Vec<Edge> {
        let mut edges = Vec::new();
        for child in &self.scope {
            for key in self.foreign_keys(child).iter().filter(|key| self.is_scope(&key.parent)) {
                let belongs = BELONGS_TO.contains(&format!("{child}.{}", key.column).as_str());
                edges.push(Edge {
                    child: child.clone(),
                    column: key.column.clone(),
                    parent: key.parent.clone(),
                    policy: if key.sets_null && !belongs {
                        Policy::Nullify
                    } else {
                        Policy::Cascade
                    },
                    nullable: key.nullable,
                });
            }
        }

        edges
    }

    pub fn children_of(&self, parent: &str) -> impl Iterator<Item = &Edge> {
        self.edges.iter().filter(move |edge| edge.parent == parent)
    }

    /// What happens to the child when the parent that `column` points at goes, or `None` when a
    /// purge can't delete that parent.
    pub fn policy_for(&self, child: &str, column: &str) -> Option<Policy> {
        self.edges
            .iter()
            .find(|edge| edge.child == child && edge.column == column)
            .map(|edge| edge.policy)
    }

    /// The links to the documents that a row of `child` is a part of.
    pub fn owners_of(&self, child: &str) -> impl Iterator<Item = &ForeignKey> {
        self.foreign_keys(child).iter().filter(move |key| {
            OWNERS
                .iter()
                .any(|owner| owner.child == child && owner.column == key.column)
        })
    }

    /// Children that go with a row of `parent`, but point at it without a foreign key.
    pub fn loose_links_to(&self, parent: &str) -> impl Iterator<Item = LooseLink> {
        LOOSE_EDGES.iter().flat_map(move |edge| {
            let targets = edge.targets.iter().filter(move |(_, table)| *table == parent);

            targets.map(|(type_value, _)| LooseLink {
                child: edge.child,
                type_column: edge.type_column,
                id_column: edge.id_column,
                type_value,
            })
        })
    }

    /// Children before the parents that they go with.
    pub fn deletion_order(&self) -> Vec<&str> {
        self.order(|edge| (edge.policy == Policy::Cascade).then_some((&edge.parent, &edge.child)))
    }

    /// Parents before the children that need them. A link that may be empty can point forward, so
    /// the restore sets it afterwards.
    pub fn insert_order(&self) -> Vec<&str> {
        self.order(|edge| (edge.policy == Policy::Cascade || !edge.nullable).then_some((&edge.child, &edge.parent)))
    }

    /// `rule` gives the table that an edge makes wait, and the table that it waits for.
    fn order(&self, rule: impl Fn(&Edge) -> Option<(&String, &String)>) -> Vec<&str> {
        let mut dependencies: Vec<(&str, Vec<&str>)> = self.scope.iter().map(|name| (name.as_str(), vec![])).collect();
        let position: HashMap<_, _> = self
            .scope
            .iter()
            .enumerate()
            .map(|(index, name)| (name, index))
            .collect();
        for (waits, target) in self.edges.iter().filter_map(rule) {
            dependencies[position[waits]].1.push(target);
        }

        table_topology::order(&dependencies)
    }

    /// Foreign keys through which a purge would change a table that it must not touch.
    pub fn violations(&self) -> Vec<String> {
        let kept = self.tables.iter().filter(|table| !self.is_scope(&table.name));

        kept.flat_map(|table| {
            table
                .foreign_keys
                .iter()
                .filter(|key| self.is_scope(&key.parent))
                .map(|key| format!("{}.{} → {}", table.name, key.column, key.parent))
        })
        .collect()
    }

    /// What an operator reads for the table.
    pub fn label(&self, table: &str) -> String {
        if let Some((_, label)) = LABELS.iter().find(|(name, _)| *name == table) {
            return (*label).to_owned();
        }
        let mut label = table.replace('_', " ");
        if let Some(first) = label.get_mut(..1) {
            first.make_ascii_uppercase();
        }

        label
    }

    /// The column that says which tenant a row without a `tenant_id` belongs to, and its parent.
    fn anchor(&self, table: &str) -> laravel::Result<(&'static str, &str)> {
        let column = anchor_column(table).ok_or_else(|| {
            exceptions::logic(format!(
                "{table} has neither a tenant_id nor an anchor in config/tenancy-purge.php."
            ))
        })?;
        let key = self
            .foreign_keys(table)
            .iter()
            .find(|key| key.column == column && self.has_tenant_column(&key.parent));

        key.map(|key| (column, key.parent.as_str()))
            .ok_or_else(|| exceptions::logic(format!("The anchor {table}.{column} is not an FK to a tenant table.")))
    }

    /// Whole rows, as PHP's `(array) $row` holds them: whole numbers, and everything else as the
    /// database's own text.
    pub async fn rows(&self, table: &str, query: Builder) -> laravel::Result<Vec<JsonRow>> {
        let columns = self.columns(table);
        let texts: Vec<_> = columns
            .iter()
            .map(|column| db::raw!(db::AssertSqlSafe(format!("CAST(`{table}`.`{}` AS CHAR)", column.name))))
            .collect();
        let rows: Vec<TextRow> = query.select(texts).get().await?;

        rows.into_iter()
            .map(|TextRow(values)| {
                let fields = columns.iter().zip(values).map(|(column, value)| {
                    let value = match value {
                        None => Value::Null,
                        Some(text) if column.integer => serde_json::from_str(&text)?,
                        Some(text) => Value::String(text),
                    };

                    Ok((column.name.clone(), value))
                });

                fields.collect()
            })
            .collect()
    }
}

/// What to insert to get a row of [`PurgeGraph::rows`] back.
pub fn values(row: &JsonRow) -> Values {
    row.iter()
        .fold(Values::new(), |values, (name, value)| values.set(name, bound(value)))
}

pub fn bound(value: &Value) -> db::Value<'static> {
    match value {
        Value::Null => db::Value::Text(None),
        Value::Bool(value) => (*value).into(),
        Value::Number(number) => match (number.as_u64(), number.as_i64()) {
            (Some(number), _) => number.into(),
            (None, Some(number)) => number.into(),
            (None, None) => number.as_f64().expect("a JSON number is a float").into(),
        },
        Value::String(text) => text.clone().into(),
        // json_encode never leaves an array in a row: a JSON column is a text.
        value => value.to_string().into(),
    }
}

/// Every table of the database, with its columns and foreign keys. The order is PHP's: a plan's
/// fingerprint depends on it.
async fn introspect() -> laravel::Result<Vec<Table>> {
    let connection = shared::connection()?;
    // A value that another database writes differently would spoil a backup, so it isn't tried.
    if !matches!(connection.driver(), Driver::MySql | Driver::MariaDb) {
        return Err(exceptions::runtime("The data purge has only been checked on MySQL."));
    }

    let columns: Vec<(String, String, String, String)> = connection
        .query(
            "SELECT c.table_name, c.column_name, c.is_nullable, CAST(c.data_type AS CHAR) \
             FROM information_schema.columns c JOIN information_schema.tables t \
             ON t.table_schema = c.table_schema AND t.table_name = c.table_name \
             WHERE c.table_schema = DATABASE() AND t.table_type = 'BASE TABLE' \
             ORDER BY t.table_name, c.ordinal_position",
        )
        .select_as()
        .await?;
    let mut tables: Vec<Table> = Vec::new();
    for (table, name, nullable, data_type) in columns {
        let column = Column {
            name,
            nullable: nullable == "YES",
            integer: data_type.ends_with("int"),
        };
        match tables.last_mut().filter(|last| last.name == table) {
            Some(last) => last.columns.push(column),
            None => tables.push(Table {
                name: table,
                columns: vec![column],
                foreign_keys: Vec::new(),
            }),
        }
    }

    // A key over more than one column isn't followed, and the link to the tenant isn't either.
    let keys: Vec<(String, String, String, String)> = connection
        .query(
            "SELECT k.table_name, MAX(k.column_name), MAX(k.referenced_table_name), MAX(r.delete_rule) \
             FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r \
             ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name \
             WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL \
             GROUP BY k.table_name, k.constraint_name HAVING COUNT(*) = 1 \
             ORDER BY k.table_name, k.constraint_name",
        )
        .select_as()
        .await?;
    let index: HashMap<String, usize> = tables
        .iter()
        .enumerate()
        .map(|(index, table)| (table.name.clone(), index))
        .collect();
    for (table, column, parent, delete_rule) in keys {
        if column == "tenant_id" {
            continue;
        }
        let Some(index) = index.get(&table) else { continue };
        let table = &mut tables[*index];
        let nullable = table.columns.iter().any(|item| item.name == column && item.nullable);
        table.foreign_keys.push(ForeignKey {
            column,
            parent,
            nullable,
            sets_null: delete_rule.eq_ignore_ascii_case("SET NULL"),
        });
    }

    Ok(tables)
}

/// `SELECT id FROM $parent WHERE tenant_id = $tenantId`.
fn tenant_ids(parent: &str, tenant_id: u64) -> Builder {
    shared::table(parent)
        .select(["id"])
        .filter(col("tenant_id").eq(tenant_id))
}

fn anchor_column(table: &str) -> Option<&'static str> {
    ANCHORED
        .iter()
        .find(|(name, _)| *name == table)
        .map(|(_, column)| *column)
}

struct TextRow(Vec<Option<String>>);

impl FromRow for TextRow {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        (0..row.len())
            .map(|index| row.try_get(index))
            .collect::<laravel::Result<_>>()
            .map(Self)
    }
}
