//! `App\Services\Tenancy\DataPurge\DataRestoreService`: puts the rows of a purge back. The tenant usually went on working since,
//! so every row is fitted to how things are now:
//!
//! - a document number that was given out again becomes the next free one;
//! - a link to a row that is gone is cleared, when the row can be without it;
//! - a row that can't be without a missing parent is left out, with everything that hangs off it;
//! - a row whose id, or another value that must be unique, is taken is left out;
//! - a document comes back whole or not at all.
//!
//! The report names all of that. [`check`] does the same work and takes it back, so the preview
//! can't differ from the restore.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::db::{self, DatabaseError, Values, col};
use laravel::model::update;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::purge_config::DOCUMENT_NUMBERS;
use super::purge_graph::{self, JsonRow, Policy, PurgeGraph};
use super::purge_plan::Ids;
use super::tenant_state_reconciler::{self as reconciler, Change};
use super::{aborted, data_purge_audit, exclusively, purge_backup, purge_caches, purge_planner};
use crate::document_number_service;
use crate::models::central::{CentralAdmin, Tenant, TenantDataPurge};
use crate::support::exceptions;
use crate::support::json::PhpJson;
use crate::support::{clock, php, shared};
use crate::tenancy::Scoped;

/// How many of the skipped and of the renumbered rows the report names.
const SAMPLE_LIMIT: usize = 100;

/// How many values one INSERT may bind.
const INSERT_PARAMS: usize = 20_000;

const CHUNK: usize = 500;

