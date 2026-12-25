//! `App\Services\BatchService`: the lots of `stock_batches`. No other service writes that table.
//!
//! A product with batch tracking keeps one lot per receipt. The lots of any other product are one
//! pool per branch: they share one average cost, and any of them may be sold.

use std::collections::BTreeMap;

use data::models::BranchStock;
use data::models::catalog::Product;
use data::models::inventory::{Grn, StockBatch};
use data::models::lookups::Status;
use data::services::{cost_tracking, document_number_service};
use data::support::{clock, exceptions, php, shared};
use data::tenancy::{Scoped, context, stamps};
use laravel::db::{Builder, col, values};
use laravel::model::{Relation, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};

use crate::invoice_cost_service::unit_cost;
use crate::stock_columns::{cost, price, quantity as units};

/// How far the lots and the branch's stock may differ before [`reconcile_quantities`] reports it.
const RECONCILE_EPSILON: f64 = 0.0005;

/// A receipt's goods: PHP's `$data` array.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct BatchData {
    pub branch_id: u64,
    pub product_id: u64,
    pub manufacture_date: Option<Date>,
    pub expiry_date: Option<Date>,
    pub received_quantity: f64,
    pub batch_cost: Option<f64>,
    pub sale_price: Option<f64>,
    pub discount_limit_price: Option<f64>,
    pub min_sale_price: Option<f64>,
    pub grn_item_id: Option<u64>,
    pub grn_id: Option<u64>,
    pub notes: Option<String>,
}

/// A part of an outgoing quantity, and the lot it comes from.
#[derive(Clone, Debug)]
pub struct Allocation {
    pub batch_id: u64,
    pub batch: StockBatch,
    pub quantity: f64,
}

#[derive(Clone, Copy, Debug, PartialEq, Serialize)]
pub struct PriceRange {
    pub price_min: f64,
    pub price_max: f64,
    pub lot_count: i64,
}

#[derive(Clone, Copy, Debug, PartialEq, Serialize)]
pub struct CostRange {
    pub cost_min: f64,
    pub cost_max: f64,
    pub lot_count: i64,
}

/// A product whose lots don't add up to the branch's stock.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Drift {
    pub branch_id: u64,
    pub product_id: u64,
    pub product: String,
    pub on_hand: f64,
    pub lot_cover: f64,
    pub drift: f64,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct Reconciliation {
    pub drift: Vec<Drift>,
    pub fixed: i64,
}

/// A quantity column of a lot.
#[derive(Clone, Copy)]
enum Quantity {
    Received,
    Available,
    Reserved,
    Damaged,
}

/// Creates a lot for a confirmed GRN line. The lot owns the selling price, so one without a price
/// can't be sold.
pub async fn create_from_grn(data: &BatchData) -> laravel::Result<StockBatch> {
    receive(data, data.manufacture_date, data.expiry_date, data.notes.as_deref()).await
}

/// Fills in the lot that a draft GRN created.
pub async fn update_from_grn(batch: &mut StockBatch, data: &BatchData) -> laravel::Result<StockBatch> {
    let received = units(data.received_quantity)?;
    let batch_cost = data.batch_cost.map(cost).transpose()?.or(batch.batch_cost.clone());
    let sale_price = data.sale_price.map(price).transpose()?.or(batch.sale_price.clone());
    let discount_limit_price = data
        .discount_limit_price
        .map(price)
        .transpose()?
        .or(batch.discount_limit_price.clone());
    let min_sale_price = data
        .min_sale_price
        .map(price)
        .transpose()?
        .or(batch.min_sale_price.clone());
    let manufacture_date = data.manufacture_date.or(batch.manufacture_date);
    let expiry_date = data.expiry_date.or(batch.expiry_date);
    update!(batch {
        received_quantity: received.clone(),
        available_quantity: received,
        batch_cost,
        sale_price,
        discount_limit_price,
        min_sale_price,
        manufacture_date,
        expiry_date,
        notes: data.notes.clone(),
    })
    .await?;

    fresh(batch).await
}

