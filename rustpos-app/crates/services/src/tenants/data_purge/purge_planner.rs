//! `App\Services\Tenancy\DataPurge\PurgePlanner`: works out, without changing anything, exactly which rows a selection deletes.
//!
//! It starts from the rows that the operator picked and follows the foreign keys until nothing new
//! turns up: what hangs off a row comes along, and so does the whole document that a row is a part
//! of. Every row must belong to the tenant. One that doesn't stops the plan.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::db::{self, Builder, col};
use laravel::time::civil::Date;

use super::purge_catalog::{self, FilterValue, Selection};
use super::purge_config::{self, Category, Columns, DETACHED_WARNINGS, DetachedWarning, FilterKind};
use super::purge_graph::{Policy, PurgeGraph};
use super::purge_plan::{Ids, PlannedCategory, PurgePlan, Reason, ReasonKind, Unlinked, ZeroStock};
use super::{aborted, tenant_state_reconciler, tenant_statuses};
use crate::models::lookups::Status;
use crate::models::sales::QueuedSale;
use crate::support::{digest, exceptions, php, shared};

const CHUNK: usize = 1000;

/// `selections` come from [`purge_catalog::normalize`].
pub async fn plan(graph: &PurgeGraph, tenant_id: u64, selections: &[Selection]) -> laravel::Result<PurgePlan> {
    let violations = graph.violations();
    if !violations.is_empty() {
        return Err(aborted(format!(
            "The purge engine refuses to run: these foreign keys would change tables it must not touch — {}.",
            violations.join(", ")
        )));
    }

    let mut found = Found::new(graph, tenant_id);
    let mut categories = Vec::with_capacity(selections.len());
    let mut zeroed: Option<Option<Vec<u64>>> = None;
    for selection in selections {
        let category = purge_config::category(&selection.key)
            .ok_or_else(|| exceptions::logic(format!("Unknown purge category \"{}\".", selection.key)))?;
        let mut roots = Vec::with_capacity(category.roots.len());
        for table in category.roots {
            found.assert_scope(table)?;
            let ids: Vec<u64> = match seed_query(category, table, selection, tenant_id)? {
                Some(query) => query.order_by("id").pluck("id").await?,
                None => Vec::new(),
            };
            roots.push((*table, ids.len()));
            found.seed(table, &ids);
        }
        categories.push(PlannedCategory {
            category,
            total: roots.iter().map(|(_, count)| count).sum(),
            roots,
        });
        if category.zeroes_stock {
            zeroed = Some(selection.branches().map(<[u64]>::to_vec));
        }
    }

    found.close().await?;
    let ids = found.sorted();
    assert_no_open_shifts(tenant_id, &ids).await?;
    let nullify = found.nullifications().await?;

    let mut zero_stock = None;
    if let Some(branches) = zeroed {
        let targets = tenant_state_reconciler::zero_stock_targets(tenant_id, branches.as_deref(), &ids).await?;
        let rows = targets.stock_batches.len() + targets.branch_stock.len();
        for planned in categories.iter_mut().filter(|planned| planned.category.zeroes_stock) {
            planned.total = rows;
        }
        if rows > 0 {
            zero_stock = Some(ZeroStock {
                branches,
                rows,
                targets,
            });
        }
    }

    Ok(PurgePlan {
        tenant_id,
        selections: selections.to_vec(),
        categories,
        warnings: found.warnings(&ids).await?,
        fingerprint: fingerprint(&ids, &nullify, zero_stock.as_ref()),
        seeded: found.seeded,
        reasons: found.reasons,
        ids,
        nullify,
        zero_stock,
    })
}

/// Everything that a purge of these rows would delete, the rows themselves too. The restore undoes
/// a document with it that came back only in part.
pub async fn closure(graph: &PurgeGraph, tenant_id: u64, seeds: &Ids) -> laravel::Result<Ids> {
    let violations = graph.violations();
    if !violations.is_empty() {
        return Err(aborted(format!(
            "The purge engine refuses to run: {}.",
            violations.join(", ")
        )));
    }

    let mut found = Found::new(graph, tenant_id);
    for (table, ids) in seeds {
        found.assert_scope(table)?;
        found.seed(table, ids);
    }
    found.close().await?;

    Ok(found.sorted())
}

