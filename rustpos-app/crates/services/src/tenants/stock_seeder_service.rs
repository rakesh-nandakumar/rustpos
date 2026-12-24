//! `App\Services\StockSeederService`: gives every product that has a priced, active lot more units
//! at that lot's price, without a goods receipt. It's for demos and tests. The stock movements are
//! adjustments, so the bin card shows them for what they are.

use laravel::db::Condition;
use laravel::numeric::Decimal;
use laravel::str;
use serde::Serialize;

use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::models::lookups::MovementType;
use crate::support::{clock, php, shared};
use crate::tenancy::Scoped;
use crate::{batch_service, serial_service, stock_movement_service};

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Seeded {
    pub products: i64,
    pub units: i64,
}

/// Seeds the current business's products, each with its newest priced lot.
pub async fn seed_priced_batches(units_per_product: i64) -> laravel::Result<Seeded> {
    shared::transaction(async |_| {
        let mut seeded = Seeded::default();
        let mut last = 0;
        loop {
            let priced_lots = StockBatch::scoped().await?.filter(priced().await?);
            let products = Product::scoped()
                .await?
                .filter(Product::id.is_in(priced_lots.select_column(StockBatch::product_id)))
                .filter(Product::id.gt(last))
                .order_by(Product::id.asc())
                .limit(100)
                .get()
                .await?;
            let Some(newest) = products.last() else {
                return Ok(seeded);
            };
            last = newest.id;

            for product in &products {
                let batch = StockBatch::scoped()
                    .await?
                    .filter(StockBatch::product_id.eq(product.id))
                    .filter(priced().await?)
                    .order_by(StockBatch::created_at.desc())
                    .first()
                    .await?;
                if let Some(mut batch) = batch {
                    seed_batch(product, &mut batch, units_per_product).await?;
                    seeded.products += 1;
                    seeded.units += units_per_product;
                }
            }
        }
    })
    .await
}

async fn priced() -> laravel::Result<Condition> {
    Ok(
        StockBatch::active().await?
            & StockBatch::sale_price.is_not_null()
            & StockBatch::sale_price.gt(Decimal::from(0)),
    )
}

async fn seed_batch(product: &Product, batch: &mut StockBatch, units: i64) -> laravel::Result<()> {
    #[allow(clippy::cast_precision_loss, reason = "a number of units for a demo")]
    let quantity = units as f64;
    batch_service::receive_more(batch, quantity).await?;

    let price = batch.sale_price.as_ref().map(ToString::to_string).unwrap_or_default();
    let movement = stock_movement_service::record(
        batch.branch_id,
        product.id,
        MovementType::ADJUSTMENT,
        quantity,
        batch.batch_cost.clone().map(php::float),
        None,
        None,
        Some(&format!("SEED-{}", clock::now().strftime("%Y%m%d%H%M%S"))),
        Some(&format!(
            "Seeded {units} stock units via Master Control at the lot's existing price (Rs. {price})."
        )),
        Some(&product.name),
        None,
        Some(batch.id),
        false,
    )
    .await?;
    if !product.is_serial_tracked {
        return Ok(());
    }

    // Each unit gets a serial of its own, so that the lot still adds up.
    let serials: Vec<String> = (0..units)
        .map(|_| format!("SEED-{}-{}", product.sku, str::random(6).to_uppercase()))
        .collect();
    let created = serial_service::create_from_grn(product.id, Some(batch.id), batch.branch_id, &serials).await?;
    let ids: Vec<u64> = created.iter().map(|serial| serial.id).collect();

    serial_service::link_to_movement(&movement, &ids).await
}