/// Picks the lots for an outgoing quantity in the product's sell order: the lot that expires first
/// for a product that tracks expiry (FEFO), otherwise the oldest (FIFO). When there isn't enough
/// stock, the parts add up to less.
pub async fn allocate(
    product_id: u64,
    branch_id: u64,
    quantity: f64,
    expiry_tracked: Option<bool>,
) -> laravel::Result<Vec<Allocation>> {
    let lots = StockBatch::scoped()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?);
    let lots = StockBatch::sell_order(lots, sells_by_expiry(product_id, expiry_tracked).await?)
        .get()
        .await?;

    Ok(split(lots, quantity, 0.0))
}

/// Picks from the pool of a product without batch tracking, the oldest lot first. A pool can have
/// several lots (old data, or a transfer that arrived next to existing stock), and none may go
/// below zero while another still has units.
pub async fn allocate_unified(product_id: u64, branch_id: u64, quantity: f64) -> laravel::Result<Vec<Allocation>> {
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .order_by(StockBatch::created_at)
        .get()
        .await?;

    Ok(split(lots, quantity, 0.0001))
}

/// The lots of a product that a branch can sell, the next one to sell first, each with its receipt
/// and supplier loaded. `include_empty` adds priced lots with nothing left, for tenants that allow
/// negative stock.
pub async fn sellable_for(
    product_id: u64,
    branch_id: u64,
    expiry_tracked: Option<bool>,
    include_empty: bool,
) -> laravel::Result<Vec<StockBatch>> {
    let receipts = Grn::visible().await?;

    sellable(product_id, branch_id, expiry_tracked, include_empty)
        .await?
        .with(StockBatch::grn.query(|grns| grns.filter(receipts)).with(Grn::supplier))
        .get()
        .await
}

/// The next lot of a product that a branch sells: the default of the lot picker, and the only lot
/// that a scanned barcode may take without the permission to override.
pub async fn front_lot_id(
    product_id: u64,
    branch_id: u64,
    expiry_tracked: Option<bool>,
    include_empty: bool,
) -> laravel::Result<Option<u64>> {
    sellable(product_id, branch_id, expiry_tracked, include_empty)
        .await?
        .value(StockBatch::id)
        .await
}

/// The lowest and highest selling price of each product's lots with stock. Without a branch, it
/// covers the branches that the user can see.
pub async fn price_ranges_for(
    product_ids: &[u64],
    branch_id: Option<u64>,
) -> laravel::Result<BTreeMap<u64, PriceRange>> {
    let ranges = ranges(product_ids, branch_id, "sale_price").await?;

    Ok(ranges
        .into_iter()
        .map(|(product_id, price_min, price_max, lot_count)| {
            let range = PriceRange {
                price_min: php::float(price_min),
                price_max: php::float(price_max),
                lot_count,
            };
            (product_id, range)
        })
        .collect())
}

/// The lowest and highest cost of each product's lots with stock. See [`price_ranges_for`].
pub async fn cost_ranges_for(product_ids: &[u64], branch_id: Option<u64>) -> laravel::Result<BTreeMap<u64, CostRange>> {
    let ranges = ranges(product_ids, branch_id, "batch_cost").await?;

    Ok(ranges
        .into_iter()
        .map(|(product_id, cost_min, cost_max, lot_count)| {
            let range = CostRange {
                cost_min: php::float(cost_min),
                cost_max: php::float(cost_max),
                lot_count,
            };
            (product_id, range)
        })
        .collect())
}

/// Sets stock of a lot aside, such as for a pending order.
pub async fn reserve(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Available, -quantity).await?;
    add(batch, Quantity::Reserved, quantity).await
}

/// Gives reserved stock back, such as when an order is cancelled.
pub async fn release(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Reserved, -quantity).await?;
    add(batch, Quantity::Available, quantity).await
}

/// Takes stock out of a lot for good.
pub async fn consume(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    normalize_pool_cost(batch).await?;
    add(batch, Quantity::Available, -quantity).await
}