/// The rows that a category selects directly. `None` when a filter that is set doesn't apply to
/// this table, which then loses only what belongs to other rows.
fn seed_query(
    category: &Category,
    table: &str,
    selection: &Selection,
    tenant_id: u64,
) -> laravel::Result<Option<Builder>> {
    let mut query = purge_catalog::seeds(category, table, tenant_id);
    for filter in category.filters {
        let Some(value) = selection.filters.get(filter.key) else {
            continue;
        };
        let columns = match &filter.columns {
            Columns::Same(column) => std::slice::from_ref(column),
            Columns::PerTable(tables) => tables
                .iter()
                .find(|(name, _)| *name == table)
                .map(|(_, columns)| *columns)
                .ok_or_else(|| {
                    exceptions::logic(format!(
                        "Filter \"{}\" of a purge category has no column for {table}.",
                        filter.key
                    ))
                })?,
        };
        let Some(first) = columns.first() else {
            return Ok(None);
        };

        query = match (filter.kind, value) {
            (FilterKind::Branch | FilterKind::Status(_), FilterValue::Ids(ids)) => {
                query.filter(db::any(columns.iter().map(|column| col(*column).is_in(ids))))
            }
            (FilterKind::Date, FilterValue::Dates { from, to }) => {
                if let Some(from) = from {
                    query = query.filter(col(*first).date().ge(from.parse::<Date>()?));
                }
                if let Some(to) = to {
                    query = query.filter(col(*first).date().le(to.parse::<Date>()?));
                }
                query
            }
            // The selection didn't come from `normalize`. Without its filter it would delete more.
            _ => {
                return Err(exceptions::logic(format!(
                    "Filter \"{}\" has a value of another kind.",
                    filter.key
                )));
            }
        };
    }

    Ok(Some(query))
}

/// The rows found so far, table by table.
struct Found<'a> {
    graph: &'a PurgeGraph,
    tenant_id: u64,
    ids: HashMap<String, Rows>,
    /// The rows whose own links haven't been followed yet, in the order that the tables turned up.
    pending: Vec<(String, Vec<u64>)>,
    seeded: BTreeMap<String, usize>,
    reasons: BTreeMap<String, Vec<Reason>>,
}

/// The ids of one table, in the order that they were found.
#[derive(Default)]
struct Rows {
    order: Vec<u64>,
    known: HashSet<u64>,
}

impl<'a> Found<'a> {
    fn new(graph: &'a PurgeGraph, tenant_id: u64) -> Self {
        Self {
            graph,
            tenant_id,
            ids: HashMap::new(),
            pending: Vec::new(),
            seeded: BTreeMap::new(),
            reasons: BTreeMap::new(),
        }
    }

    fn contains(&self, table: &str, id: u64) -> bool {
        self.ids.get(table).is_some_and(|rows| rows.known.contains(&id))
    }

    /// The ones that weren't known yet.
    fn unknown(&self, table: &str, ids: &[u64]) -> Vec<u64> {
        let mut seen = HashSet::new();

        ids.iter()
            .copied()
            .filter(|id| !self.contains(table, *id) && seen.insert(*id))
            .collect()
    }

    fn add(&mut self, table: &str, new: &[u64]) {
        let rows = self.ids.entry(table.to_owned()).or_default();
        rows.order.extend(new);
        rows.known.extend(new);
        match self.pending.iter_mut().find(|(name, _)| name == table) {
            Some((_, ids)) => ids.extend(new),
            None => self.pending.push((table.to_owned(), new.to_vec())),
        }
    }

    fn seed(&mut self, table: &str, ids: &[u64]) {
        let new = self.unknown(table, ids);
        if !new.is_empty() {
            self.add(table, &new);
            *self.seeded.entry(table.to_owned()).or_default() += new.len();
        }
    }

    /// Follows the links until there is nothing new.
    async fn close(&mut self) -> laravel::Result<()> {
        let graph = self.graph;
        while !self.pending.is_empty() {
            let (table, batch) = self.pending.remove(0);
            for chunk in batch.chunks(CHUNK) {
                for edge in graph.children_of(&table).filter(|edge| edge.policy == Policy::Cascade) {
                    let ids = shared::table(&edge.child)
                        .filter(col(edge.column.clone()).is_in(chunk))
                        .pluck("id")
                        .await?;
                    self.claim(&edge.child, ids, ReasonKind::Cascade, &table).await?;
                }
                for link in graph.loose_links_to(&table) {
                    let ids = shared::table(link.child)
                        .filter(col(link.type_column).eq(link.type_value))
                        .filter(col(link.id_column).is_in(chunk))
                        .pluck("id")
                        .await?;
                    self.claim(link.child, ids, ReasonKind::Cascade, &table).await?;
                }
                for owner in graph.owners_of(&table) {
                    let ids = shared::table(&table)
                        .filter(col("id").is_in(chunk))
                        .filter(col(owner.column.clone()).is_not_null())
                        .distinct()
                        .pluck(owner.column.as_str())
                        .await?;
                    self.claim(&owner.parent, ids, ReasonKind::Owner, &table).await?;
                }
            }
        }

        Ok(())
    }

