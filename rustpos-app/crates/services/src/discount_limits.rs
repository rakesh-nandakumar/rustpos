//! `App\Services\DiscountLimits`: how far below its Selling Price a lot may be sold, and by whom.
//!
//! The Minimum Selling Price follows from what the goods cost and the product's markup now, unless
//! one was entered for the lot. An entered minimum and the Cashier Discount Limit are stored on
//! the lot. The lots of a product without batch tracking are one pool at each branch, so their
//! cost is the pool's average, as it is for a sale (`invoice_cost_service::unit_cost`).

use std::collections::{BTreeMap, BTreeSet, HashMap};

use data::models::catalog::Product;
use data::models::inventory::StockBatch;
use data::services::{cost_tracking, price_settings, product_tracking_settings};
use data::support::pricing::price_levels::PriceLevels;
use data::support::{mixed, php};
use data::tenancy::Scoped;
use laravel::db;
use laravel::numeric::Decimal;

pub async fn enabled() -> laravel::Result<bool> {
    price_settings::discount_limits_enabled().await
}

pub async fn levels(
    selling: Option<f64>,
    cost: Option<f64>,
    markup: Option<f64>,
    limit: Option<f64>,
    minimum: Option<f64>,
) -> laravel::Result<PriceLevels> {
    // Entered costs: the Last Price alone, or the Selling Price without one, and no floor below it.
    if !price_settings::cost_calculated().await? {
        return Ok(PriceLevels::resolve(selling, None, None, limit.or(selling), 0.0, None));
    }

    let cost = if cost_tracking::enabled().await? { cost } else { None };
    let share = price_settings::cashier_discount_share().await?;

    Ok(PriceLevels::resolve(selling, cost, markup, limit, share, minimum))
}

pub async fn for_lot(lot: &StockBatch) -> laravel::Result<PriceLevels> {
    let mut levels = for_lots([lot]).await?;

    Ok(levels.remove(&lot.id).unwrap_or_default())
}

/// The price levels of each lot, by lot id.
pub async fn for_lots<'a>(
    lots: impl IntoIterator<Item = &'a StockBatch>,
) -> laravel::Result<HashMap<u64, PriceLevels>> {
    let lots: Vec<&StockBatch> = lots.into_iter().collect();
    let mut by_lot = HashMap::with_capacity(lots.len());

    if !price_settings::cost_calculated().await? {
        for lot in lots {
            let selling = mixed::decimal(&lot.sale_price);
            let limit = mixed::decimal(&lot.discount_limit_price);
            by_lot.insert(lot.id, levels(selling, None, None, limit, None).await?);
        }

        return Ok(by_lot);
    }

    let product_ids: BTreeSet<u64> = lots.iter().map(|lot| lot.product_id).collect();
    let forced = product_tracking_settings::forced_flags().await?;
    // Whether each product tracks batches, and its markup.
    let products: HashMap<u64, (bool, Option<f64>)> = Product::with_trashed()
        .await?
        .filter(Product::id.is_in(product_ids))
        .get()
        .await?
        .into_iter()
        .map(|product| {
            let batches = forced.map_or(product.is_batch_tracked, |forced| forced.is_batch_tracked);

            (product.id, (batches, mixed::decimal(&product.markup_percentage)))
        })
        .collect();

    let mut unbatched: BTreeMap<u64, Vec<u64>> = BTreeMap::new();
    for lot in &lots {
        if !products.get(&lot.product_id).is_some_and(|(batches, _)| *batches) {
            unbatched.entry(lot.branch_id).or_default().push(lot.product_id);
        }
    }
    let mut pooled = HashMap::with_capacity(unbatched.len());
    for (branch_id, product_ids) in unbatched {
        pooled.insert(branch_id, pool_costs(&product_ids, branch_id).await?);
    }

    for lot in lots {
        let (batches, markup) = products.get(&lot.product_id).copied().unwrap_or_default();
        let cost = if batches {
            mixed::decimal(&lot.batch_cost)
        } else {
            pooled
                .get(&lot.branch_id)
                .and_then(|costs| costs.get(&lot.product_id).copied().flatten())
        };
        let levels = levels(
            mixed::decimal(&lot.sale_price),
            cost,
            markup,
            mixed::decimal(&lot.discount_limit_price),
            mixed::decimal(&lot.min_sale_price),
        )
        .await?;
        by_lot.insert(lot.id, levels);
    }

    Ok(by_lot)
}