/// Takes a cancelled receipt's stock out of its lot, and what it cost (`receipt_total`) out of the
/// pool's average.
pub async fn reverse_receipt(batch: &mut StockBatch, quantity: f64, receipt_total: Option<f64>) -> laravel::Result<()> {
    let mut lots = pool(batch).await?;
    let available = lots.iter().find(|lot| lot.id == batch.id).map_or(0.0, available);
    if available + 0.00001 < quantity {
        return Err(exceptions::runtime(
            "This receipt cannot be deleted because some of its stock has already left the lot. Reverse those stock \
             changes first.",
        ));
    }
    if product_is_batch_tracked(batch.product_id).await? || !cost_tracking::enabled().await? {
        return consume(batch, quantity).await;
    }

    let held: f64 = lots.iter().map(self::available).sum();
    let unit_cost = unit_cost(batch).await?;
    let remaining = held - quantity;
    let value = unit_cost.zip(receipt_total).map(|(cost, total)| held * cost - total);
    if value.is_some_and(|value| value < -0.01 || (remaining < 0.00001 && value.abs() > 0.01)) {
        return Err(exceptions::runtime(
            "This receipt cannot be deleted because its cost has already been used by later stock changes. Reverse \
             those changes first.",
        ));
    }

    consume(batch, quantity).await?;
    if remaining > 0.00001 {
        let average = value
            .map(|value| php::round(value.max(0.0) / remaining, 6))
            .map(cost)
            .transpose()?;
        // `consume` has just changed the cost of these lots in the database. PHP compares with the
        // costs it read before that, and so does this.
        for lot in &mut lots {
            update!(lot {
                batch_cost: average.clone()
            })
            .await?;
        }
    }

    Ok(())
}

/// Puts stock back that left a lot in a sale.
pub async fn restock(batch: &mut StockBatch, quantity: f64, original_unit_cost: Option<f64>) -> laravel::Result<()> {
    if !product_is_batch_tracked(batch.product_id).await? {
        blend_receipt_cost(batch, quantity, original_unit_cost).await?;
    }

    add(batch, Quantity::Available, quantity).await
}

/// Adds new stock to a lot at its current price, without a receipt. Only test and demo tools do.
pub async fn receive_more(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Received, quantity).await?;
    add(batch, Quantity::Available, quantity).await
}

/// Counts a returned unit as damaged. It left the available stock when it was sold.
pub async fn mark_damaged_return(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Damaged, quantity).await
}

/// Undoes [`mark_damaged_return`] when the return is deleted.
pub async fn reverse_damaged_return(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Damaged, -quantity).await
}

/// The lot at another branch that a transfer of this lot goes into: the same receipt line, expiry
/// date, price and status. For a product without batch tracking it's the branch's pool.
pub async fn find_counterpart(batch: &StockBatch, branch_id: u64) -> laravel::Result<Option<StockBatch>> {
    if !product_is_batch_tracked(batch.product_id).await? {
        return unified_batch_for(batch.product_id, branch_id).await;
    }

    StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.eq(batch.product_id))
        .filter(StockBatch::grn_item_id.eq(batch.grn_item_id))
        .filter(StockBatch::expiry_date.eq(batch.expiry_date))
        .filter(StockBatch::sale_price.eq(batch.sale_price.clone()))
        .filter(StockBatch::status_id.eq(batch.status_id))
        .first()
        .await
}

/// Fails unless a lot has the units that a transfer takes out of it.
pub fn check_transfer(batch: &StockBatch, quantity: f64) -> laravel::Result<()> {
    if quantity <= available(batch) + 0.0001 {
        return Ok(());
    }

    Err(exceptions::invalid_argument(format!(
        "Cannot transfer {}: only {} available in batch {}.",
        php::float_to_string(quantity),
        batch.available_quantity.with_scale(4),
        batch.internal_batch_number,
    )))
}

/// `$batch->increment('available_quantity', $quantity)`: units that never really left.
pub async fn put_back(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Available, quantity).await
}