    async fn claim(&mut self, table: &str, ids: Vec<u64>, kind: ReasonKind, from: &str) -> laravel::Result<()> {
        if ids.is_empty() {
            return Ok(());
        }
        self.assert_scope(table)?;
        let new = self.unknown(table, &ids);
        if new.is_empty() {
            return Ok(());
        }
        self.assert_own_rows(table, &new).await?;
        self.add(table, &new);

        let reasons = self.reasons.entry(table.to_owned()).or_default();
        match reasons
            .iter_mut()
            .find(|reason| reason.kind == kind && reason.table == from)
        {
            Some(reason) => reason.count += new.len(),
            None => reasons.push(Reason {
                kind,
                table: from.to_owned(),
                count: new.len(),
            }),
        }

        Ok(())
    }

    /// The rows that stay, but point at one that goes.
    async fn nullifications(&self) -> laravel::Result<Vec<Unlinked>> {
        let mut entries = Vec::new();
        for edge in self.graph.edges().iter().filter(|edge| edge.policy == Policy::Nullify) {
            let Some(parents) = self.ids.get(&edge.parent) else {
                continue;
            };
            let mut rows = Vec::new();
            for chunk in parents.order.chunks(CHUNK) {
                let linked: Vec<(u64, u64)> = shared::table(&edge.child)
                    .filter(col(edge.column.clone()).is_in(chunk))
                    .select(["id", edge.column.as_str()])
                    .get()
                    .await?;
                let kept: Vec<_> = linked
                    .into_iter()
                    .filter(|(id, _)| !self.contains(&edge.child, *id))
                    .collect();
                let ids: Vec<u64> = kept.iter().map(|(id, _)| *id).collect();
                self.assert_own_rows(&edge.child, &ids).await?;
                rows.extend(kept);
            }
            if !rows.is_empty() {
                entries.push(Unlinked {
                    table: edge.child.clone(),
                    column: edge.column.clone(),
                    rows,
                });
            }
        }

        Ok(entries)
    }

    fn sorted(&self) -> Ids {
        self.ids
            .iter()
            .map(|(table, rows)| {
                let mut ids = rows.order.clone();
                ids.sort_unstable();

                (table.clone(), ids)
            })
            .collect()
    }

    fn assert_scope(&self, table: &str) -> laravel::Result<()> {
        if self.graph.is_scope(table) {
            return Ok(());
        }

        Err(aborted(format!(
            "\"{}\" is protected data and can never be purged, but this selection would reach it. Nothing was changed.",
            self.graph.label(table)
        )))
    }

    async fn assert_own_rows(&self, table: &str, ids: &[u64]) -> laravel::Result<()> {
        for chunk in ids.chunks(CHUNK) {
            let foreign = self.graph.foreign_count(table, chunk, self.tenant_id).await?;
            if foreign > 0 {
                return Err(aborted(format!(
                    "{foreign} \"{}\" row(s) linked to this tenant's data belong to another tenant (or to no \
                     tenant). The purge was refused so that no other tenant is affected. Nothing was changed.",
                    self.graph.label(table)
                )));
            }
        }

        Ok(())
    }

    async fn warnings(&self, ids: &Ids) -> laravel::Result<Vec<String>> {
        let mut warnings = Vec::new();
        for rule in DETACHED_WARNINGS {
            warnings.extend(self.detached(rule, ids).await?);
        }

        let waiting = count_in(of(ids, "queued_sales"), |chunk| {
            shared::table("queued_sales")
                .filter(col("id").is_in(chunk))
                .filter(col("status").is_in([QueuedSale::RECEIVED, QueuedSale::PROCESSING, QueuedSale::NEEDS_REVIEW]))
        });
        let waiting = waiting.await?;
        if waiting > 0 {
            warnings.push(format!(
                "{waiting} till sale(s) still waiting to be synced or reviewed will be deleted — they will never \
                 become invoices."
            ));
        }

        let shifts = open_shifts(self.tenant_id, of(ids, "pos_sessions"), false).await?;
        if shifts > 0 {
            warnings.push(format!(
                "{shifts} till shift(s) left open on an inactive or deleted branch will be deleted."
            ));
        }

        let open = [
            Status::SO_DRAFT,
            Status::SO_CONFIRMED,
            Status::SO_IN_PROGRESS,
            Status::SO_READY,
        ];
        let open = tenant_statuses::ids(self.tenant_id, Status::CTX_SALES_ORDER, &open).await?;
        let orders = count_in(of(ids, "sales_orders"), |chunk| {
            shared::table("sales_orders")
                .filter(col("id").is_in(chunk))
                .filter(col("status_id").is_in(&open))
        });
        let orders = orders.await?;
        if orders > 0 {
            warnings.push(format!("{orders} sales order(s) that are still open will be deleted."));
        }

        Ok(warnings)
    }

