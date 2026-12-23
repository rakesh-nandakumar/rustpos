//! `App\Services\DealPriceCheck`: what a deal would do to the price of each product it covers,
//! next to what the product costs. It's the list on the deal form.
//!
//! The lot has the price, and a deal applies at every branch. So a product is judged on all the
//! lots that the tills sell it from, by the worst of them: below cost on one lot is below cost.
//! The prices are the POS's: each lot of a batch-tracked product, or else the newest price against
//! the average cost of the branch's stock. A product with nothing in stock goes by the prices on
//! the product, where the cost is the supplier price before any discount.
//!
//! It's worked out in the database, since a deal can cover the whole catalogue.

use laravel::db::{self, AssertSqlSafe, Builder, Driver, FromRow, Raw, any, col};
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};

use crate::models::catalog::Product;
use crate::models::lookups::{DiscountType, Status};
use crate::product_tracking_settings;
use crate::support::deals::{DealCoverage, ids_condition};
use crate::support::shared::{self, SHARED};
use crate::support::{mixed, php};
use crate::tenancy::context;

/// The lists that [`DealPriceCheck::rows`] can show.
pub const ALL: &str = "all";
pub const BELOW_COST: &str = "below";
pub const EXEMPT: &str = "exempt";

/// Less than half a cent is rounding, not a loss.
const TOLERANCE: f64 = 0.004;

/// The prices of the products that a deal covers. `with_costs` is whether the user may see costs.
#[derive(Clone, Debug)]
pub struct DealPriceCheck {
    coverage: DealCoverage,
    exempt_ids: Vec<u64>,
    discount_type: Option<String>,
    discount_value: f64,
    with_costs: bool,
}

/// How many products the deal matches, discounts and exempts, sells below cost, and has no cost
/// for.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct PriceCounts {
    pub matched: i64,
    pub covered: i64,
    pub exempt: i64,
    pub below: i64,
    pub unknown: i64,
}

/// A product of the list. The prices are the lowest and the highest of its lots.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct PriceRow {
    pub id: u64,
    pub name: String,
    pub sku: Option<String>,
    pub barcode: Option<String>,
    pub in_stock: bool,
    pub price: Option<f64>,
    pub price_max: Option<f64>,
    pub deal_price: Option<f64>,
    pub deal_price_max: Option<f64>,
    pub cost: Option<f64>,
    /// The deal price less the cost, on the worst lot.
    pub margin: Option<f64>,
    pub is_below: bool,
    pub is_exempt: bool,
}

#[derive(FromRow)]
struct ListedRow {
    id: u64,
    name: String,
    sku: Option<String>,
    barcode: Option<String>,
    in_stock: i64,
    price: Option<Decimal>,
    price_max: Option<Decimal>,
    deal_price: Option<Decimal>,
    deal_price_max: Option<Decimal>,
    cost: Option<Decimal>,
    margin: Option<Decimal>,
    is_below: i64,
}

impl DealPriceCheck {
    pub fn new(
        coverage: DealCoverage,
        exempt_ids: Vec<u64>,
        discount_type: Option<String>,
        discount_value: f64,
        with_costs: bool,
    ) -> Self {
        Self {
            coverage,
            exempt_ids,
            discount_type,
            discount_value,
            with_costs,
        }
    }

    pub async fn counts(&self) -> laravel::Result<PriceCounts> {
        let ids: Vec<String> = self.exempt_ids.iter().map(u64::to_string).collect();
        let exempt = if ids.is_empty() {
            "1 = 0".to_owned()
        } else {
            format!("p.id IN ({})", ids.join(","))
        };
        let count = |condition: String| sql(format!("COUNT(CASE WHEN {condition} THEN 1 END)"));

        let counts: Option<(i64, i64, i64, i64)> = db::table(db::sub(self.products().await?, "p"))
            .connection(SHARED)
            .select([
                sql("COUNT(*)".to_owned()),
                count(exempt.clone()),
                count(format!("NOT ({exempt}) AND p.is_below = 1")),
                count(format!("NOT ({exempt}) AND p.price IS NOT NULL AND p.cost IS NULL")),
            ])
            .first()
            .await?;
        let (matched, exempt, below, unknown) = counts.unwrap_or_default();

        Ok(PriceCounts {
            matched,
            covered: matched - exempt,
            exempt,
            below,
            unknown: if self.with_costs { unknown } else { 0 },
        })
    }

