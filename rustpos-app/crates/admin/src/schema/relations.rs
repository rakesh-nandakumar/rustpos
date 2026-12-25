//! `->relationship(..)` of selects, checkbox lists and repeaters: loading their state from the
//! database and saving it back, and the relations that an infolist's entries read.

use std::collections::BTreeSet;
use std::sync::Arc;

use data::support::exceptions::not_ported;
use data::support::{clock, shared};
use futures_util::future::BoxFuture;
use laravel::db::{Condition, col, values};
use serde_json::{Map, Value, json};

use super::tree::{Branch, Node, Tree};
use super::{Kind, Relationship, state, validation};
use crate::query::Query;
use crate::record::{Record, Related};
use crate::registry::{self, ModelEntry, Relation, RelationKind};
use crate::value::{self, State, to_db};

/// A component's relation, with the record that it starts from, once there's one.
pub(crate) struct Link<'a> {
    pub relationship: &'a Relationship,
    pub relation: &'static Relation,
    pub model: &'static ModelEntry,
    pub owner: Option<Record>,
}

impl<'a> Link<'a> {
    pub fn of(node: &'a Node) -> laravel::Result<Option<Self>> {
        let Some(relationship) = &node.relationship else {
            return Ok(None);
        };
        let relation = registry::model(node.container.model)?.relation(&relationship.name)?;

        Ok(Some(Self {
            relationship,
            relation,
            model: registry::model(relation.class)?,
            owner: node.container.cx.any_record(),
        }))
    }

    /// The related model's rows, whoever they belong to.
    pub async fn everyone(&self, node: &Node) -> laravel::Result<Query> {
        self.relationship
            .limit(
                &node.cx,
                visible(self.relation, self.model, &self.relationship.pivot).await?,
            )
            .await
    }

    /// The rows of the record.
    async fn own(&self, node: &Node) -> laravel::Result<Option<Query>> {
        let Some(owner) = &self.owner else { return Ok(None) };
        let query = visible(self.relation, self.model, &self.relationship.pivot).await?;
        let condition = belonging(owner, self.relation, self.model, &self.relationship.pivot).await?;

        self.relationship
            .limit(&node.cx, query.filter(condition))
            .await
            .map(Some)
    }

    /// The column that an option's value comes from.
    pub fn option_key(&self) -> &'static str {
        match self.relation.kind {
            RelationKind::BelongsTo { owner_key, .. } => owner_key,
            _ => self.model.key,
        }
    }
}

/// With pivot values, the relation's own condition is their `wherePivot`: it is asked of the pivot
/// table ([`pivot_keys`]), since the related table has no such column.
async fn visible(relation: &Relation, model: &ModelEntry, pivot: &Map<String, Value>) -> laravel::Result<Query> {
    let query = (model.query)(relation.without).await?;

    Ok(match relation.limit {
        Some(limit) if pivot.is_empty() => limit(query),
        _ => query,
    })
}

/// What makes a row the owner's.
async fn belonging(
    owner: &Record,
    relation: &Relation,
    model: &ModelEntry,
    pivot: &Map<String, Value>,
) -> laravel::Result<Condition> {
    let column = |name: &str| col(format!("{}.{name}", model.table));

    Ok(match relation.kind {
        RelationKind::BelongsTo { foreign_key, owner_key } => column(owner_key).eq(to_db(&owner.get(foreign_key))),
        RelationKind::HasOne { foreign_key, local_key } | RelationKind::HasMany { foreign_key, local_key } => {
            column(foreign_key).eq(to_db(&owner.get(local_key)))
        }
        RelationKind::BelongsToMany { .. } => column(model.key).is_in(
            pivot_keys(owner, relation, pivot)
                .await?
                .iter()
                .map(to_db)
                .collect::<Vec<_>>(),
        ),
        RelationKind::MorphOne { type_column, id_column } | RelationKind::MorphMany { type_column, id_column } => {
            column(type_column).eq(owner.class()) & column(id_column).eq(to_db(&owner.key()))
        }
        RelationKind::MorphTo { .. } => return not_ported("MorphTo"),
    })
}

fn pivot_condition(owner: &Record, foreign_key: &str, pivot: &Map<String, Value>) -> Condition {
    let condition = col(foreign_key.to_owned()).eq(to_db(&owner.key()));

    pivot.iter().fold(condition, |condition, (name, value)| {
        condition & col(name).eq(to_db(value))
    })
}

