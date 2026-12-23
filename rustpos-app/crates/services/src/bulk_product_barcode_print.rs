//! `App\Support\BulkProductBarcodePrint`: how many barcode labels to print for the products that a
//! list shows.

use laravel::db::{Builder, col};
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};

use crate::models::catalog::{MainCategory, Product};
use crate::product_print_label::code_of;
use crate::support::php;
use crate::tenancy::Scoped;

pub const MAX_TOTAL_LABELS: i64 = 2000;
/// Copies of one label, and labels in one print: `BarcodeLabelPrintController`'s limits.
pub const MAX_COPIES: i64 = 200;
pub const MAX_LABELS: u64 = 500;

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Plan {
    pub ids: Vec<u64>,
    /// The copies for each of `ids`.
    pub counts: Vec<i64>,
    pub products: usize,
    pub labels: i64,
    /// Why nothing can be printed.
    pub error: Option<String>,
}

/// `mode` is `one` label per product, a `fixed` number (`fixed_copies`), or one for each unit in
/// `stock`. The query has the list's filters.
pub async fn plan(filtered: Builder<Product>, mode: &str, fixed_copies: i64) -> laravel::Result<Plan> {
    if !matches!(mode, "one" | "fixed" | "stock") {
        return Ok(refuse("Choose how many labels to print."));
    }
    if mode == "fixed" && !(1..=MAX_COPIES).contains(&fixed_copies) {
        return Ok(refuse(format!(
            "Copies per product must be between 1 and {MAX_COPIES}."
        )));
    }

    let has_code = |column: &str| col(column).is_not_null() & col(column).ne("");
    let ids: Vec<u64> = filtered
        .filter(col("products.deleted_at").is_null())
        .filter(has_code("products.barcode") | has_code("products.sku"))
        .unordered()
        .limit(MAX_LABELS + 1)
        .pluck(Product::id)
        .await?;
    if ids.len() as u64 > MAX_LABELS {
        return Ok(refuse(format!(
            "More than {MAX_LABELS} products match. Narrow the filters before printing."
        )));
    }
    if ids.is_empty() {
        return Ok(refuse("No printable products match the current filters."));
    }

    let mut plan = Plan::default();
    for (id, name, barcode, sku, stock) in listed(ids).await? {
        if php::blank(Some(code_of(barcode.as_deref(), &sku))) {
            continue;
        }
        let copies = match mode {
            "one" => 1,
            "fixed" => fixed_copies,
            _ => stock.map_or(0.0, php::float).max(0.0).floor() as i64,
        };
        if copies == 0 {
            continue;
        }
        if copies > MAX_COPIES {
            return Ok(refuse(format!(
                "{name} needs {copies} labels, above the per-product limit of {MAX_COPIES}. Narrow the run or use a fixed count."
            )));
        }
        plan.ids.push(id);
        plan.counts.push(copies);
    }

    if plan.ids.is_empty() {
        return Ok(refuse(if mode == "stock" {
            "Matching products have no whole units in active stock."
        } else {
            "No printable products match the current filters."
        }));
    }
    plan.products = plan.ids.len();
    plan.labels = plan.counts.iter().sum();
    if plan.labels > MAX_TOTAL_LABELS {
        return Ok(refuse(format!(
            "This run would print {} labels, above the {MAX_TOTAL_LABELS}-label limit. Narrow the filters or lower the fixed count.",
            plan.labels
        )));
    }

    Ok(plan)
}

fn refuse(error: impl Into<String>) -> Plan {
    Plan {
        error: Some(error.into()),
        ..Plan::default()
    }
}

type Listed = (u64, String, Option<String>, String, Option<Decimal>);

/// The products by name, without those that the Products list leaves out: packaging, and with it any
/// product that has no category.
async fn listed(ids: Vec<u64>) -> laravel::Result<Vec<Listed>> {
    let mut query = Product::scoped().await?.filter(Product::id.is_in(ids));
    if let Some(packaging) = MainCategory::packaging().await? {
        query = query.filter(col("products.main_category_id").ne(packaging.id));
    }
    let query = query.order_by(Product::name).select_column(Product::id).select([
        "products.id",
        "products.name",
        "products.barcode",
        "products.sku",
    ]);

    Product::with_stock_for(query, None).await?.get::<Listed>().await
}