/// Moves part of a lot to another branch, into the matching lot there or a new one, and returns
/// that lot.
pub async fn transfer_portion(batch: &mut StockBatch, quantity: f64, to_branch_id: u64) -> laravel::Result<StockBatch> {
    check_transfer(batch, quantity)?;
    normalize_pool_cost(batch).await?;
    batch.refresh().await?;
    add(batch, Quantity::Available, -quantity).await?;

    if !product_is_batch_tracked(batch.product_id).await?
        && let Some(mut destination) = unified_batch_for(batch.product_id, to_branch_id).await?
    {
        let unit_cost = batch.batch_cost.clone().map(php::float);
        blend_receipt_cost(&mut destination, quantity, unit_cost).await?;
        add(&mut destination, Quantity::Available, quantity).await?;

        return fresh(&destination).await;
    }

    if let Some(mut destination) = find_counterpart(batch, to_branch_id).await? {
        add(&mut destination, Quantity::Available, quantity).await?;

        return fresh(&destination).await;
    }

    let moved = units(quantity)?;
    let number = document_number_service::next("batch").await?;
    create!(StockBatch {
        branch_id: to_branch_id,
        product_id: batch.product_id,
        internal_batch_number: number,
        manufacture_date: batch.manufacture_date,
        expiry_date: batch.expiry_date,
        received_quantity: moved.clone(),
        available_quantity: moved,
        reserved_quantity: Decimal::from(0),
        damaged_quantity: Decimal::from(0),
        batch_cost: batch.batch_cost.clone(),
        sale_price: batch.sale_price.clone(),
        discount_limit_price: batch.discount_limit_price.clone(),
        min_sale_price: batch.min_sale_price.clone(),
        grn_item_id: batch.grn_item_id,
        grn_id: batch.grn_id,
        status_id: batch.status_id,
        notes: format!("Transferred from batch {}.", batch.internal_batch_number),
        created_by: context::current().user_id(),
    })
    .await
}

/// Sets a lot's available quantity after a stock count, and returns the difference, which the
/// caller must also record as a stock movement.
pub async fn adjust(batch: &mut StockBatch, new_available_quantity: f64) -> laravel::Result<f64> {
    normalize_pool_cost(batch).await?;
    let difference = new_available_quantity - available(batch);
    update!(batch {
        available_quantity: units(new_available_quantity)?,
        updated_by: context::current().user_id(),
    })
    .await?;

    Ok(difference)
}

/// Moves stock of a lot from available to damaged.
pub async fn mark_damaged(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    normalize_pool_cost(batch).await?;
    add(batch, Quantity::Available, -quantity).await?;
    add(batch, Quantity::Damaged, quantity).await
}

/// Undoes [`mark_damaged`] when the damage entry is deleted.
pub async fn reverse_damage(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    add(batch, Quantity::Damaged, -quantity).await?;
    add(batch, Quantity::Available, quantity).await
}

pub async fn mark_expired(batch: &mut StockBatch) -> laravel::Result<()> {
    let status_id = status_id(Status::BATCH_EXPIRED).await?;

    set_status(batch, status_id).await
}

/// Recalls a lot, and adds the reason to its notes.
pub async fn recall(batch: &mut StockBatch, reason: &str) -> laravel::Result<()> {
    let status_id = status_id(Status::BATCH_RECALLED).await?;
    let notes = with_note(batch, &format!("[RECALL] {reason}"));
    update!(batch {
        status_id,
        notes,
        updated_by: context::current().user_id(),
    })
    .await
}

/// Parks a lot: it keeps its stock, which stays in `branch_stock`, but no list offers it.
pub async fn deactivate(batch: &mut StockBatch, reason: Option<&str>) -> laravel::Result<()> {
    let status_id = status_id(Status::BATCH_INACTIVE).await?;
    let notes = if php::empty(reason) {
        batch.notes.clone()
    } else {
        Some(with_note(
            batch,
            &format!("[DEACTIVATED] {}", reason.unwrap_or_default()),
        ))
    };
    update!(batch {
        status_id,
        notes,
        updated_by: context::current().user_id(),
    })
    .await
}

/// Puts a parked lot back into use. A lot that expired meanwhile becomes expired, because the
/// nightly [`flag_expired_batches`] has already passed it by.
pub async fn reactivate(batch: &mut StockBatch) -> laravel::Result<()> {
    let expired = batch.expiry_date.is_some_and(|date| date < clock::today());
    let status_id = status_id(if expired {
        Status::BATCH_EXPIRED
    } else {
        Status::BATCH_ACTIVE
    })
    .await?;

    set_status(batch, status_id).await
}

/// Marks every active lot whose expiry date has passed as expired, and returns how many.
pub async fn flag_expired_batches() -> laravel::Result<i64> {
    let (Some(expired), Some(active)) = (
        status_id(Status::BATCH_EXPIRED).await?,
        status_id(Status::BATCH_ACTIVE).await?,
    ) else {
        return Ok(0);
    };

    let flagged = StockBatch::scoped()
        .await?
        .filter(StockBatch::status_id.eq(active))
        .filter(StockBatch::expiry_date.is_not_null())
        .filter(StockBatch::expiry_date.lt(clock::today()))
        .update_values(stamps::touch(values! { status_id: expired, updated_by: None::<u64> }))
        .await?;

    Ok(flagged as i64)
}