/// The Cashier Discount Limit for stock put on a branch's shelf without one of its own: the lowest
/// of the product's lots there. `None` when none of them is limited.
pub async fn shelf_limit(product_id: u64, branch_id: u64) -> laravel::Result<Option<f64>> {
    let lots = shelf_lots(product_id, branch_id).await?;

    // Entered costs: only a Last Price that was entered. A lot without one is limited to its own
    // Selling Price, which a new price replaces.
    if !price_settings::cost_calculated().await? {
        return Ok(lowest(lots.iter().map(|lot| mixed::decimal(&lot.discount_limit_price))));
    }

    let levels = for_lots(&lots).await?;

    Ok(lowest(levels.values().map(|levels| levels.limit)))
}

/// The Minimum Selling Price for stock put on a branch's shelf: the lowest one entered for the
/// product's lots there, if any.
pub async fn shelf_minimum(product_id: u64, branch_id: u64) -> laravel::Result<Option<f64>> {
    let lots = shelf_lots(product_id, branch_id).await?;

    Ok(lowest(lots.iter().map(|lot| mixed::decimal(&lot.min_sale_price))))
}

fn lowest(prices: impl Iterator<Item = Option<f64>>) -> Option<f64> {
    prices.flatten().reduce(f64::min)
}

/// A branch's lots of the product that have stock or, when it's sold out, the last one on sale.
async fn shelf_lots(product_id: u64, branch_id: u64) -> laravel::Result<Vec<StockBatch>> {
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::sale_price.is_not_null())
        .latest(StockBatch::id);

    let stocked = lots
        .clone()
        .filter(StockBatch::active().await?)
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .get()
        .await?;
    if !stocked.is_empty() {
        return Ok(stocked);
    }

    lots.limit(1).get().await
}

/// The average cost of each product's stock at a branch, weighted by quantity. A product with any
/// stock of unknown cost has `None`, and a product without stock is left out.
pub async fn pool_costs(product_ids: &[u64], branch_id: u64) -> laravel::Result<HashMap<u64, Option<f64>>> {
    let mut costs = HashMap::new();
    if product_ids.is_empty() || !cost_tracking::enabled().await? {
        return Ok(costs);
    }

    let product_ids: BTreeSet<u64> = product_ids.iter().copied().collect();
    let product_ids: Vec<u64> = product_ids.into_iter().collect();
    // In chunks: a till's catalogue can hold tens of thousands of products.
    for chunk in product_ids.chunks(1000) {
        let pools: Vec<(u64, Decimal, Option<Decimal>, i64)> = StockBatch::everywhere()
            .await?
            .filter(StockBatch::branch_id.eq(branch_id))
            .filter(StockBatch::product_id.is_in(chunk.to_vec()))
            .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
            .group_by(["product_id"])
            .select_column(StockBatch::product_id)
            .add_select([
                db::raw!("SUM(available_quantity)").alias("quantity"),
                db::raw!("SUM(available_quantity * batch_cost)").alias("value"),
                db::raw!("COUNT(CASE WHEN batch_cost IS NULL OR batch_cost < 0 THEN 1 END)").alias("unknown_costs"),
            ])
            .get()
            .await?;

        for (product_id, quantity, value, unknown) in pools {
            let quantity = php::float(quantity);
            let cost = value
                .map(php::float)
                .filter(|_| unknown == 0 && quantity > 0.0)
                .map(|value| value / quantity);
            costs.insert(product_id, cost);
        }
    }

    Ok(costs)
}
