//! `App\Services\Tenancy\DataPurge\PurgeCatalog`: what an operator can pick, and the check of what they picked.
//!
//! Also ports `App\Services\Tenancy\DataPurge\PurgeSeedScopes`.

use std::collections::{BTreeMap, HashSet};

use laravel::db::{Builder, col};
use laravel::time::civil::Date;
use serde::{Deserialize, Deserializer, Serialize};
use serde_json::Value;

use super::purge_config::{self, CATEGORIES, Category, Filter, FilterKind, MODULES};
use super::purge_graph::PurgeGraph;
use super::tenant_state_reconciler;
use super::tenant_statuses::{self, Choice};
use crate::support::{exceptions, php, shared};

/// One category that the operator picked, with the filters that they set.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Selection {
    pub key: String,
    #[serde(deserialize_with = "filters")]
    pub filters: BTreeMap<String, FilterValue>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(untagged)]
pub enum FilterValue {
    /// Branches, or statuses.
    Ids(Vec<u64>),
    /// Dates such as `2026-01-31`, both included.
    Dates { from: Option<String>, to: Option<String> },
}

impl Selection {
    /// The branches that the selection is limited to.
    pub fn branches(&self) -> Option<&[u64]> {
        match self.filters.get("branch") {
            Some(FilterValue::Ids(ids)) => Some(ids),
            _ => None,
        }
    }
}

/// PHP writes a selection without filters as `[]`.
fn filters<'de, D: Deserializer<'de>>(deserializer: D) -> Result<BTreeMap<String, FilterValue>, D::Error> {
    let value = Value::deserialize(deserializer)?;
    if value.as_array().is_some_and(Vec::is_empty) {
        return Ok(BTreeMap::new());
    }

    serde_json::from_value(value).map_err(serde::de::Error::custom)
}

#[derive(Clone, Debug, Serialize)]
pub struct ModuleInfo {
    pub key: &'static str,
    pub label: &'static str,
    pub categories: Vec<CategoryInfo>,
}

#[derive(Clone, Debug, Serialize)]
pub struct CategoryInfo {
    pub key: &'static str,
    pub label: &'static str,
    pub description: &'static str,
    pub master: bool,
    pub quick_select: bool,
    pub count: u64,
    pub roots: Vec<RootInfo>,
    pub filters: Vec<FilterInfo>,
}

#[derive(Clone, Debug, Serialize)]
pub struct RootInfo {
    pub table: &'static str,
    pub label: String,
    pub count: u64,
}

#[derive(Clone, Debug, Serialize)]
pub struct FilterInfo {
    pub key: &'static str,
    pub label: &'static str,
    /// `date`, `branch` or `status`.
    pub r#type: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub options: Option<Vec<Choice>>,
}

/// The modules with their categories, how many rows each holds now, and what its filters offer.
pub async fn describe(tenant_id: u64) -> laravel::Result<Vec<ModuleInfo>> {
    let graph = PurgeGraph::load().await?;
    let branches = branch_options(tenant_id).await?;
    let mut modules = Vec::with_capacity(MODULES.len());
    for (module, label) in MODULES {
        let mut categories = Vec::new();
        for category in CATEGORIES.iter().filter(|category| category.module == *module) {
            categories.push(describe_category(&graph, category, tenant_id, &branches).await?);
        }
        modules.push(ModuleInfo {
            key: module,
            label,
            categories,
        });
    }

    Ok(modules)
}

async fn describe_category(
    graph: &PurgeGraph,
    category: &'static Category,
    tenant_id: u64,
    branches: &[Choice],
) -> laravel::Result<CategoryInfo> {
    let mut roots = Vec::with_capacity(category.roots.len());
    for table in category.roots {
        roots.push(RootInfo {
            table,
            label: graph.label(table),
            count: seeds(category, table, tenant_id).count().await?,
        });
    }
    let count = if category.zeroes_stock {
        tenant_state_reconciler::stock_on_hand_count(tenant_id).await?
    } else {
        roots.iter().map(|root| root.count).sum()
    };

    let mut filters = Vec::with_capacity(category.filters.len());
    for filter in category.filters {
        let (kind, options) = match filter.kind {
            FilterKind::Date => ("date", None),
            FilterKind::Branch => ("branch", Some(branches.to_vec())),
            FilterKind::Status(context) => ("status", Some(tenant_statuses::options(tenant_id, context).await?)),
        };
        filters.push(FilterInfo {
            key: filter.key,
            label: filter.label,
            r#type: kind,
            options,
        });
    }

    Ok(CategoryInfo {
        key: category.key,
        label: category.label,
        description: category.description,
        master: category.master,
        quick_select: category.quick_select,
        count,
        roots,
        filters,
    })
}

/// The tenant's rows of one root that the category may select: `PurgeSeedScopes`.
pub(super) fn seeds(category: &Category, table: &str, tenant_id: u64) -> Builder {
    let query = shared::table(table).filter(col("tenant_id").eq(tenant_id));
    if !category.keeps_system_categories {
        return query;
    }
    let system = shared::table("main_categories")
        .select(["id"])
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("is_system").eq(true));

    match table {
        "main_categories" => query.filter(col("is_system").eq(false)),
        "sub_categories" => query.filter(col("main_category_id").is_not_in(system)),
        "products" => query.filter(col("main_category_id").is_null() | col("main_category_id").is_not_in(system)),
        _ => query,
    }
}