/// Compares the lots with `branch_stock`, per branch and product. The lots are the truth; the
/// branch's quantity is a counter that can drift.
///
/// `fix` sets the counter to the sum of the lots. Stock without any lot gets an opening lot without
/// a price, which can't be sold until a receipt prices it.
pub async fn reconcile_quantities(fix: bool) -> laravel::Result<Reconciliation> {
    let on_hand: Vec<(u64, u64, Decimal)> = BranchStock::everywhere()
        .await?
        .filter(BranchStock::quantity.ne(Decimal::from(0)))
        .select_column(BranchStock::branch_id)
        .add_select(["product_id", "quantity"])
        .get()
        .await?;
    // A parked lot counts too: its units are still on the shelf and in `branch_stock`.
    let cover: Vec<(u64, u64, Decimal)> = StockBatch::scoped()
        .await?
        .filter(StockBatch::available_quantity.ne(Decimal::from(0)))
        .filter(StockBatch::with_status([Status::BATCH_ACTIVE, Status::BATCH_INACTIVE]).await?)
        .select_column(StockBatch::branch_id)
        .add_select(["product_id"])
        .add_select([col("available_quantity").sum().alias("cover")])
        .group_by(["branch_id", "product_id"])
        .get()
        .await?;

    // In PHP's order: products with lots first, then those with only a counter.
    let mut keys: Vec<(u64, u64)> = Vec::new();
    let mut quantities: BTreeMap<(u64, u64), (f64, f64)> = BTreeMap::new();
    for (branch_id, product_id, cover) in cover {
        keys.push((branch_id, product_id));
        quantities.entry((branch_id, product_id)).or_default().0 = php::float(cover);
    }
    for (branch_id, product_id, quantity) in on_hand {
        let key = (branch_id, product_id);
        if !quantities.contains_key(&key) {
            keys.push(key);
        }
        quantities.entry(key).or_default().1 = php::float(quantity);
    }

    let mut product_ids: Vec<u64> = keys.iter().map(|(_, product_id)| *product_id).collect();
    product_ids.sort_unstable();
    product_ids.dedup();
    let names: BTreeMap<u64, String> = Product::scoped()
        .await?
        .filter(Product::id.is_in(product_ids))
        .get()
        .await?
        .into_iter()
        .map(|product| (product.id, product.name))
        .collect();

    let mut drift = Vec::new();
    for (branch_id, product_id) in keys {
        let (lot_cover, on_hand) = quantities[&(branch_id, product_id)];
        if (on_hand - lot_cover).abs() <= RECONCILE_EPSILON {
            continue;
        }
        drift.push(Drift {
            branch_id,
            product_id,
            product: names
                .get(&product_id)
                .cloned()
                .unwrap_or_else(|| format!("Product#{product_id}")),
            on_hand,
            lot_cover,
            drift: lot_cover - on_hand,
        });
    }
    if !fix {
        return Ok(Reconciliation { drift, fixed: 0 });
    }

    let mut fixed = 0;
    for row in &drift {
        if row.lot_cover > 0.0 {
            let quantity = units(row.lot_cover)?;
            let stock = BranchStock::everywhere()
                .await?
                .filter(BranchStock::branch_id.eq(row.branch_id))
                .filter(BranchStock::product_id.eq(row.product_id))
                .first()
                .await?;
            match stock {
                Some(mut stock) => update!(stock { quantity }).await?,
                None => {
                    create!(BranchStock {
                        branch_id: row.branch_id,
                        product_id: row.product_id,
                        quantity,
                    })
                    .await?;
                }
            }
            fixed += 1;
        } else if row.on_hand > 0.0 {
            create_opening_lot(row.branch_id, row.product_id, row.on_hand).await?;
            fixed += 1;
        }
    }

    Ok(Reconciliation { drift, fixed })
}

/// Whether a product keeps its lots apart. A deleted product doesn't.
pub async fn product_is_batch_tracked(product_id: u64) -> laravel::Result<bool> {
    match Product::scoped().await?.find(product_id).await? {
        Some(product) => product.tracks_batches().await,
        None => Ok(false),
    }
}

