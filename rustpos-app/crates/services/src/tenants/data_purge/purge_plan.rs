//! `App\Services\Tenancy\DataPurge\PurgePlan`: which rows a selection deletes, which ones it unlinks, and what to warn about.
//! Nothing has changed when there is one.

use std::collections::BTreeMap;

use serde_json::{Map, Value, json};

use super::purge_catalog::Selection;
use super::purge_config::Category;
use super::purge_graph::PurgeGraph;
use super::tenant_state_reconciler::StockTargets;

/// The ids of each table, ascending.
pub type Ids = BTreeMap<String, Vec<u64>>;

#[derive(Clone, Debug)]
pub struct PurgePlan {
    pub tenant_id: u64,
    pub selections: Vec<Selection>,
    pub categories: Vec<PlannedCategory>,
    /// The rows to delete.
    pub ids: Ids,
    /// How many of a table's rows a category selected directly.
    pub seeded: BTreeMap<String, usize>,
    /// Why a table's other rows go too.
    pub reasons: BTreeMap<String, Vec<Reason>>,
    /// The rows that stay, but lose a link.
    pub nullify: Vec<Unlinked>,
    pub warnings: Vec<String>,
    pub zero_stock: Option<ZeroStock>,
    /// The same for the same rows, so that a purge deletes only what its preview showed.
    pub fingerprint: String,
}

#[derive(Clone, Debug)]
pub struct PlannedCategory {
    pub category: &'static Category,
    /// How many rows of each root it selects.
    pub roots: Vec<(&'static str, usize)>,
    pub total: usize,
}

#[derive(Clone, Debug)]
pub struct Reason {
    pub kind: ReasonKind,
    /// The table whose rows pulled them in.
    pub table: String,
    pub count: usize,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ReasonKind {
    /// They hang off a deleted row.
    Cascade,
    /// They are the document that a deleted row is a part of.
    Owner,
}

impl ReasonKind {
    pub const fn name(self) -> &'static str {
        match self {
            Self::Cascade => "cascade",
            Self::Owner => "owner",
        }
    }
}

#[derive(Clone, Debug)]
pub struct Unlinked {
    pub table: String,
    pub column: String,
    /// Each row's id, and the id that it points at.
    pub rows: Vec<(u64, u64)>,
}

/// Stock on hand to set to zero.
#[derive(Clone, Debug)]
pub struct ZeroStock {
    /// `None` is every branch.
    pub branches: Option<Vec<u64>>,
    pub rows: usize,
    pub targets: StockTargets,
}

impl PurgePlan {
    pub fn total_rows(&self) -> usize {
        self.ids.values().map(Vec::len).sum()
    }

    pub fn is_empty(&self) -> bool {
        self.total_rows() == 0 && self.zero_stock.is_none()
    }

    /// The ids to delete from one table.
    pub fn of(&self, table: &str) -> &[u64] {
        self.ids.get(table).map_or(&[], Vec::as_slice)
    }

    /// What an operator reads, which the history row keeps too.
    ///
    /// `tables` lists every table that loses rows. `also_deleted` is the part that nobody selected
    /// directly.
    pub fn to_summary(&self, graph: &PurgeGraph) -> Map<String, Value> {
        let categories: Vec<_> = self
            .categories
            .iter()
            .map(|planned| {
                let roots = planned.roots.iter();
                let roots: Vec<_> = roots
                    .map(|(table, count)| json!({ "table": table, "label": graph.label(table), "count": count }))
                    .collect();

                json!({
                    "key": planned.category.key,
                    "label": planned.category.label,
                    "module": planned.category.module,
                    "master": planned.category.master,
                    "count": planned.total,
                    "roots": roots,
                })
            })
            .collect();

        let selected = |table: &str| self.seeded.get(table).copied().unwrap_or(0);
        let also_deleted: Vec<_> = self
            .ids
            .iter()
            .filter(|(table, ids)| ids.len() > selected(table))
            .map(|(table, ids)| {
                let because = self.reasons.get(table).into_iter().flatten();
                let because: Vec<_> = because
                    .map(|reason| {
                        json!({
                            "kind": reason.kind.name(),
                            "table": reason.table,
                            "count": reason.count,
                            "label": graph.label(&reason.table),
                        })
                    })
                    .collect();

                json!({
                    "table": table,
                    "label": graph.label(table),
                    "count": ids.len() - selected(table),
                    "because": because,
                })
            })
            .collect();

        let unlinked: Vec<_> = self
            .nullify
            .iter()
            .map(|entry| {
                json!({
                    "table": entry.table,
                    "label": graph.label(&entry.table),
                    "column": entry.column,
                    "count": entry.rows.len(),
                })
            })
            .collect();

        let mut tables: Vec<_> = self
            .ids
            .iter()
            .map(|(table, ids)| (graph.label(table), table, ids.len()))
            .collect();
        tables.sort_by(|a, b| a.0.cmp(&b.0));
        let tables: Vec<_> = tables
            .into_iter()
            .map(|(label, table, count)| {
                json!({ "table": table, "label": label, "count": count, "selected": selected(table) })
            })
            .collect();

        let zero_stock = self
            .zero_stock
            .as_ref()
            .map(|stock| json!({ "branches": stock.branches, "rows": stock.rows }));

        let mut summary = Map::new();
        summary.insert("total_rows".into(), self.total_rows().into());
        summary.insert("categories".into(), categories.into());
        summary.insert("also_deleted".into(), also_deleted.into());
        summary.insert("unlinked".into(), unlinked.into());
        summary.insert("warnings".into(), json!(self.warnings));
        summary.insert("zero_stock".into(), json!(zero_stock));
        summary.insert("tables".into(), tables.into());
        summary.insert("fingerprint".into(), json!(self.fingerprint));

        summary
    }
}
