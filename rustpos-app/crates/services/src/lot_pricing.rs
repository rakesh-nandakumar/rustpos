//! `App\Support\LotPricing`: the cost and price that a product last had at a branch.

use serde::{Deserialize, Serialize};

use crate::models::inventory::StockBatch;
use crate::support::mixed;

#[derive(Clone, Copy, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct LatestPricing {
    pub unit_cost: Option<f64>,
    pub sale_price: Option<f64>,
}

/// From the product's newest active lot: blank when it was never received there. The branch is the
/// caller's own choice, so the user's branch doesn't limit it.
pub async fn latest(product_id: u64, branch_id: Option<u64>) -> laravel::Result<LatestPricing> {
    let mut lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::active().await?);
    if let Some(branch_id) = branch_id.filter(|id| *id != 0) {
        lots = lots.filter(StockBatch::branch_id.eq(branch_id));
    }
    let Some(lot) = lots.order_by(StockBatch::created_at.desc()).first().await? else {
        return Ok(LatestPricing::default());
    };

    Ok(LatestPricing {
        unit_cost: mixed::decimal(&lot.batch_cost),
        sale_price: mixed::decimal(&lot.sale_price),
    })
}