/// `$product->is_batch_tracked`, which reads the tenant's fixed tracking over the product's own.
/// The newest active lot of a product at a branch, which stands for its pool. Only for products
/// without batch tracking.
pub async fn unified_batch_for(product_id: u64, branch_id: u64) -> laravel::Result<Option<StockBatch>> {
    StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?)
        .order_by(StockBatch::created_at.desc())
        .order_by(StockBatch::id.desc())
        .first()
        .await
}

/// Receives a GRN line of a product without batch tracking: into the branch's lot, or a new one.
/// The cost becomes the average by quantity, and the newest receipt sets the selling price.
pub async fn upsert_unified_from_grn(data: &BatchData) -> laravel::Result<StockBatch> {
    let existing = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(data.product_id))
        .filter(StockBatch::branch_id.eq(data.branch_id))
        .filter(StockBatch::active().await?)
        .lock_for_update()
        .first()
        .await?;

    // PHP looks at the cost setting here too: with it off, every receipt gets a lot of its own.
    if let Some(mut lot) = existing
        && cost_tracking::enabled().await?
    {
        blend_receipt_cost(&mut lot, data.received_quantity, data.batch_cost).await?;
        add(&mut lot, Quantity::Received, data.received_quantity).await?;
        add(&mut lot, Quantity::Available, data.received_quantity).await?;
        // A price brings its own limit and minimum, even none at all.
        let (sale_price, discount_limit_price, min_sale_price) = match data.sale_price {
            Some(sale_price) => (
                Some(price(sale_price)?),
                data.discount_limit_price.map(price).transpose()?,
                data.min_sale_price.map(price).transpose()?,
            ),
            None => (
                lot.sale_price.clone(),
                lot.discount_limit_price.clone(),
                lot.min_sale_price.clone(),
            ),
        };
        update!(lot {
            sale_price,
            discount_limit_price,
            min_sale_price,
            updated_by: context::current().user_id(),
        })
        .await?;

        return fresh(&lot).await;
    }

    receive(data, None, None, Some("Unified pool — non-batch product")).await
}

/// Changes the selling price of the pool's lots that the user can see, and returns how many. The
/// next receipt sets the price again. Batch-tracked products are priced per receipt instead.
pub async fn set_unified_sale_price(product: &Product, sale_price: f64) -> laravel::Result<i64> {
    check_unified_price(product, sale_price).await?;
    let mut lots = StockBatch::scoped()
        .await?
        .filter(StockBatch::product_id.eq(product.id))
        .filter(StockBatch::active().await?)
        .get()
        .await?;
    for lot in &mut lots {
        update!(lot {
            sale_price: price(sale_price)?,
            updated_by: context::current().user_id(),
        })
        .await?;
    }

    Ok(lots.len() as i64)
}

/// Changes the selling price of one branch's pool, whichever branch the user works in. Returns
/// false when the price is already the same or nothing was ever received there.
pub async fn set_unified_sale_price_for_branch(
    product: &Product,
    branch_id: u64,
    sale_price: f64,
) -> laravel::Result<bool> {
    check_unified_price(product, sale_price).await?;
    let Some(mut lot) = unified_batch_for(product.id, branch_id).await? else {
        return Ok(false);
    };
    if lot
        .sale_price
        .clone()
        .is_some_and(|current| (php::float(current) - sale_price).abs() < 0.005)
    {
        return Ok(false);
    }
    update!(lot {
        sale_price: price(sale_price)?,
        updated_by: context::current().user_id(),
    })
    .await?;

    Ok(true)
}

/// [`consume`] for the pool of a branch. PHP doesn't even out the pool's cost here.
pub async fn consume_unified(product_id: u64, branch_id: u64, quantity: f64) -> laravel::Result<Option<StockBatch>> {
    restock_unified(product_id, branch_id, -quantity).await
}

/// Puts stock back into the pool of a branch, for a return or a reversed adjustment.
pub async fn restock_unified(product_id: u64, branch_id: u64, quantity: f64) -> laravel::Result<Option<StockBatch>> {
    let mut lot = unified_batch_for(product_id, branch_id).await?;
    if let Some(lot) = &mut lot {
        add(lot, Quantity::Available, quantity).await?;
    }

    Ok(lot)
}

// ---- private ----

fn available(lot: &StockBatch) -> f64 {
    php::float(lot.available_quantity.clone())
}