/// The keys that a many-to-many relation's table has for the owner.
async fn pivot_keys(owner: &Record, relation: &Relation, values: &Map<String, Value>) -> laravel::Result<Vec<Value>> {
    let RelationKind::BelongsToMany {
        pivot,
        foreign_key,
        related_key,
    } = relation.kind
    else {
        return Ok(Vec::new());
    };
    let keys = shared::table(pivot)
        .filter(pivot_condition(owner, foreign_key, values))
        .pluck::<u64>(related_key);

    Ok(keys.await?.into_iter().map(Value::from).collect())
}

// What an infolist reads.

/// `data_get($record, 'customer.name')`: a relation that nobody loaded is asked for, as Eloquent does.
pub(crate) fn read<'a>(record: &'a Record, path: &'a str) -> BoxFuture<'a, laravel::Result<Value>> {
    Box::pin(async move {
        let (name, rest) = path.split_once('.').unwrap_or((path, ""));
        if !rest.is_empty() {
            match record.related(name) {
                Some(Related::One(None)) => return Ok(Value::Null),
                Some(Related::One(Some(row))) => return read(row, rest).await,
                Some(Related::Many(rows)) => {
                    let mut values = Vec::new();
                    for row in rows {
                        values.push(read(row, rest).await?);
                    }
                    return Ok(values.into());
                }
                _ => {}
            }
        }
        let known = record.related(name).is_some() || !record.get(path).is_null() || has_column(record, name);
        if known {
            return Ok(record.get(path));
        }
        let Some((relation, records)) = related(record, name).await? else {
            return Ok(Value::Null);
        };
        let mut values = Vec::new();
        for row in &records {
            values.push(if rest.is_empty() {
                row.attributes()
            } else {
                read(row, rest).await?
            });
        }

        Ok(if is_single(relation) {
            values.pop().unwrap_or_default()
        } else {
            flattened(values)
        })
    })
}

/// An entry reads a relation's rows as one list, without the blank ones.
fn flattened(values: Vec<Value>) -> Value {
    let filled: Vec<Value> = values
        .into_iter()
        .flat_map(|value| match value {
            Value::Array(values) => values,
            value => vec![value],
        })
        .filter(State::filled)
        .collect();

    if filled.is_empty() { Value::Null } else { filled.into() }
}

fn has_column(record: &Record, name: &str) -> bool {
    record.attributes().get(name).is_some()
}

fn is_single(relation: &Relation) -> bool {
    matches!(
        relation.kind,
        RelationKind::BelongsTo { .. } | RelationKind::HasOne { .. } | RelationKind::MorphOne { .. }
    )
}

/// The rows of a record's relation, or `None` when it has no such relation.
async fn related(record: &Record, name: &str) -> laravel::Result<Option<(&'static Relation, Vec<Record>)>> {
    let Ok(owner) = registry::model(record.class()) else {
        return Ok(None);
    };
    let Ok(relation) = owner.relation(name) else {
        return Ok(None);
    };
    let model = registry::model(relation.class)?;
    let condition = belonging(record, relation, model, &Map::new()).await?;
    let query = visible(relation, model, &Map::new()).await?.filter(condition);

    Ok(Some((relation, query.all().await?)))
}

/// The rows of a repeatable entry that shows a relation.
pub(crate) async fn related_records(record: &Record, name: &str) -> laravel::Result<Option<Vec<Record>>> {
    match record.related(name) {
        Some(Related::Many(records)) => return Ok(Some(records.clone())),
        Some(_) => return Ok(None),
        None if has_column(record, name) => return Ok(None),
        None => {}
    }

    Ok(related(record, name)
        .await?
        .filter(|(relation, _)| !is_single(relation))
        .map(|(_, records)| records))
}

// A repeater's rows.

/// The rows that the database has, by the key that the state gives them: `record-7`.
pub(crate) struct Rows {
    pub model: &'static ModelEntry,
    records: Vec<(String, Record)>,
}

