//! `App\Services\InvoiceCostService`: what sold stock cost, and which part of an invoice's total
//! each line brings in. Quantities and costs are in the product's base unit.

use data::models::catalog::Product;
use data::models::inventory::StockBatch;
use data::support::php;
use data::tenancy::Scoped;
use laravel::numeric::Decimal;

use crate::batch_service::is_batch_tracked;

/// The cost of one unit of a lot, or `None` when it isn't known. The lots of a product without
/// batch tracking are one pool, so theirs is the pool's average; this locks them.
pub async fn unit_cost(batch: &StockBatch) -> laravel::Result<Option<f64>> {
    let product = Product::with_trashed().await?.find(batch.product_id).await?;
    if let Some(product) = product
        && is_batch_tracked(&product).await?
    {
        return Ok(batch.batch_cost.clone().map(php::float).filter(|cost| *cost >= 0.0));
    }

    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(batch.branch_id))
        .filter(StockBatch::product_id.eq(batch.product_id))
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .lock_for_update()
        .get()
        .await?;
    let quantity: f64 = lots.iter().map(|lot| php::float(lot.available_quantity.clone())).sum();
    let mut value = 0.0;
    for lot in &lots {
        match lot.batch_cost.clone().map(php::float) {
            Some(cost) if cost >= 0.0 => value += php::float(lot.available_quantity.clone()) * cost,
            _ => return Ok(None),
        }
    }

    Ok((quantity > 0.0).then(|| value / quantity))
}