/// `$batch->fresh()`.
async fn fresh(batch: &StockBatch) -> laravel::Result<StockBatch> {
    batch
        .fresh()
        .await?
        .ok_or_else(|| laravel::Error::msg(format!("the lot {} was deleted meanwhile", batch.id)))
}

/// `$batch->increment($column, $amount)`. The database adds, because another till may have changed
/// the row since it was read. PHP stamps `updated_at` here, but not `updated_by`.
async fn add(batch: &mut StockBatch, quantity: Quantity, amount: f64) -> laravel::Result<()> {
    let (column, held) = match quantity {
        Quantity::Received => ("received_quantity", &mut batch.received_quantity),
        Quantity::Available => ("available_quantity", &mut batch.available_quantity),
        Quantity::Reserved => ("reserved_quantity", &mut batch.reserved_quantity),
        Quantity::Damaged => ("damaged_quantity", &mut batch.damaged_quantity),
    };
    *held = units(php::float(held.clone()) + amount)?;
    let sum = col(column) + php::decimal(amount)?;
    shared::table("stock_batches")
        .filter(col("id").eq(batch.id))
        .update(stamps::touch(values! {}.set(column, sum)))
        .await?;

    Ok(())
}

async fn status_id(code: &str) -> laravel::Result<Option<u64>> {
    Status::id_of(Status::CTX_STOCK_BATCH, code).await
}

async fn set_status(batch: &mut StockBatch, status_id: Option<u64>) -> laravel::Result<()> {
    update!(batch {
        status_id,
        updated_by: context::current().user_id(),
    })
    .await
}

/// `trim(($batch->notes ?? '')."\n$note")`.
fn with_note(batch: &StockBatch, note: &str) -> String {
    let notes = format!("{}\n{note}", batch.notes.as_deref().unwrap_or_default());

    notes.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']).to_owned()
}

/// Splits a quantity over lots in their order, until `enough` or less is left.
fn split(lots: Vec<StockBatch>, quantity: f64, enough: f64) -> Vec<Allocation> {
    let mut remaining = quantity;
    let mut allocations = Vec::new();
    for batch in lots {
        if remaining <= enough {
            break;
        }
        let take = available(&batch).min(remaining);
        if take > 0.0 {
            allocations.push(Allocation {
                batch_id: batch.id,
                batch,
                quantity: take,
            });
            remaining -= take;
        }
    }

    allocations
}

/// Whether a product sells the lot that expires first. The caller passes the flag when it has the
/// product at hand.
async fn sells_by_expiry(product_id: u64, expiry_tracked: Option<bool>) -> laravel::Result<bool> {
    if let Some(expiry_tracked) = expiry_tracked {
        return Ok(expiry_tracked);
    }

    match Product::scoped().await?.find(product_id).await? {
        Some(product) => product.tracks_expiry().await,
        None => Ok(false),
    }
}

/// The branch comes from the caller, who has checked it, and may be another one than the user's.
async fn sellable(
    product_id: u64,
    branch_id: u64,
    expiry_tracked: Option<bool>,
    include_empty: bool,
) -> laravel::Result<Builder<StockBatch>> {
    let mut lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?);
    if !include_empty {
        lots = lots.filter(StockBatch::available_quantity.gt(Decimal::from(0)));
    }
    let lots = lots.filter(StockBatch::sale_price.is_not_null());

    Ok(StockBatch::sell_order(
        lots,
        sells_by_expiry(product_id, expiry_tracked).await?,
    ))
}

/// The product, lowest and highest value of a column, and number of lots.
async fn ranges(
    product_ids: &[u64],
    branch_id: Option<u64>,
    column: &'static str,
) -> laravel::Result<Vec<(u64, Decimal, Decimal, i64)>> {
    if product_ids.is_empty() {
        return Ok(Vec::new());
    }
    let lots = match branch_id {
        Some(branch_id) => StockBatch::everywhere()
            .await?
            .filter(StockBatch::branch_id.eq(branch_id)),
        None => StockBatch::scoped().await?,
    };

    lots.filter(StockBatch::product_id.is_in(product_ids.to_vec()))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .filter(col(column).is_not_null())
        .select_column(StockBatch::product_id)
        .add_select([
            col(column).min().alias("lowest"),
            col(column).max().alias("highest"),
            col("*").count().alias("lot_count"),
        ])
        .group_by(["product_id"])
        .get()
        .await
}