#[derive(Clone, Debug, Default, Serialize)]
pub struct Report {
    /// Whether everything was taken back again. The history row doesn't hold it.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub dry_run: Option<bool>,
    /// How many rows of each table came back.
    pub restored: BTreeMap<String, usize>,
    pub total_restored: usize,
    pub skipped: Skipped,
    pub renumbered: Renumbered,
    /// How many links were cleared, by `table.column`.
    pub unlinked: BTreeMap<String, usize>,
    pub relinked: u64,
    pub state_repairs_reverted: u64,
    pub state_repairs_left_alone: u64,
    /// Columns that the backup has and the table no longer does.
    pub dropped_columns: BTreeMap<String, Vec<String>>,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct Skipped {
    pub total: usize,
    pub by_table: BTreeMap<String, usize>,
    pub samples: Vec<SkippedRow>,
}

#[derive(Clone, Debug, Serialize)]
pub struct SkippedRow {
    pub table: String,
    pub id: u64,
    pub reason: String,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct Renumbered {
    pub total: usize,
    pub samples: Vec<NewNumber>,
}

#[derive(Clone, Debug, Serialize)]
pub struct NewNumber {
    pub table: String,
    pub column: &'static str,
    pub from: String,
    pub to: String,
}

/// Reports what a restore would do, and leaves everything as it is.
pub async fn check(purge: &TenantDataPurge) -> laravel::Result<Report> {
    run(&mut purge.clone(), None).await
}

/// From a request, run it in `laravel::task::background`: see [`data_purge`](super).
pub async fn restore(purge: &mut TenantDataPurge, admin: &CentralAdmin) -> laravel::Result<Report> {
    let report = run(purge, Some(admin)).await?;

    purge_caches::flush(purge.tenant_id).await?;

    let tenant = Tenant::unscoped().find_or_fail(purge.tenant_id).await?;
    let count = |number: usize| php::number_format(number as f64, 0);
    let mut details = Map::new();
    details.insert("purge".into(), json!(purge.uuid));
    details.insert("restored".into(), json!(report.total_restored));
    details.insert("skipped".into(), json!(report.skipped.total));
    data_purge_audit::record(
        &tenant,
        Some(admin),
        "tenant.data_restored",
        &format!(
            "Central admin {} restored {} record(s) from purge {} ({} skipped, {} renumbered).",
            admin.email,
            count(report.total_restored),
            purge.uuid,
            count(report.skipped.total),
            count(report.renumbered.total),
        ),
        details,
    )
    .await?;

    Ok(report)
}

/// Without an `admin`, everything is rolled back in the end.
async fn run(purge: &mut TenantDataPurge, admin: Option<&CentralAdmin>) -> laravel::Result<Report> {
    assert_restorable(purge).await?;

    let mut report = exclusively(purge.tenant_id, async || {
        let mut transaction = shared::connection()?.begin().await?;
        let result = transaction.scope(async |_| replay_and_record(purge, admin).await).await;
        if result.is_ok() && admin.is_some() {
            transaction.commit().await?;
        } else {
            transaction.rollback().await?;
        }

        result
    })
    .await?;
    report.dry_run = Some(admin.is_none());

    Ok(report)
}

async fn replay_and_record(purge: &mut TenantDataPurge, admin: Option<&CentralAdmin>) -> laravel::Result<Report> {
    let report = replay(purge).await?;
    if let Some(admin) = admin {
        update!(purge {
            status: TenantDataPurge::STATUS_RESTORED,
            restored_at: clock::now(),
            restored_by: admin.id,
            restore_summary: PhpJson(json!(report)),
        })
        .await?;
    }

    Ok(report)
}

async fn assert_restorable(purge: &TenantDataPurge) -> laravel::Result<()> {
    if purge.status == TenantDataPurge::STATUS_RESTORED {
        return Err(aborted("This purge was already restored."));
    }
    if purge.status == TenantDataPurge::STATUS_EXPIRED || purge.expires_at.is_some_and(clock::is_past) {
        return Err(aborted("This backup has expired and was removed."));
    }
    let path = match &purge.backup_path {
        Some(path) if purge_backup::exists(path).await? => path,
        _ => return Err(aborted("The backup file for this purge is missing.")),
    };
    if purge.backup_sha256.as_deref() != Some(purge_backup::checksum(path).await?.as_str()) {
        return Err(aborted(
            "The backup file failed its integrity check and cannot be restored.",
        ));
    }
    if Tenant::scoped().await?.find(purge.tenant_id).await?.is_none() {
        return Err(aborted("The tenant this purge belongs to no longer exists."));
    }

    Ok(())
}

async fn replay(purge: &TenantDataPurge) -> laravel::Result<Report> {
    let graph = PurgeGraph::load().await?;
    let mut restore = Restore::new(&graph, purge.tenant_id);
    let mut nullify = Vec::new();
    let mut changes: Vec<Change> = Vec::new();
    let mut is_complete = false;

    let path = purge.backup_path.as_deref().unwrap_or_default();
    for record in purge_backup::read(path)? {
        let mut record = record?;
        match record["type"].as_str() {
            Some("header") => restore.start(&record)?,
            Some("rows") => {
                if !restore.is_started {
                    return Err(aborted("The backup file is corrupted (no header)."));
                }
                let table = record["table"].as_str().unwrap_or_default().to_owned();
                let rows = serde_json::from_value(record["rows"].take())?;
                restore.rows(&table, rows).await?;
            }
            Some("nullify") => nullify.push(record),
            Some("reconcile") => changes.extend(serde_json::from_value::<Vec<Change>>(record["changes"].take())?),
            Some("footer") => is_complete = true,
            _ => {}
        }
    }
    if !restore.is_started || !is_complete {
        return Err(aborted("The backup file is incomplete and cannot be restored."));
    }

    restore.undo_partial_documents().await?;
    restore.apply_deferred().await?;
    for record in &nullify {
        restore.relink(record).await?;
    }
    let reverted = reconciler::revert(purge.tenant_id, &changes).await?;
    restore.report.state_repairs_reverted = reverted.reverted;
    restore.report.state_repairs_left_alone = reverted.left_alone;

    Ok(restore.report)
}

/// A link to set once every row had its chance to come back.
struct Deferred {
    table: String,
    id: u64,
    column: String,
    parent: String,
    value: u64,
}

/// The ids of each table.
type Known = HashMap<String, HashSet<u64>>;

struct Restore<'a> {
    graph: &'a PurgeGraph,
    tenant_id: u64,
    is_started: bool,
    /// Each table's place in the backup.
    position: HashMap<String, usize>,
    backup_columns: HashMap<String, Vec<String>>,
    /// Rows that exist now.
    known: Known,
    inserted: Known,
    /// Documents that lost a part.
    partial_owners: BTreeMap<String, Vec<u64>>,
    /// Ids of the backup that another, newer row has now.
    taken: Known,
    deferred: Vec<Deferred>,
    /// The last number given out, by table, column and prefix.
    allocated: HashMap<(&'static str, &'static str, String), u64>,
    report: Report,
}

impl<'a> Restore<'a> {
    fn new(graph: &'a PurgeGraph, tenant_id: u64) -> Self {
        Self {
            graph,
            tenant_id,
            is_started: false,
            position: HashMap::new(),
            backup_columns: HashMap::new(),
            known: HashMap::new(),
            inserted: HashMap::new(),
            partial_owners: BTreeMap::new(),
            taken: HashMap::new(),
            deferred: Vec::new(),
            allocated: HashMap::new(),
            report: Report::default(),
        }
    }