impl Rows {
    /// `getCachedExistingRecords()`, for a repeater with a relationship.
    pub async fn of(node: &Node) -> laravel::Result<Option<Arc<Self>>> {
        let Some(link) = Link::of(node)? else { return Ok(None) };
        let owner = link.owner.as_ref().map(Record::key).unwrap_or_default();
        let place = format!("{} {owner}", node.path());
        let known = node.cx.rows().get(&place).cloned();
        if known.is_some() {
            return Ok(known);
        }
        let mut records = Vec::new();
        if let Some(query) = link.own(node).await? {
            let query = match node.props.text("orderColumn", &node.cx).await? {
                Some(column) => query.order_by(col(format!("{}.{column}", link.model.table)).asc()),
                None => query,
            };
            for record in query.all().await? {
                records.push((format!("record-{}", record.key().text()), record));
            }
        }
        let rows = Arc::new(Self {
            model: link.model,
            records,
        });
        node.cx.rows().insert(place, rows.clone());

        Ok(Some(rows))
    }

    pub fn find(&self, key: &str) -> Option<&Record> {
        self.records
            .iter()
            .find(|(known, _)| known == key)
            .map(|(_, record)| record)
    }

    fn forget(node: &Node) {
        let place = format!("{} ", node.path());
        node.cx.rows().retain(|known, _| !known.starts_with(&place));
    }
}

// Loading.

/// `loadStateFromRelationships()`: whether there was something to load.
pub(crate) async fn load(node: &Node) -> laravel::Result<bool> {
    if node.container.cx.any_record().is_none() {
        return Ok(false);
    }
    if let Some(load) = &node.hooks.load_relationship {
        load(node.cx.clone()).await?;
        return Ok(true);
    }
    if node.relationship.is_none() {
        return Ok(false);
    }
    if node.kind == Kind::Repeater {
        load_rows(node).await?;
    } else if node.state().blank() {
        load_keys(node).await?;
    }

    Ok(true)
}

async fn load_rows(node: &Node) -> laravel::Result<()> {
    Rows::forget(node);
    let Some(rows) = Rows::of(node).await? else {
        return Ok(());
    };
    let state = rows
        .records
        .iter()
        .map(|(key, record)| (key.clone(), record.attributes()));
    node.set_state(state.collect::<Map<_, _>>().into());

    Ok(())
}

/// `fillStateFromRelationship()`: the related rows' keys.
async fn load_keys(node: &Node) -> laravel::Result<()> {
    let Some(link) = Link::of(node)? else { return Ok(()) };
    let Some(query) = link.own(node).await? else {
        return Ok(());
    };
    let keys = query.pluck(link.option_key()).await?;
    let state = match link.relation.kind {
        RelationKind::BelongsToMany { .. } | RelationKind::HasMany { .. } if holds_list(node).await? => {
            keys.iter().map(|key| Value::from(key.text())).collect()
        }
        _ => keys.into_iter().next().unwrap_or_default(),
    };
    node.set_state(state);

    Ok(())
}

async fn holds_list(node: &Node) -> laravel::Result<bool> {
    Ok(node.kind == Kind::CheckboxList || node.flag("multiple").await?)
}

// Saving.

/// Whether a component saves something of its own.
pub(crate) fn has_any(tree: &Tree) -> bool {
    let mut has_any = false;
    tree.each(&mut |branch| has_any |= saves(&branch.node));
    has_any
}

fn saves(node: &Node) -> bool {
    node.relationship.is_some() || node.hooks.save_relationship.is_some()
}

/// `saveRelationships()`, the inner components first.
pub(crate) fn save(tree: &Tree) -> BoxFuture<'_, laravel::Result<()>> {
    Box::pin(async move {
        for branch in &tree.branches {
            if !has_any_in(branch) {
                continue;
            }
            if !branch.node.hidden().await? && !branch.node.disabled().await? {
                for tree in &branch.trees {
                    save(tree).await?;
                }
            }
            save_own(branch).await?;
        }

        Ok(())
    })
}

fn has_any_in(branch: &Branch) -> bool {
    saves(&branch.node) || branch.trees.iter().any(has_any)
}

async fn save_own(branch: &Branch) -> laravel::Result<()> {
    let node = &branch.node;
    if !saves(node) || node.container.cx.any_record().is_none() || node.hidden().await? || !node.saved().await? {
        return Ok(());
    }
    if let Some(save) = &node.hooks.save_relationship {
        return save(node.cx.clone()).await;
    }

    match node.kind {
        Kind::Repeater => save_rows(branch).await,
        _ => save_keys(node).await,
    }
}

