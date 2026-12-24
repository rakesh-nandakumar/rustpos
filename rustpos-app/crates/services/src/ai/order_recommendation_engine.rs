//! `App\Services\Ai\OrderRecommendationEngine`: what a branch should order, and how much of it.
//!
//! ```text
//! recommended = max(0, target − available)
//! available   = on hand − expiring − committed + incoming
//! target      = velocity × (lead time + order cover + safety stock), at least the reorder floor
//! ```

use std::collections::{HashMap, HashSet};
use std::time::Duration;

use data::models::BranchStock;
use data::models::catalog::Product;
use data::models::inventory::{Grn, GrnItem, StockBatch};
use data::models::lookups::{GrnStatus, Status};
use data::models::purchasing::{PurchaseOrder, PurchaseOrderItem, Supplier};
use data::models::sales::{SalesOrder, SalesOrderItem};
use data::support::settings::AiSection;
use data::support::{mixed, php};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::cache;
use laravel::db::{self, Condition};
use laravel::model::Relation;
use laravel::numeric::Decimal;
use laravel::str;
use laravel::time::ToSpan;
use laravel::time::civil::{Date, DateTime};
use serde::{Deserialize, Serialize};

use super::demand_forecaster::DemandSignal;
use super::recommendation_explainer::{Metrics, Signal, Trend, explain};
use super::{ai_recommendation_settings, rule_based_demand_forecaster as forecaster};
use crate::lot_pricing;

/// Every product at or below its reorder level, and every one that will run short.
pub const MODE_AI: &str = "ai";

/// Only products that are at or below their reorder level.
pub const MODE_REORDER_LEVEL: &str = "reorder_level";

const CACHE_TTL: Duration = Duration::from_mins(5);

/// Below this, a daily velocity counts as none.
const NO_VELOCITY: f64 = 0.0001;