    fn start(&mut self, header: &Value) -> laravel::Result<()> {
        let is_ours = header["version"].as_u64() == Some(purge_backup::VERSION)
            && header["tenant_id"].as_u64() == Some(self.tenant_id);
        if !is_ours {
            return Err(aborted(
                "The backup does not belong to this tenant or was made by an incompatible version.",
            ));
        }
        let order: Vec<String> = serde_json::from_value(header["order"].clone())?;
        self.position = order
            .into_iter()
            .enumerate()
            .map(|(index, table)| (table, index))
            .collect();
        // PHP writes it as `[]` when the purge deleted nothing.
        self.backup_columns = match &header["columns"] {
            Value::Object(columns) => serde_json::from_value(Value::Object(columns.clone()))?,
            _ => HashMap::new(),
        };
        self.is_started = true;

        Ok(())
    }

    async fn rows(&mut self, table: &str, mut rows: Vec<JsonRow>) -> laravel::Result<()> {
        if !self.graph.is_scope(table) {
            return Err(aborted(format!(
                "The backup contains \"{table}\", which a restore may never write to."
            )));
        }

        let current: HashSet<&str> = self
            .graph
            .columns(table)
            .iter()
            .map(|column| column.name.as_str())
            .collect();
        let saved = self.backup_columns.get(table);
        let dropped: Vec<String> = saved
            .into_iter()
            .flatten()
            .filter(|column| !current.contains(column.as_str()))
            .cloned()
            .collect();
        if !dropped.is_empty() {
            self.report.dropped_columns.insert(table.to_owned(), dropped);
        }

        let is_tenanted = self.graph.has_tenant_column(table);
        for row in &mut rows {
            row.retain(|column, _| {
                current.contains(column.as_str()) && saved.is_none_or(|saved| saved.contains(column))
            });
            if is_tenanted {
                row.insert("tenant_id".to_owned(), self.tenant_id.into());
            }
        }

        let rows = self.drop_taken_ids(table, rows).await?;
        let rows = self.renumber(table, rows).await?;
        let rows = self.resolve_links(table, rows).await?;

        self.insert(table, rows).await
    }

    async fn drop_taken_ids(&mut self, table: &str, rows: Vec<JsonRow>) -> laravel::Result<Vec<JsonRow>> {
        let ids = rows.iter().map(id).collect::<laravel::Result<Vec<u64>>>()?;
        let taken: Vec<u64> = shared::table(table).filter(col("id").is_in(&ids)).pluck("id").await?;
        let taken: HashSet<u64> = taken.into_iter().collect();

        let mut kept = Vec::with_capacity(rows.len());
        for (row, id) in rows.into_iter().zip(ids) {
            if taken.contains(&id) {
                // The row with this id is another one: nothing of the backup may hang off it.
                self.taken.entry(table.to_owned()).or_default().insert(id);
                self.skip(table, id, "its id was taken by a newer record", &row);
            } else {
                kept.push(row);
            }
        }

        Ok(kept)
    }

    async fn renumber(&mut self, table: &str, mut rows: Vec<JsonRow>) -> laravel::Result<Vec<JsonRow>> {
        for series in DOCUMENT_NUMBERS.iter().filter(|series| series.table == table) {
            let column = series.column;
            let numbers: Vec<String> = rows.iter().filter_map(|row| text(row.get(column)?)).collect();
            if numbers.is_empty() {
                continue;
            }
            let taken: Vec<String> = shared::table(table)
                .filter(col("tenant_id").eq(self.tenant_id))
                .filter(col(column).is_in(&numbers))
                .pluck(column)
                .await?;
            let taken: HashSet<String> = taken.into_iter().collect();
            // A number of this very group must not be given out again.
            let mut in_group: HashSet<String> = numbers.into_iter().collect();

            let mut kept = Vec::with_capacity(rows.len());
            for mut row in rows {
                let old = row.get(column).and_then(text).filter(|number| taken.contains(number));
                let Some(old) = old else {
                    kept.push(row);
                    continue;
                };
                let new = loop {
                    match self.next_number(series.table, column, series.kind, &old).await? {
                        Some(number) if in_group.contains(&number) || taken.contains(&number) => {}
                        number => break number,
                    }
                };
                let Some(new) = new else {
                    let reason = format!("its number \"{old}\" is in use and cannot be renumbered");
                    self.skip(table, id(&row)?, &reason, &row);
                    continue;
                };

                row.insert(column.to_owned(), new.clone().into());
                in_group.insert(new.clone());
                self.report.renumbered.total += 1;
                if self.report.renumbered.samples.len() < SAMPLE_LIMIT {
                    self.report.renumbered.samples.push(NewNumber {
                        table: table.to_owned(),
                        column,
                        from: old,
                        to: new,
                    });
                }
                kept.push(row);
            }
            rows = kept;
        }

        Ok(rows)
    }