/// Every branch, the inactive and deleted ones too: their data is still there.
async fn branch_options(tenant_id: u64) -> laravel::Result<Vec<Choice>> {
    let rows: Vec<(u64, String, bool, bool)> = shared::table("warehouses")
        .filter(col("tenant_id").eq(tenant_id))
        .order_by("name")
        .select((
            "id",
            "name",
            "is_active",
            laravel::db::raw!("CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END"),
        ))
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(id, name, is_active, is_deleted)| {
            let suffix = match (is_deleted, is_active) {
                (true, _) => " (deleted)",
                (false, false) => " (inactive)",
                (false, true) => "",
            };

            Choice {
                id,
                name: name + suffix,
            }
        })
        .collect())
}

/// Checks what the page sent, and puts it into one fixed form, so that the same choice always
/// gives the same selections: sorted, and without empty filters.
pub async fn normalize(input: &Value, tenant_id: u64) -> laravel::Result<Vec<Selection>> {
    let items = entries(input);
    if items.is_empty() {
        return Err(exceptions::invalid("selections", "Select at least one data category."));
    }

    let mut seen = HashSet::new();
    let mut selections = Vec::with_capacity(items.len());
    for (index, item) in items {
        let category = item["key"].as_str().and_then(purge_config::offered);
        let Some(category) = category else {
            return Err(exceptions::invalid(
                format!("selections.{index}.key"),
                "Unknown data category.",
            ));
        };
        if !seen.insert(category.key) {
            return Err(exceptions::invalid(
                format!("selections.{index}.key"),
                format!("\"{}\" is selected twice.", category.label),
            ));
        }

        let mut filters = BTreeMap::new();
        for (key, value) in entries(&item["filters"]) {
            let Some(filter) = category.filters.iter().find(|filter| filter.key == key) else {
                return Err(exceptions::invalid(
                    format!("selections.{index}.filters"),
                    format!("\"{key}\" is not a filter of \"{}\".", category.label),
                ));
            };
            let path = format!("selections.{index}.filters.{key}");
            if let Some(value) = normalize_filter(filter, value, tenant_id, &path).await? {
                filters.insert(key, value);
            }
        }
        selections.push(Selection {
            key: category.key.to_owned(),
            filters,
        });
    }
    selections.sort_by(|a, b| a.key.cmp(&b.key));

    Ok(selections)
}

/// A PHP array's keys and values. Anything else has none.
fn entries(value: &Value) -> Vec<(String, &Value)> {
    match value {
        Value::Array(items) => items
            .iter()
            .enumerate()
            .map(|(index, item)| (index.to_string(), item))
            .collect(),
        Value::Object(map) => map.iter().map(|(key, item)| (key.clone(), item)).collect(),
        _ => Vec::new(),
    }
}

/// `None` when the filter doesn't limit anything.
async fn normalize_filter(
    filter: &Filter,
    value: &Value,
    tenant_id: u64,
    path: &str,
) -> laravel::Result<Option<FilterValue>> {
    if !(value.is_array() || value.is_object()) {
        return Err(exceptions::invalid(path, "Invalid filter value."));
    }

    let known = match filter.kind {
        FilterKind::Date => return dates(value, path),
        FilterKind::Branch => shared::table("warehouses").filter(col("tenant_id").eq(tenant_id)),
        FilterKind::Status(context) => tenant_statuses::of(tenant_id, context),
    };
    let mut ids: Vec<i64> = entries(value)
        .into_iter()
        .filter_map(|(_, item)| integer(item))
        .collect();
    ids.sort_unstable();
    ids.dedup();
    if ids.is_empty() {
        return Ok(None);
    }
    let found = known.filter(col("id").is_in(&ids)).count().await?;
    if found != ids.len() as u64 {
        return Err(exceptions::invalid(path, "Unknown option selected."));
    }

    // Each of them is the id of a row, so none is negative.
    Ok(Some(FilterValue::Ids(ids.into_iter().map(i64::unsigned_abs).collect())))
}

/// `is_numeric($value) ? (int) $value : null`.
fn integer(value: &Value) -> Option<i64> {
    match value {
        Value::Number(number) => number.as_i64().or_else(|| number.as_f64().map(|float| float as i64)),
        Value::String(text) if php::is_numeric(text) => Some(php::int(text)),
        _ => None,
    }
}

fn dates(value: &Value, path: &str) -> laravel::Result<Option<FilterValue>> {
    let from = date(&value["from"], path)?;
    let to = date(&value["to"], path)?;

    match (&from, &to) {
        (None, None) => Ok(None),
        (Some(first), Some(last)) if first > last => {
            Err(exceptions::invalid(path, "The \"from\" date is after the \"to\" date."))
        }
        _ => Ok(Some(FilterValue::Dates { from, to })),
    }
}

fn date(value: &Value, path: &str) -> laravel::Result<Option<String>> {
    match value {
        Value::Null => Ok(None),
        Value::String(text) if text.is_empty() => Ok(None),
        // The text must be the date's own form: `2026-1-5` isn't.
        Value::String(text) if text.parse::<Date>().is_ok_and(|date| date.to_string() == *text) => {
            Ok(Some(text.clone()))
        }
        _ => Err(exceptions::invalid(path, "Use the format YYYY-MM-DD.")),
    }
}