/// `saveStateToRelationship()`. A `BelongsTo` is its foreign key, which the form's data has.
async fn save_keys(node: &Node) -> laravel::Result<()> {
    let Some(link) = Link::of(node)? else { return Ok(()) };
    let Some(owner) = &link.owner else { return Ok(()) };
    let RelationKind::BelongsToMany {
        pivot,
        foreign_key,
        related_key,
    } = link.relation.kind
    else {
        return match link.relation.kind {
            RelationKind::BelongsTo { .. } => Ok(()),
            _ => not_ported("Select::saveStateToRelationship"),
        };
    };
    let state = node.state();
    let chosen: BTreeSet<i64> = match &state {
        Value::Null => BTreeSet::new(),
        Value::Array(keys) => keys.iter().map(State::int).collect(),
        key => BTreeSet::from([key.int()]),
    };

    // Only the rows that the form can show are taken away.
    let shown = link
        .own(node)
        .await?
        .map(|query| async move { query.pluck(link.model.key).await });
    let shown = match shown {
        Some(keys) => keys.await?,
        None => Vec::new(),
    };
    let removed: Vec<i64> = shown
        .iter()
        .map(State::int)
        .filter(|key| !chosen.contains(key))
        .collect();
    let values = &link.relationship.pivot;
    if !removed.is_empty() {
        let condition = pivot_condition(owner, foreign_key, values) & col(related_key).is_in(removed);
        shared::table(pivot).filter(condition).delete().await?;
    }

    let known: BTreeSet<i64> = pivot_keys(owner, link.relation, values)
        .await?
        .iter()
        .map(State::int)
        .collect();
    for key in chosen.difference(&known) {
        let mut row = values! {}.set(foreign_key, to_db(&owner.key())).set(related_key, *key);
        for (name, value) in values {
            row = row.set(name.clone(), to_db(value));
        }
        if link.relationship.has_pivot_timestamps {
            row = row.set("created_at", clock::now()).set("updated_at", clock::now());
        }
        shared::table(pivot).insert(row).await?;
    }

    Ok(())
}

/// `saveToRelationship()` of a repeater: deletes the rows that are gone, then saves the others.
async fn save_rows(branch: &Branch) -> laravel::Result<()> {
    let node = &branch.node;
    let (Some(link), Some(rows)) = (Link::of(node)?, Rows::of(node).await?) else {
        return Ok(());
    };
    let Some(owner) = &link.owner else { return Ok(()) };
    let state = node.state();
    for (key, record) in &rows.records {
        if state.get(key).is_none() {
            (link.model.delete)(record.clone()).await?;
        }
    }

    let order_column = node.props.text("orderColumn", &node.cx).await?;
    for (index, row) in branch.trees.iter().enumerate() {
        let mut data = row_data(row).await?;
        if let Some(column) = &order_column {
            value::set(&mut data, column, (index + 1).into());
        }
        let key = row.container.path().rsplit('.').next().unwrap_or_default();
        if let Some(record) = rows.find(key) {
            (link.model.update)(record.clone(), data).await?;
            continue;
        }
        if let Some(mutate) = &node.hooks.before_row_create {
            data = mutate(node.cx.with_state(data)).await?;
        }
        if data.is_null() {
            continue;
        }
        let record = create_row(&link, owner, data).await?;
        save(&Tree::grow(Arc::new(row.container.with_record(record))).await?).await?;
    }
    Rows::forget(node);

    Ok(())
}

/// `$item->getState(shouldCallHooksBefore: false)`: validates the row again, as Filament does.
async fn row_data(row: &Tree) -> laravel::Result<Value> {
    state::read(row, validation::validate(row).await?).await
}

/// `$relationship->save($record)`, which sets the row's keys to its owner.
async fn create_row(link: &Link<'_>, owner: &Record, data: Value) -> laravel::Result<Record> {
    let own = match link.relation.kind {
        RelationKind::HasMany { foreign_key, local_key } => json!({ foreign_key: owner.get(local_key) }),
        RelationKind::MorphMany { type_column, id_column } => {
            json!({ type_column: owner.class(), id_column: owner.key() })
        }
        _ => return not_ported("Repeater::saveToRelationship on this kind of relationship"),
    };

    link.model.create_with(data, own).await
}