    pub async fn rows(&self, show: &str, search: &str, page: i64, per_page: i64) -> laravel::Result<Vec<PriceRow>> {
        let per_page = per_page.max(0) as u64;
        let rows = self
            .listed(show, search)
            .await?
            .order_by("p.name")
            .order_by("p.id")
            .offset(page.saturating_sub(1).max(0) as u64 * per_page)
            .limit(per_page)
            .get::<ListedRow>()
            .await?;

        Ok(rows
            .into_iter()
            .map(|row| PriceRow {
                is_exempt: self.exempt_ids.contains(&row.id),
                id: row.id,
                name: row.name,
                sku: row.sku,
                barcode: row.barcode,
                in_stock: row.in_stock == 1,
                price: mixed::decimal(&row.price),
                price_max: mixed::decimal(&row.price_max),
                deal_price: mixed::decimal(&row.deal_price),
                deal_price_max: mixed::decimal(&row.deal_price_max),
                cost: mixed::decimal(&row.cost),
                margin: mixed::decimal(&row.margin),
                is_below: row.is_below == 1,
            })
            .collect())
    }

    pub async fn count(&self, show: &str, search: &str) -> laravel::Result<i64> {
        Ok(self.listed(show, search).await?.count().await? as i64)
    }

    pub async fn ids(&self, show: &str, search: &str) -> laravel::Result<Vec<u64>> {
        self.listed(show, search).await?.pluck("p.id").await
    }

    async fn listed(&self, show: &str, search: &str) -> laravel::Result<Builder> {
        let mut query = db::table(db::sub(self.products().await?, "p")).connection(SHARED);
        if show == EXEMPT {
            query = query.filter(ids_condition("p.id", &self.exempt_ids));
        }
        if show == BELOW_COST {
            query = query
                .filter(col("p.is_below").eq(1))
                .filter(!ids_condition("p.id", &self.exempt_ids));
        }
        let search = php::trim(search);
        if !search.is_empty() {
            let pattern = format!("%{search}%");
            query = query.filter(any(
                ["p.name", "p.sku", "p.barcode"].map(|column| col(column).like(pattern.as_str()))
            ));
        }

        Ok(query)
    }

    async fn products(&self) -> laravel::Result<Builder> {
        let price = "COALESCE(list.sale_price, products.default_selling_price)";
        let cost = if self.with_costs {
            "COALESCE(list.supplier_price, products.default_supplier_price)"
        } else {
            NO_COST
        };
        // The product's own price without stock, or else what its lots say.
        let either = |own: &str, lots: &str| {
            sql(format!(
                "CASE WHEN lots.product_id IS NULL THEN {own} ELSE lots.{lots} END AS {lots}"
            ))
        };
        let deal_price = self.deal(price);

        Ok(self
            .coverage
            .matched()
            .await?
            .filter(Product::is_active.eq(true))
            .left_join(
                db::sub(self.lots().await?, "lots"),
                col("lots.product_id").eq(col("products.id")),
            )
            .left_join(
                "product_suppliers as list",
                col("list.product_id").eq(col("products.id"))
                    & col("list.supplier_id").eq(col("products.supplier_id"))
                    & col("list.tenant_id").eq(col("products.tenant_id")),
            )
            .select_column("products.id")
            .select([
                sql("products.id".to_owned()),
                sql("products.name".to_owned()),
                sql("products.sku".to_owned()),
                sql("products.barcode".to_owned()),
                sql("CASE WHEN lots.product_id IS NULL THEN 0 ELSE 1 END AS in_stock".to_owned()),
                either(price, "price"),
                either(price, "price_max"),
                either(&deal_price, "deal_price"),
                either(&deal_price, "deal_price_max"),
                either(cost, "cost"),
                either(&format!("{deal_price} - {cost}"), "margin"),
                either(&self.below(price, cost), "is_below"),
            ]))
    }