    /// The next free number of the series that `old` belongs to, or `None` when it's in no series.
    async fn next_number(
        &mut self,
        table: &'static str,
        column: &'static str,
        kind: &str,
        old: &str,
    ) -> laravel::Result<Option<String>> {
        let Some(parsed) = document_number_service::parse(kind, old) else {
            return Ok(None);
        };
        let key = (table, column, parsed.prefix.clone());
        let last = match self.allocated.get(&key) {
            Some(last) => *last,
            None => {
                let numbers: Vec<String> = shared::table(table)
                    .filter(col("tenant_id").eq(self.tenant_id))
                    .filter(col(column).like(format!("{}%", parsed.prefix)))
                    .pluck(column)
                    .await?;

                numbers
                    .iter()
                    .filter_map(|number| document_number_service::parse(kind, number))
                    .filter(|current| current.prefix == parsed.prefix)
                    .map(|current| current.number)
                    .max()
                    .unwrap_or(0)
            }
        };
        self.allocated.insert(key, last + 1);

        Ok(Some(format!(
            "{}{:0width$}",
            parsed.prefix,
            last + 1,
            width = parsed.width
        )))
    }

    /// Follows the rule of each foreign key: keep the link, clear it, put it off, or leave the row
    /// out.
    async fn resolve_links(&mut self, table: &str, rows: Vec<JsonRow>) -> laravel::Result<Vec<JsonRow>> {
        let graph = self.graph;
        let keys = graph.foreign_keys(table);
        // For each key the parents that exist, or `None` when its links are put off.
        let mut existing: Vec<Option<HashSet<u64>>> = Vec::with_capacity(keys.len());
        for key in keys {
            let points_forward = key.parent == table
                || match (self.position.get(&key.parent), self.position.get(table)) {
                    (Some(parent), Some(child)) => parent > child,
                    _ => false,
                };
            if key.nullable && points_forward && graph.policy_for(table, &key.column) == Some(Policy::Nullify) {
                existing.push(None);
                continue;
            }
            let parents: Vec<u64> = rows.iter().filter_map(|row| row.get(&key.column)?.as_u64()).collect();
            existing.push(Some(self.existing(&key.parent, &parents).await?));
        }

        let mut kept = Vec::with_capacity(rows.len());
        'rows: for mut row in rows {
            for (key, existing) in keys.iter().zip(&existing) {
                let Some(value) = row.get(&key.column).and_then(Value::as_u64) else {
                    continue;
                };
                match existing {
                    Some(parents) if parents.contains(&value) => continue,
                    Some(_) => {
                        let belongs = graph.policy_for(table, &key.column) == Some(Policy::Cascade);
                        if belongs || !key.nullable {
                            let parent = graph.label(&key.parent);
                            let reason = format!("the {parent} it belongs to (#{value}) no longer exists");
                            self.skip(table, id(&row)?, &reason, &row);
                            continue 'rows;
                        }
                        let link = format!("{table}.{}", key.column);
                        *self.report.unlinked.entry(link).or_default() += 1;
                    }
                    None => self.deferred.push(Deferred {
                        table: table.to_owned(),
                        id: id(&row)?,
                        column: key.column.clone(),
                        parent: key.parent.clone(),
                        value,
                    }),
                }
                row.insert(key.column.clone(), Value::Null);
            }
            kept.push(row);
        }

        Ok(kept)
    }

    async fn insert(&mut self, table: &str, rows: Vec<JsonRow>) -> laravel::Result<()> {
        let Some(columns) = rows.first().map(JsonRow::len) else {
            return Ok(());
        };
        for chunk in rows.chunks((INSERT_PARAMS / columns.max(1)).max(1)) {
            match insert_rows(table, chunk).await {
                Ok(()) => self.note_inserted(table, chunk)?,
                Err(error) if error.downcast_ref::<DatabaseError>().is_none() => return Err(error),
                // One bad row must not keep the others out.
                Err(_) => {
                    for row in chunk {
                        self.insert_one(table, row).await?;
                    }
                }
            }
        }

        Ok(())
    }