const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct RecommendationRequest {
    pub branch_id: u64,
    pub supplier_id: Option<u64>,
    /// [`MODE_AI`] when it's left out.
    pub mode: Option<String>,
    /// Lists the products that need no order too.
    pub include_zero: bool,
    /// Works it out again, even if the last answer is less than five minutes old.
    pub fresh: bool,
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct Recommendations {
    pub meta: Meta,
    pub recommendations: Vec<Recommendation>,
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct Meta {
    pub mode: String,
    pub generated_at: String,
    pub products_analysed: usize,
    pub history_days: i64,
    /// Whether the supplier has products or purchases. `None` when no supplier was asked for.
    pub supplier_history: Option<bool>,
    pub params: Params,
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct Params {
    pub default_lead_time_days: i64,
    pub safety_stock_days: i64,
    pub order_cover_days: i64,
    pub velocity_window_days: i64,
    pub slow_moving_days: i64,
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct Recommendation {
    #[serde(flatten)]
    pub metrics: Metrics,
    pub product_id: u64,
    pub product_name: String,
    pub sku: String,
    pub barcode: Option<String>,
    pub unit_id: Option<u64>,
    pub unit_label: Option<String>,
    pub is_fractional_unit: bool,
    pub unit_cost: Option<f64>,
    pub signal: Signal,
    pub reasons: Vec<String>,
    pub supplier_id: Option<u64>,
    pub supplier_name: Option<String>,
    pub supplier_history: bool,
}

/// Who delivers a product, and in how many days.
#[derive(Clone, Debug)]
struct LeadTime {
    supplier_id: Option<u64>,
    supplier_name: Option<String>,
    days: i64,
}

/// A lot that expires, for netting it against its product's own delivery date.
struct ExpiringLot {
    expiry_date: Date,
    quantity: f64,
}

pub async fn recommend(request: &RecommendationRequest) -> laravel::Result<Recommendations> {
    let mode = request.mode.as_deref().unwrap_or(MODE_AI);
    let settings = ai_recommendation_settings::for_current_tenant().await?;
    let key = cache_key(request, mode, &settings).await?;
    if request.fresh {
        cache::forget(&key).await?;
    }

    cache::remember(&key, CACHE_TTL, async || compute(request, mode, &settings).await).await
}

/// Drops the tenant's cached recommendations, whatever they were asked for. Their keys can't be
/// listed, so from now on the tenant's keys get another name, and the old entries expire.
pub async fn forget_tenant(tenant_id: u64) -> laravel::Result<()> {
    // It lasts longer than any entry with the old name.
    cache::put(&round_key(tenant_id), str::random(8), CACHE_TTL + CACHE_TTL).await
}

fn round_key(tenant_id: u64) -> String {
    format!("ai_recommendations_round:{tenant_id}")
}

async fn compute(
    request: &RecommendationRequest,
    mode: &str,
    settings: &AiSection,
) -> laravel::Result<Recommendations> {
    let branch_id = request.branch_id;
    let now = laravel::now().with_time_zone(context::current().app_timezone());
    let as_of = now.datetime();
    let window = nearest_window(settings.velocity_window_days);

    let (candidates, supplier_history) = candidate_product_ids(request.supplier_id).await?;
    let products = products(candidates, mode).await?;
    let meta = Meta {
        mode: mode.to_owned(),
        // Carbon's `toIso8601String()`.
        generated_at: now.strftime("%Y-%m-%dT%H:%M:%S%:z").to_string(),
        products_analysed: products.len(),
        history_days: window,
        supplier_history,
        params: Params {
            default_lead_time_days: settings.default_lead_time_days,
            safety_stock_days: settings.safety_stock_days,
            order_cover_days: settings.order_cover_days,
            velocity_window_days: window,
            slow_moving_days: settings.slow_moving_days,
        },
    };
    if products.is_empty() {
        return Ok(Recommendations {
            meta,
            recommendations: Vec::new(),
        });
    }

    let ids: Vec<u64> = products.iter().map(|product| product.id).collect();
    let supplier = match request.supplier_id.filter(|id| *id != 0) {
        Some(id) => Supplier::scoped().await?.find(id).await?,
        None => None,
    };
    let lead_times = lead_times(&products, supplier, settings.default_lead_time_days).await?;
    let on_hand = on_hand(branch_id, &ids).await?;
    let incoming = incoming(branch_id, &ids).await?;
    let committed = committed(branch_id, &ids).await?;
    let demand = forecaster::forecast(branch_id, &ids, as_of).await?;
    let longest = lead_times
        .values()
        .map(|lead_time| lead_time.days)
        .max()
        .unwrap_or(settings.default_lead_time_days);
    let expiring = expiring_lots(branch_id, &ids, order_end(as_of, longest, settings)).await?;

    let mut rows = Vec::new();
    for product in &products {
        let lead_time = &lead_times[&product.id];
        let cutoff = order_end(as_of, lead_time.days, settings);
        let stock = Stock {
            on_hand: on_hand.get(&product.id).copied().unwrap_or(0.0),
            incoming: incoming.get(&product.id).copied().unwrap_or(0.0),
            committed: committed.get(&product.id).copied().unwrap_or(0.0),
            expiring: expiring
                .get(&product.id)
                .into_iter()
                .flatten()
                .filter(|lot| lot.expiry_date <= cutoff)
                .fold(0.0, |sum, lot| sum + lot.quantity),
        };
        let Some(metrics) = metrics(
            product,
            mode,
            as_of,
            settings,
            lead_time.days,
            &stock,
            demand.get(&product.id),
        ) else {
            continue;
        };
        let explanation = explain(&metrics);
        let unit = product.base_unit.as_ref();

        rows.push(Recommendation {
            metrics,
            product_id: product.id,
            product_name: product.name.clone(),
            sku: product.sku.clone(),
            barcode: product.barcode.clone(),
            unit_id: product.base_unit_id,
            unit_label: unit.map(|unit| unit.code.clone()),
            is_fractional_unit: unit.is_some_and(|unit| unit.is_fractional),
            unit_cost: lot_pricing::latest(product.id, None).await?.unit_cost,
            signal: explanation.signal,
            reasons: explanation.reasons,
            supplier_id: lead_time.supplier_id,
            supplier_name: lead_time.supplier_name.clone(),
            supplier_history: supplier_history.unwrap_or(true),
        });
    }

    if !request.include_zero {
        rows.retain(|row| row.metrics.recommended_quantity > 0.0 || row.signal <= Signal::RunsOutBeforeDelivery);
    }
    let cover = |row: &Recommendation| row.metrics.days_of_cover.unwrap_or(f64::MAX);
    rows.sort_by(|a, b| a.signal.cmp(&b.signal).then(cover(a).total_cmp(&cover(b))));

    Ok(Recommendations {
        meta,
        recommendations: rows,
    })
}

async fn products(candidates: Vec<u64>, mode: &str) -> laravel::Result<Vec<Product>> {
    if candidates.is_empty() {
        return Ok(Vec::new());
    }
    let mut query = Product::scoped()
        .await?
        .filter(Product::id.is_in(candidates))
        .filter(Product::is_active.eq(true));
    if mode == MODE_REORDER_LEVEL {
        query = query.filter(Product::reorder_level.is_not_null());
    }

    query.with(Product::base_unit).order_by(Product::id).get().await
}

/// The products to look at, and, for a supplier, whether it has products or purchases.
async fn candidate_product_ids(supplier_id: Option<u64>) -> laravel::Result<(Vec<u64>, Option<bool>)> {
    let active = Product::scoped().await?.filter(Product::is_active.eq(true));
    let Some(supplier_id) = supplier_id else {
        return Ok((active.pluck(Product::id).await?, None));
    };

    // A product has one supplier: the supplier's own products, and those with no supplier that
    // were bought or ordered from it. Another supplier's product is ordered from that supplier.
    let own = active
        .clone()
        .filter(Product::supplier_id.eq(supplier_id))
        .pluck(Product::id)
        .await?;
    let unassigned = Product::supplier_id.is_null() & Product::visible().await?;

    let received = confirmed_grn().await? & Grn::supplier_id.eq(supplier_id);
    let from_grns = GrnItem::scoped()
        .await?
        .filter(GrnItem::grn.exists_where(received))
        .filter(GrnItem::product.exists_where(unassigned.clone()))
        .distinct()
        .pluck(GrnItem::product_id)
        .await?;

    let ordered = PurchaseOrder::visible_without(ANY_BRANCH).await? & PurchaseOrder::supplier_id.eq(supplier_id);
    let from_orders = PurchaseOrderItem::scoped()
        .await?
        .filter(PurchaseOrderItem::purchase_order.exists_where(ordered))
        .filter(PurchaseOrderItem::product.exists_where(unassigned))
        .distinct()
        .pluck(PurchaseOrderItem::product_id)
        .await?;

    let known: HashSet<u64> = own
        .into_iter()
        .chain(from_grns.into_iter().flatten())
        .chain(from_orders)
        .collect();
    if !known.is_empty() {
        return Ok((known.into_iter().collect(), Some(true)));
    }

    // A new supplier: every active product that no other supplier has.
    let ids = active.filter(Product::supplier_id.is_null()).pluck(Product::id).await?;

    Ok((ids, Some(false)))
}

async fn confirmed_grn() -> laravel::Result<Condition> {
    Ok(Grn::visible_without(ANY_BRANCH).await? & Grn::grn_status_id.eq(GrnStatus::CONFIRMED as u16))
}

async fn on_hand(branch_id: u64, product_ids: &[u64]) -> laravel::Result<HashMap<u64, f64>> {
    let rows: Vec<(u64, Decimal)> = BranchStock::everywhere()
        .await?
        .filter(BranchStock::branch_id.eq(branch_id))
        .filter(BranchStock::product_id.is_in(product_ids.to_vec()))
        .select_column(BranchStock::product_id)
        .add_select(["quantity"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(id, quantity)| (id, php::float(quantity)))
        .collect())
}

/// What confirmed purchase orders of the branch still have to bring.
async fn incoming(branch_id: u64, product_ids: &[u64]) -> laravel::Result<HashMap<u64, f64>> {
    let on_the_way = Status::code.is_in([Status::PO_CONFIRMED, Status::PO_SENT, Status::PO_PARTIAL]);
    let orders = PurchaseOrder::visible_without(ANY_BRANCH).await?
        & PurchaseOrder::branch_id.eq(branch_id)
        & PurchaseOrder::status.exists_where(on_the_way & Status::visible().await?);
    let rows: Vec<(u64, Decimal)> = PurchaseOrderItem::scoped()
        .await?
        .filter(PurchaseOrderItem::product_id.is_in(product_ids.to_vec()))
        .filter(PurchaseOrderItem::purchase_order.exists_where(orders))
        .group_by(["product_id"])
        .select_column(PurchaseOrderItem::product_id)
        .add_select([db::raw!("SUM(ordered_quantity - received_quantity)").alias("qty")])
        .get()
        .await?;

    Ok(at_least_zero(rows))
}

/// What open sales orders of the branch have promised to customers.
async fn committed(branch_id: u64, product_ids: &[u64]) -> laravel::Result<HashMap<u64, f64>> {
    let orders = SalesOrder::visible_without(ANY_BRANCH).await?
        & SalesOrder::branch_id.eq(branch_id)
        & SalesOrder::open().await?;
    let rows: Vec<(Option<u64>, Decimal)> = SalesOrderItem::scoped()
        .await?
        .filter(SalesOrderItem::product_id.is_in(product_ids.to_vec()))
        .filter(SalesOrderItem::sales_order.exists_where(orders))
        .group_by(["product_id"])
        .select_column(SalesOrderItem::product_id)
        .add_select([db::raw!("SUM(quantity)").alias("qty")])
        .get()
        .await?;

    Ok(at_least_zero(
        rows.into_iter()
            .filter_map(|(product_id, quantity)| Some((product_id?, quantity))),
    ))
}

fn at_least_zero(rows: impl IntoIterator<Item = (u64, Decimal)>) -> HashMap<u64, f64> {
    rows.into_iter()
        .map(|(product_id, quantity)| (product_id, php::float(quantity).max(0.0)))
        .collect()
}

async fn expiring_lots(
    branch_id: u64,
    product_ids: &[u64],
    until: Date,
) -> laravel::Result<HashMap<u64, Vec<ExpiringLot>>> {
    let rows: Vec<(u64, Date, Decimal)> = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.is_in(product_ids.to_vec()))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::expiring_before(until))
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .select_column(StockBatch::product_id)
        .add_select(["expiry_date", "available_quantity"])
        .get()
        .await?;

    let mut lots: HashMap<u64, Vec<ExpiringLot>> = HashMap::new();
    for (product_id, expiry_date, quantity) in rows {
        lots.entry(product_id).or_default().push(ExpiringLot {
            expiry_date,
            quantity: php::float(quantity),
        });
    }

    Ok(lots)
}

/// Each product's supplier and delivery time: the supplier that was asked for, else the product's
/// own, else the one that delivered it last.
async fn lead_times(
    products: &[Product],
    supplier: Option<Supplier>,
    default: i64,
) -> laravel::Result<HashMap<u64, LeadTime>> {
    let from = |supplier: Option<&Supplier>| LeadTime {
        supplier_id: supplier.map(|supplier| supplier.id),
        supplier_name: supplier.map(|supplier| supplier.name.clone()),
        days: supplier
            .and_then(|supplier| supplier.lead_time_days)
            .map_or(default, i64::from),
    };
    if supplier.is_some() {
        let lead_time = from(supplier.as_ref());

        return Ok(products.iter().map(|product| (product.id, lead_time.clone())).collect());
    }

    let own: HashSet<u64> = products.iter().filter_map(|product| product.supplier_id).collect();
    let own: HashMap<u64, Supplier> = Supplier::scoped()
        .await?
        .filter(Supplier::id.is_in(own.into_iter().collect::<Vec<_>>()))
        .get()
        .await?
        .into_iter()
        .map(|supplier| (supplier.id, supplier))
        .collect();

    let ids: Vec<u64> = products.iter().map(|product| product.id).collect();
    let received = GrnItem::scoped()
        .await?
        .filter(GrnItem::product_id.is_in(ids))
        .filter(GrnItem::grn.exists_where(confirmed_grn().await? & Grn::supplier_id.is_not_null()))
        .with(GrnItem::grn.with(Grn::supplier))
        .get()
        .await?;
    let mut latest: HashMap<u64, &Grn> = HashMap::new();
    let received_at = |grn: &Grn| grn.confirmed_at.or(grn.created_at);
    for item in &received {
        let (Some(product_id), Some(grn)) = (item.product_id, item.grn.as_ref()) else {
            continue;
        };
        // Of two at the same time, the first stays.
        let newest = latest.entry(product_id).or_insert(grn);
        if received_at(grn) > received_at(newest) {
            *newest = grn;
        }
    }

    Ok(products
        .iter()
        .map(|product| {
            let own = product.supplier_id.and_then(|id| own.get(&id));
            let last = latest.get(&product.id).and_then(|grn| grn.supplier.as_ref());

            (product.id, from(own.or(last)))
        })
        .collect())
}

/// The forecast's window of 7, 30 or 90 days that is closest to the setting. It's the one that
/// "sells a day" quotes: the recommended quantity always blends all three.
fn nearest_window(configured: i64) -> i64 {
    match configured {
        ..=15 => 7,
        16..=60 => 30,
        _ => 90,
    }
}

/// The last day that an order placed now has to cover.
fn order_end(as_of: DateTime, lead_time_days: i64, settings: &AiSection) -> Date {
    as_of
        .date()
        .saturating_add((lead_time_days + settings.order_cover_days).days())
}

/// What the branch has of a product, and what is on its way in and out.
struct Stock {
    on_hand: f64,
    incoming: f64,
    committed: f64,
    expiring: f64,
}

/// `None` for a product that the mode leaves out.
fn metrics(
    product: &Product,
    mode: &str,
    as_of: DateTime,
    settings: &AiSection,
    lead_time_days: i64,
    stock: &Stock,
    demand: Option<&DemandSignal>,
) -> Option<Metrics> {
    let demand = demand.copied().unwrap_or_default();
    let days_seen = demand
        .first_seen_at
        .map(|first| (days_between(first, as_of) as i64).max(1));
    let a_day = |sold: f64, window: i64| days_seen.map_or(0.0, |days| sold / window.min(days) as f64);
    let (v7, v30, v90) = (
        a_day(demand.sold_7, 7),
        a_day(demand.sold_30, 30),
        a_day(demand.sold_90, 90),
    );
    let velocity = 0.5 * v7 + 0.3 * v30 + 0.2 * v90;
    let window = nearest_window(settings.velocity_window_days);

    let trend = if v30 > NO_VELOCITY {
        match v7 / v30 {
            ratio if ratio >= 1.2 => Trend::Rising,
            ratio if ratio <= 0.8 => Trend::Falling,
            _ => Trend::Steady,
        }
    } else if v7 > NO_VELOCITY {
        Trend::Rising
    } else {
        Trend::Steady
    };

    let available = stock.on_hand - stock.expiring - stock.committed + stock.incoming;
    let reorder_level = mixed::decimal(&product.reorder_level);
    let reorder_quantity = mixed::decimal(&product.reorder_quantity);
    let below_reorder_level = reorder_level.is_some_and(|level| stock.on_hand + stock.incoming <= level);
    let by_reorder_level = mode == MODE_REORDER_LEVEL;
    if by_reorder_level && !below_reorder_level {
        return None;
    }

    let is_slow_moving = velocity <= NO_VELOCITY
        && !below_reorder_level
        && demand
            .last_sold_at
            .is_none_or(|sold_at| days_between(sold_at, as_of) > settings.slow_moving_days as f64);

    let (target, recommended) = match reorder_quantity {
        // The merchant's own fixed quantity, so it isn't netted against the stock.
        Some(quantity) if by_reorder_level => (quantity, quantity),
        _ => {
            let days = lead_time_days + settings.order_cover_days + settings.safety_stock_days;
            let mut target = velocity * days as f64;
            if let Some(level) = reorder_level {
                let floor = if velocity > NO_VELOCITY {
                    level + velocity * lead_time_days as f64
                } else {
                    2.0 * level
                };
                target = target.max(floor);
            }
            let missing = target - available;

            (target, if missing > 0.0 { missing } else { 0.0 })
        }
    };
    let recommended = if is_slow_moving { 0.0 } else { recommended };
    let is_fractional = product.base_unit.as_ref().is_some_and(|unit| unit.is_fractional);

    Some(Metrics {
        on_hand: stock.on_hand,
        incoming: stock.incoming,
        committed: stock.committed,
        expiring: stock.expiring,
        available,
        velocity_per_day: match window {
            7 => v7,
            90 => v90,
            _ => v30,
        },
        velocity_window_days: window,
        trend,
        days_of_cover: (velocity > NO_VELOCITY).then(|| available / velocity),
        lead_time_days,
        order_cover_days: settings.order_cover_days,
        safety_stock_days: settings.safety_stock_days,
        reorder_level,
        reorder_quantity,
        below_reorder_level,
        target_quantity: target,
        recommended_quantity: if is_fractional {
            php::round(recommended, 2)
        } else {
            recommended.ceil()
        },
        is_slow_moving,
        last_sold_at: demand.last_sold_at,
    })
}

/// Carbon's `$from->diffInDays($to)`: whole days and the part of a day, negative backwards.
fn days_between(from: DateTime, to: DateTime) -> f64 {
    to.duration_since(from).as_secs_f64() / 86_400.0
}

async fn cache_key(request: &RecommendationRequest, mode: &str, settings: &AiSection) -> laravel::Result<String> {
    let tenant_id = context::current().tenant_id().unwrap_or(0);
    let round: Option<String> = cache::get(&round_key(tenant_id)).await?;
    let round = round.unwrap_or_default();
    let supplier = request
        .supplier_id
        .map_or_else(|| "all".to_owned(), |id| id.to_string());

    Ok(format!(
        "ai_recommendations:{tenant_id}:{round}:{}:{supplier}:{mode}:{}:{}-{}-{}-{}-{}",
        request.branch_id,
        u8::from(request.include_zero),
        settings.default_lead_time_days,
        settings.safety_stock_days,
        settings.order_cover_days,
        settings.velocity_window_days,
        settings.slow_moving_days,
    ))
}