    /// One row per product in stock, over every branch.
    async fn lots(&self) -> laravel::Result<Builder> {
        let pool = "OVER (PARTITION BY b.product_id, b.branch_id)";
        // As the workspace reads it: a mode that Master Control locks comes before the column.
        let batch_tracked = product_tracking_settings::sql_flag("owner.is_batch_tracked", "is_batch_tracked").await?;
        let batch_tracked = match shared::connection()?.driver() {
            Driver::Postgres => format!("CASE WHEN {batch_tracked} THEN 1 ELSE 0 END"),
            _ => batch_tracked,
        };
        let cost = if self.with_costs {
            format!(
                "CASE WHEN ({batch_tracked}) = 1 THEN CASE WHEN b.batch_cost >= 0 THEN b.batch_cost END \
                 WHEN SUM(CASE WHEN b.batch_cost IS NULL OR b.batch_cost < 0 THEN 1 ELSE 0 END) {pool} = 0 \
                 THEN SUM(b.available_quantity * b.batch_cost) {pool} * 1.0 / SUM(b.available_quantity) {pool} END"
            )
        } else {
            NO_COST.to_owned()
        };

        let lots = shared::table("stock_batches as b")
            .join("products as owner", col("owner.id").eq(col("b.product_id")))
            .filter(col("b.tenant_id").eq(context::current().tenant_id()))
            .filter(col("b.deleted_at").is_null())
            .filter(col("b.status_id").eq(Status::id_of(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE).await?))
            .filter(col("b.available_quantity").gt(0))
            .select([
                sql("b.product_id".to_owned()),
                sql("b.sale_price".to_owned()),
                sql(format!("{batch_tracked} AS is_batch_tracked")),
                sql(format!("{cost} AS cost")),
                sql("ROW_NUMBER() OVER (PARTITION BY b.product_id, b.branch_id ORDER BY \
                     CASE WHEN b.sale_price IS NULL THEN 1 ELSE 0 END, b.created_at DESC, b.id DESC) AS newest"
                    .to_owned()),
            ]);

        let (price, cost) = ("l.sale_price", "l.cost");
        let deal_price = self.deal(price);

        Ok(db::table(db::sub(lots, "l"))
            .connection(SHARED)
            .filter(col(price).is_not_null())
            .filter(col("l.is_batch_tracked").eq(1) | col("l.newest").eq(1))
            .group_by(["l.product_id"])
            .select([
                sql("l.product_id".to_owned()),
                sql(format!("MIN({price}) AS price")),
                sql(format!("MAX({price}) AS price_max")),
                sql(format!("MIN({deal_price}) AS deal_price")),
                sql(format!("MAX({deal_price}) AS deal_price_max")),
                sql(format!("MAX({cost}) AS cost")),
                sql(format!("MIN({deal_price} - {cost}) AS margin")),
                sql(format!("MAX({}) AS is_below", self.below(price, cost))),
            ]))
    }

    /// The price after the deal, as `deal_service::compute_discount` works it out.
    fn deal(&self, price: &str) -> String {
        let value = self.discount_value;
        if self.discount_type.as_deref() == Some(DiscountType::PERCENTAGE) {
            return format!("ROUND({price} * {:.6}, 2)", (1.0 - value / 100.0).max(0.0));
        }

        format!(
            "CASE WHEN {price} > {value:.2} THEN ROUND({price} - {value:.2}, 2) WHEN {price} IS NULL THEN NULL ELSE 0 END"
        )
    }

    /// 1 when the deal sells it for less than it costs, or for nothing.
    fn below(&self, price: &str, cost: &str) -> String {
        // Without a discount there is no deal to warn about yet.
        if self.discount_value <= 0.0 {
            return "0".to_owned();
        }
        let deal_price = self.deal(price);

        format!(
            "CASE WHEN {price} > 0 AND ({deal_price} <= 0 OR {cost} - ({deal_price}) > {TOLERANCE:.3}) THEN 1 ELSE 0 END"
        )
    }
}

/// The cost for a user who may not see it. PostgreSQL needs its type.
const NO_COST: &str = "CAST(NULL AS DECIMAL(15, 4))";

/// SQL that this module writes itself, from numbers and its own column names.
fn sql(text: String) -> Raw {
    db::raw!(AssertSqlSafe(text))
}