    async fn insert_one(&mut self, table: &str, row: &JsonRow) -> laravel::Result<()> {
        let Err(error) = insert_rows(table, std::slice::from_ref(row)).await else {
            return self.note_inserted(table, std::slice::from_ref(row));
        };
        let reason = if db::is_unique_violation(&error) {
            "a record with the same unique value already exists"
        } else if db::is_foreign_key_violation(&error) {
            "a record it depends on no longer exists"
        } else if let Some(cause) = error.downcast_ref::<DatabaseError>() {
            return Err(aborted(format!(
                "Restoring {} failed: {} Nothing was restored.",
                self.graph.label(table),
                exceptions::pdo_message(cause)
            )));
        } else {
            return Err(error);
        };
        self.skip(table, id(row)?, reason, row);

        Ok(())
    }

    fn note_inserted(&mut self, table: &str, rows: &[JsonRow]) -> laravel::Result<()> {
        for row in rows {
            let id = id(row)?;
            self.known.entry(table.to_owned()).or_default().insert(id);
            self.inserted.entry(table.to_owned()).or_default().insert(id);
        }
        *self.report.restored.entry(table.to_owned()).or_default() += rows.len();
        self.report.total_restored += rows.len();

        Ok(())
    }

    /// Leaves a row out, and remembers the document that it was a part of.
    fn skip(&mut self, table: &str, id: u64, reason: &str, row: &JsonRow) {
        self.count_skipped(table, 1);
        self.sample_skipped(table, id, reason);

        for owner in self.graph.owners_of(table) {
            if let Some(document) = row.get(&owner.column).and_then(Value::as_u64) {
                let documents = self.partial_owners.entry(owner.parent.clone()).or_default();
                if !documents.contains(&document) {
                    documents.push(document);
                }
            }
        }
    }

    fn count_skipped(&mut self, table: &str, count: usize) {
        self.report.skipped.total += count;
        *self.report.skipped.by_table.entry(table.to_owned()).or_default() += count;
    }

    fn sample_skipped(&mut self, table: &str, id: u64, reason: &str) {
        if self.report.skipped.samples.len() < SAMPLE_LIMIT {
            self.report.skipped.samples.push(SkippedRow {
                table: table.to_owned(),
                id,
                reason: format!("Skipped {} #{id}: {reason}.", self.graph.label(table)),
            });
        }
    }

    fn is_inserted(&self, table: &str, id: u64) -> bool {
        self.inserted.get(table).is_some_and(|ids| ids.contains(&id))
    }

    /// Takes away again what came back of a document that lost a part, with everything that hangs
    /// off it. Only rows that this restore itself inserted are ever deleted.
    async fn undo_partial_documents(&mut self) -> laravel::Result<()> {
        let mut seeds = Ids::new();
        for (table, ids) in &self.partial_owners {
            let restored: Vec<u64> = ids.iter().copied().filter(|id| self.is_inserted(table, *id)).collect();
            if !restored.is_empty() {
                seeds.insert(table.clone(), restored);
            }
        }
        if seeds.is_empty() {
            return Ok(());
        }

        let doomed = purge_planner::closure(self.graph, self.tenant_id, &seeds).await?;
        for (table, ids) in &doomed {
            if ids.iter().any(|id| !self.is_inserted(table, *id)) {
                return Err(aborted(format!(
                    "A partly restored {} is linked to data that is not part of this restore, so it cannot be undone \
                     safely. Nothing was restored.",
                    self.graph.label(table)
                )));
            }
        }

        for table in self.graph.deletion_order() {
            for chunk in doomed.get(table).map_or(&[][..], Vec::as_slice).chunks(CHUNK) {
                self.graph
                    .owned_by(table, self.tenant_id)?
                    .filter(col(format!("{table}.id")).is_in(chunk))
                    .delete()
                    .await?;
                for ids in [&mut self.inserted, &mut self.known] {
                    if let Some(ids) = ids.get_mut(table) {
                        ids.retain(|id| !chunk.contains(id));
                    }
                }
                *self.report.restored.entry(table.to_owned()).or_default() -= chunk.len();
                self.report.total_restored -= chunk.len();
                self.count_skipped(table, chunk.len());
            }
        }
        for (table, ids) in &seeds {
            for id in ids {
                self.sample_skipped(
                    table,
                    *id,
                    "part of it could not be restored, so the whole record was left out",
                );
            }
        }
        self.report.restored.retain(|_, count| *count > 0);

        Ok(())
    }