/// The lots with stock that share a lot's branch and product, locked.
async fn pool(batch: &StockBatch) -> laravel::Result<Vec<StockBatch>> {
    StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(batch.branch_id))
        .filter(StockBatch::product_id.eq(batch.product_id))
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .lock_for_update()
        .get()
        .await
}

/// Stock leaves a pool at the pool's average cost, so every lot gets that cost first.
async fn normalize_pool_cost(batch: &mut StockBatch) -> laravel::Result<()> {
    if product_is_batch_tracked(batch.product_id).await? || !cost_tracking::enabled().await? {
        return Ok(());
    }
    let average = unit_cost(batch).await?.map(cost).transpose()?;
    for mut lot in pool(batch).await? {
        update!(lot {
            batch_cost: average.clone()
        })
        .await?;
    }

    batch.refresh().await
}

/// Averages the cost of arriving stock into a lot, by quantity. An unknown cost makes the average
/// unknown.
async fn blend_receipt_cost(batch: &mut StockBatch, quantity: f64, unit_cost: Option<f64>) -> laravel::Result<()> {
    let now = fresh(batch).await?;
    let held = available(&now).max(0.0);
    let old_cost = now.batch_cost.map(php::float);
    let average = match unit_cost {
        Some(unit_cost) if held <= 0.0 || old_cost.is_some() => {
            Some((held * old_cost.unwrap_or(0.0) + quantity * unit_cost) / (held + quantity).max(0.000001))
        }
        _ => None,
    };

    update!(batch {
        batch_cost: average.map(cost).transpose()?
    })
    .await
}

async fn check_unified_price(product: &Product, sale_price: f64) -> laravel::Result<()> {
    if product.tracks_batches().await? {
        return Err(exceptions::invalid_argument(format!(
            "Product {} is batch-tracked: its lots are priced per receipt on the GRN, not product-wide.",
            product.name
        )));
    }
    if sale_price <= 0.0 {
        return Err(exceptions::invalid_argument(
            "A selling price must be greater than zero — an unpriced lot is unsellable.",
        ));
    }

    Ok(())
}

/// Creates the lot of a receipt.
async fn receive(
    data: &BatchData,
    manufacture_date: Option<Date>,
    expiry_date: Option<Date>,
    notes: Option<&str>,
) -> laravel::Result<StockBatch> {
    let status_id = status_id(Status::BATCH_ACTIVE).await?;
    let received = units(data.received_quantity)?;
    let number = document_number_service::next("batch").await?;

    create!(StockBatch {
        branch_id: data.branch_id,
        product_id: data.product_id,
        internal_batch_number: number,
        manufacture_date,
        expiry_date,
        received_quantity: received.clone(),
        available_quantity: received,
        reserved_quantity: Decimal::from(0),
        damaged_quantity: Decimal::from(0),
        batch_cost: data.batch_cost.map(cost).transpose()?,
        sale_price: data.sale_price.map(price).transpose()?,
        discount_limit_price: data.discount_limit_price.map(price).transpose()?,
        min_sale_price: data.min_sale_price.map(price).transpose()?,
        grn_item_id: data.grn_item_id,
        grn_id: data.grn_id,
        status_id,
        notes: notes.map(str::to_owned),
        created_by: context::current().user_id(),
    })
    .await
}

/// A lot for stock that is on the books without one. It has no price on purpose.
async fn create_opening_lot(branch_id: u64, product_id: u64, quantity: f64) -> laravel::Result<()> {
    let status_id = status_id(Status::BATCH_ACTIVE).await?;
    let mut number = document_number_service::next("batch").await?;
    while StockBatch::scoped()
        .await?
        .filter(StockBatch::internal_batch_number.eq(&number))
        .exists()
        .await?
    {
        number = document_number_service::next("batch").await?;
    }
    let received = units(quantity)?;
    create!(StockBatch {
        branch_id,
        product_id,
        internal_batch_number: number,
        received_quantity: received.clone(),
        available_quantity: received,
        reserved_quantity: Decimal::from(0),
        damaged_quantity: Decimal::from(0),
        sale_price: None,
        batch_cost: None,
        status_id,
        notes: "Opening balance — reconciled by batches:reconcile (no lot on file)",
    })
    .await?;

    Ok(())
}