    async fn detached(&self, rule: &DetachedWarning, ids: &Ids) -> laravel::Result<Option<String>> {
        let mut kept = HashSet::new();
        let mut rows = 0;
        for chunk in of(ids, rule.table).chunks(CHUNK) {
            let parents: Vec<u64> = shared::table(rule.table)
                .filter(col("id").is_in(chunk))
                .filter(col(rule.column).is_not_null())
                .pluck(rule.column)
                .await?;
            for parent in parents
                .into_iter()
                .filter(|parent| !self.contains(rule.parent, *parent))
            {
                kept.insert(parent);
                rows += 1;
            }
        }
        if rows == 0 {
            return Ok(None);
        }

        Ok(Some(
            rule.message
                .replace(":rows", &php::number_format(f64::from(rows), 0))
                .replace(":parents", &php::number_format(kept.len() as f64, 0)),
        ))
    }
}

fn of<'a>(ids: &'a Ids, table: &str) -> &'a [u64] {
    ids.get(table).map_or(&[], Vec::as_slice)
}

async fn count_in(ids: &[u64], query: impl Fn(&[u64]) -> Builder) -> laravel::Result<u64> {
    let mut count = 0;
    for chunk in ids.chunks(CHUNK) {
        count += query(chunk).count().await?;
    }

    Ok(count)
}

/// A shift must never go from under a cashier. One that was left open on an inactive or deleted
/// branch can't be closed from the till any more, so that is only a warning.
async fn assert_no_open_shifts(tenant_id: u64, ids: &Ids) -> laravel::Result<()> {
    match open_shifts(tenant_id, of(ids, "pos_sessions"), true).await? {
        0 => Ok(()),
        1 => Err(aborted(
            "There is 1 open till shift in this selection — close it before deleting till shifts. Nothing was \
             changed.",
        )),
        open => Err(aborted(format!(
            "There are {open} open till shifts in this selection — close them before deleting till shifts. Nothing \
             was changed."
        ))),
    }
}

/// The open ones of these shifts, either on the branches that are in use or on the others.
async fn open_shifts(tenant_id: u64, ids: &[u64], on_live_branches: bool) -> laravel::Result<u64> {
    if ids.is_empty() {
        return Ok(0);
    }
    let Some(open) = tenant_statuses::id(tenant_id, Status::CTX_POS_SESSION, Status::SESSION_OPEN).await? else {
        return Ok(0);
    };
    let live = col("warehouses.is_active").eq(true) & col("warehouses.deleted_at").is_null();
    let branch = if on_live_branches { live } else { !live };

    count_in(ids, |chunk| {
        shared::table("pos_sessions")
            .left_join("warehouses", col("warehouses.id").eq(col("pos_sessions.branch_id")))
            .filter(col("pos_sessions.id").is_in(chunk))
            .filter(col("pos_sessions.status_id").eq(open))
            .filter(branch.clone())
    })
    .await
}

fn fingerprint(ids: &Ids, nullify: &[Unlinked], zero_stock: Option<&ZeroStock>) -> String {
    let list = |ids: &mut dyn Iterator<Item = u64>| ids.map(|id| id.to_string()).collect::<Vec<_>>().join(",");

    let mut text = String::new();
    for (table, ids) in ids {
        text += &format!("{table}:{};", list(&mut ids.iter().copied()));
    }
    for entry in nullify {
        let rows = list(&mut entry.rows.iter().map(|(id, _)| *id));
        text += &format!("n:{}.{}:{rows};", entry.table, entry.column);
    }
    if let Some(stock) = zero_stock {
        for (table, ids) in stock.targets.tables() {
            text += &format!("z:{table}:{};", list(&mut ids.iter().copied()));
        }
    }

    digest::sha256(&text)
}