    /// Which of these rows exist, without an id that another row has taken.
    async fn existing(&mut self, table: &str, ids: &[u64]) -> laravel::Result<HashSet<u64>> {
        let known = self.known.entry(table.to_owned()).or_default();
        let ids: HashSet<u64> = ids.iter().copied().collect();
        let (mut found, need): (HashSet<u64>, Vec<u64>) = {
            let (found, need): (Vec<u64>, Vec<u64>) = ids.into_iter().partition(|id| known.contains(id));
            (found.into_iter().collect(), need)
        };
        for chunk in need.chunks(1000) {
            let present: Vec<u64> = shared::table(table).filter(col("id").is_in(chunk)).pluck("id").await?;
            for id in present {
                if self.taken.get(table).is_some_and(|taken| taken.contains(&id)) {
                    continue;
                }
                found.insert(id);
                known.insert(id);
            }
        }

        Ok(found)
    }

    async fn apply_deferred(&mut self) -> laravel::Result<()> {
        for link in std::mem::take(&mut self.deferred) {
            if self.existing(&link.parent, &[link.value]).await?.is_empty() {
                continue;
            }
            shared::table(&link.table)
                .filter(col("id").eq(link.id))
                .update(Values::new().set(&link.column, link.value))
                .await?;
        }

        Ok(())
    }

    /// Gives rows that the purge only unlinked their links back, where the row and its parent are
    /// still there and nobody has set the link since.
    async fn relink(&mut self, record: &Value) -> laravel::Result<()> {
        let (Some(table), Some(column), Some(rows)) = (
            record["table"].as_str(),
            record["column"].as_str(),
            record["rows"].as_object(),
        ) else {
            return Err(aborted("The backup file is corrupted and cannot be restored."));
        };
        let is_loose = record["loose"] == true;
        let graph = self.graph;
        let key = graph.foreign_keys(table).iter().find(|key| key.column == column);
        let parent = key.filter(|_| !is_loose).map(|key| key.parent.as_str());

        let ids = rows
            .keys()
            .map(|id| Ok(id.parse()?))
            .collect::<laravel::Result<Vec<u64>>>()?;
        for chunk in ids.chunks(CHUNK) {
            let id = format!("{table}.id");
            let live: Vec<u64> = graph
                .owned_by(table, self.tenant_id)?
                .filter(col(id.clone()).is_in(chunk))
                .filter(col(format!("{table}.{column}")).is_null())
                .pluck(id.as_str())
                .await?;
            let mut by_value: Vec<(&Value, Vec<u64>)> = Vec::new();
            for id in live {
                let value = &rows[&id.to_string()];
                match by_value.iter_mut().find(|(known, _)| *known == value) {
                    Some((_, ids)) => ids.push(id),
                    None => by_value.push((value, vec![id])),
                }
            }

            let present = match parent {
                Some(parent) => {
                    let values: Vec<u64> = by_value.iter().filter_map(|(value, _)| value.as_u64()).collect();
                    Some(self.existing(parent, &values).await?)
                }
                None => None,
            };
            for (value, ids) in by_value {
                let is_gone = present
                    .as_ref()
                    .is_some_and(|present| value.as_u64().is_none_or(|value| !present.contains(&value)));
                if is_gone {
                    continue;
                }
                let restored = shared::table(table)
                    .filter(col("id").is_in(&ids))
                    .update(Values::new().set(column, purge_graph::bound(value)))
                    .await?;
                if !is_loose || !column.ends_with("_type") {
                    self.report.relinked += restored;
                }
            }
        }

        Ok(())
    }
}

/// In a savepoint of its own, so that a row that doesn't fit takes nothing else with it.
async fn insert_rows(table: &str, rows: &[JsonRow]) -> laravel::Result<()> {
    let rows: Vec<Values> = rows.iter().map(purge_graph::values).collect();

    shared::transaction(async |_| shared::table(table).insert(rows).await.map(|_| ())).await
}

fn id(row: &JsonRow) -> laravel::Result<u64> {
    row.get("id")
        .and_then(Value::as_u64)
        .ok_or_else(|| aborted("The backup file is corrupted and cannot be restored."))
}

/// `(string) $value`, or `None` for null.
fn text(value: &Value) -> Option<String> {
    match value {
        Value::Null => None,
        Value::String(text) => Some(text.clone()),
        value => Some(value.to_string()),
    }
}
