//! `App\Services\BundleService`: what is in a bundle, and whether a branch can sell it.

use serde::{Deserialize, Serialize};

use crate::batch_service;
use crate::models::BranchStock;
use crate::models::catalog::{BundleItem, ProductBundle};
use crate::stock_exceptions::InsufficientStockException;
use crate::support::php;
use crate::tenancy::Scoped;

/// A product of a bundle, as the sale of the bundle takes it from stock.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct BundleComponent {
    pub product_id: u64,
    pub quantity: f64,
    pub unit_id: Option<u64>,
    pub sale_price: f64,
    pub batch_id: u64,
}

/// The products of `qty` bundles, each with the price of the lot that the branch sells next: the
/// lot that the sale will take it from. A product without such a lot makes the bundle unsellable.
pub async fn expand(
    bundle: &ProductBundle,
    qty: f64,
    branch_id: u64,
    allow_negative_stock: bool,
) -> laravel::Result<Vec<BundleComponent>> {
    let mut components = Vec::new();
    for item in items(bundle).await? {
        let (batch_id, sale_price) = sellable_lot(item.product_id, branch_id, allow_negative_stock).await?;
        components.push(BundleComponent {
            product_id: item.product_id,
            quantity: php::float(item.quantity) * qty,
            unit_id: item.unit_id,
            sale_price,
            batch_id,
        });
    }

    Ok(components)
}

/// What one bundle's products cost when they are bought separately.
pub async fn components_retail_total(
    bundle: &ProductBundle,
    branch_id: u64,
    allow_negative_stock: bool,
) -> laravel::Result<f64> {
    let mut total = 0.0;
    for item in items(bundle).await? {
        let (_, sale_price) = sellable_lot(item.product_id, branch_id, allow_negative_stock).await?;
        total += sale_price * php::float(item.quantity);
    }

    Ok(total)
}

/// Fails with an [`InsufficientStockException`] for the first product that the branch doesn't have
/// enough of.
pub async fn validate_stock(
    bundle: &ProductBundle,
    branch_id: u64,
    qty: f64,
    allow_negative_stock: bool,
) -> laravel::Result<()> {
    if allow_negative_stock {
        return Ok(());
    }

    for item in items(bundle).await? {
        let needed = php::float(item.quantity) * qty;
        let available = BranchStock::quantity_for(branch_id, item.product_id).await?;
        if available < needed {
            return Err(InsufficientStockException::new(branch_id, item.product_id, available, needed).into());
        }
    }

    Ok(())
}

/// The id and price of the lot of a product that the branch sells next.
async fn sellable_lot(product_id: u64, branch_id: u64, allow_negative_stock: bool) -> laravel::Result<(u64, f64)> {
    let lots = batch_service::sellable_for(product_id, branch_id, None, allow_negative_stock).await?;
    let Some(lot) = lots.into_iter().next() else {
        let message = format!("Product #{product_id} has no sellable lot at this branch — nothing to bundle from.");

        return Err(InsufficientStockException::new(branch_id, product_id, 0.0, 0.0)
            .with_message(message)
            .into());
    };

    Ok((lot.id, lot.sale_price.map_or(0.0, php::float)))
}

/// `$bundle->items`.
async fn items(bundle: &ProductBundle) -> laravel::Result<Vec<BundleItem>> {
    match bundle.items.try_loaded() {
        Some(items) => Ok(items.to_vec()),
        None => {
            BundleItem::scoped()
                .await?
                .filter(BundleItem::bundle_id.eq(bundle.id))
                .get()
                .await
        }
    }
}
