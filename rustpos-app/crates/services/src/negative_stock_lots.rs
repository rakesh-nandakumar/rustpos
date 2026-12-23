//! `App\Services\NegativeStockLots`: lots for products that never had one at a branch, so that a
//! workspace which sells into negative stock can sell them too.
//!
//! The lot, not the product, owns the selling price. A product that nobody received at the branch
//! has no lot, so its price comes from the item master: the Selling Price that was saved last in
//! its supplier prices, or else the product's own. The first sale opens an empty lot at that price
//! and takes it below zero. The cost isn't known until the goods are received.
//!
//! A product with any lot at the branch, even one that can't be sold, never gets a second one here.

use std::collections::{BTreeMap, HashSet};

use data::models::catalog::{Product, ProductSupplier};
use data::models::inventory::StockBatch;
use data::models::lookups::Status;
use data::services::supplier_pricing;
use data::support::{php, shared};
use data::tenancy::Scoped;
use laravel::db;
use laravel::numeric::Decimal;
use serde::Serialize;

use crate::batch_service::{self, BatchData};
use crate::stock_columns::price;

const CHUNK: usize = 1000;

/// What a product would sell at without a lot.
#[derive(Clone, Copy, Debug, PartialEq, Serialize)]
pub struct MasterPrice {
    pub sale_price: f64,
    /// The Cashier Discount Limit that the product's Max. Cashier Discount leaves.
    pub discount_limit_price: Option<f64>,
}

/// A product's Selling Price, Max. Cashier Discount and the discount's type.
type PriceRow = (u64, Option<Decimal>, Option<Decimal>, Option<String>);

/// Those of the products that have no lot of any kind at the branch.
pub async fn products_without_lots(product_ids: &[u64], branch_id: u64) -> laravel::Result<Vec<u64>> {
    let product_ids = unique(product_ids);
    if product_ids.is_empty() {
        return Ok(Vec::new());
    }

    // The till asks about its whole catalogue at once, which is too long for one IN list.
    let mut lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id));
    if product_ids.len() <= CHUNK {
        lots = lots.filter(StockBatch::product_id.is_in(product_ids.iter().copied()));
    }
    let stocked: Vec<u64> = lots.distinct().pluck(StockBatch::product_id).await?;
    let stocked: HashSet<u64> = stocked.into_iter().collect();

    Ok(product_ids.into_iter().filter(|id| !stocked.contains(id)).collect())
}

/// The price each product would sell at without a lot, by product id. A product without a Selling
/// Price above zero is left out.
pub async fn prices(product_ids: &[u64]) -> laravel::Result<BTreeMap<u64, MasterPrice>> {
    let mut prices = BTreeMap::new();

    for chunk in unique(product_ids).chunks(CHUNK) {
        // MySQL sorts NULL last here. PostgreSQL would sort it first.
        let mut rows: Vec<PriceRow> = ProductSupplier::scoped()
            .await?
            .filter(ProductSupplier::product_id.is_in(chunk.iter().copied()))
            .filter(ProductSupplier::sale_price.is_not_null())
            .filter(ProductSupplier::sale_price.gt(Decimal::from(0)))
            .order_by(db::raw!("CASE WHEN updated_at IS NULL THEN 1 ELSE 0 END"))
            .order_by(ProductSupplier::updated_at.desc())
            .order_by(ProductSupplier::id.desc())
            .select_column(ProductSupplier::product_id)
            .add_select(["sale_price", "max_discount", "max_discount_type"])
            .get()
            .await?;

        let priced: HashSet<u64> = rows.iter().map(|row| row.0).collect();
        let unpriced: Vec<u64> = chunk.iter().copied().filter(|id| !priced.contains(id)).collect();
        if !unpriced.is_empty() {
            let own: Vec<PriceRow> = Product::scoped()
                .await?
                .filter(Product::id.is_in(unpriced))
                .filter(Product::default_selling_price.gt(Decimal::from(0)))
                .select_column(Product::id)
                .add_select(["default_selling_price", "max_discount", "max_discount_type"])
                .get()
                .await?;
            rows.extend(own);
        }

        for (product_id, sale_price, max_discount, max_discount_type) in rows {
            prices.entry(product_id).or_insert_with(|| {
                let sale_price = php::round(sale_price.map_or(0.0, php::float), 2);
                let discount_type = max_discount_type.as_deref().filter(|kind| !php::empty(Some(kind)));

                MasterPrice {
                    sale_price,
                    discount_limit_price: supplier_pricing::cashier_limit(
                        Some(sale_price),
                        max_discount.map(php::float),
                        discount_type.or(Some("fixed")),
                    ),
                }
            });
        }
    }

    Ok(prices)
}

/// The lot that a negative-stock sale takes from when the product has no lot that can be sold.
///
/// A lot that the product already has at the branch comes first, and the caller judges whether it
/// can be sold. Otherwise it's a lot priced from the item master: saved with `open`, inside the
/// sale's transaction, or else a draft with id 0 for a quote that must not change anything. `None`
/// when the product has no Selling Price either.
///
/// `fallback_price` opens the lot when there is no Selling Price: the price a quotation agreed.
pub async fn lot_for(
    product_id: u64,
    branch_id: u64,
    open: bool,
    fallback_price: Option<f64>,
) -> laravel::Result<Option<StockBatch>> {
    if !open {
        return match existing_lot(product_id, branch_id, false).await? {
            Some(lot) => Ok(Some(lot)),
            None => draft(product_id, branch_id, fallback_price).await,
        };
    }

    shared::transaction(async |_| {
        // Two tills may sell the same product at once, and must not open two lots for it. Both are
        // sure to find the product, so that is the row they lock.
        Product::scoped()
            .await?
            .filter(Product::id.eq(product_id))
            .lock_for_update()
            .first()
            .await?;

        if let Some(existing) = existing_lot(product_id, branch_id, true).await? {
            return Ok(Some(existing));
        }
        let Some(draft) = draft(product_id, branch_id, fallback_price).await? else {
            return Ok(None);
        };

        batch_service::create_from_grn(&BatchData {
            branch_id,
            product_id,
            sale_price: draft.sale_price.map(php::float),
            discount_limit_price: draft.discount_limit_price.map(php::float),
            notes: draft.notes,
            ..BatchData::default()
        })
        .await
        .map(Some)
    })
    .await
}

/// An active lot before any other, and then the newest.
async fn existing_lot(product_id: u64, branch_id: u64, lock: bool) -> laravel::Result<Option<StockBatch>> {
    let active_status_id = Status::id_of(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE).await?;
    let mut lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.eq(product_id));
    if lock {
        lots = lots.lock_for_update();
    }

    lots.order_by(db::raw!("CASE WHEN status_id = {active_status_id} THEN 0 ELSE 1 END"))
        .order_by(db::raw!("CASE WHEN created_at IS NULL THEN 1 ELSE 0 END"))
        .order_by(StockBatch::created_at.desc())
        .first()
        .await
}

/// The lot as it would be opened, not saved.
async fn draft(product_id: u64, branch_id: u64, fallback_price: Option<f64>) -> laravel::Result<Option<StockBatch>> {
    let master = prices(&[product_id]).await?.remove(&product_id);
    let (found, notes) = match (master, fallback_price) {
        (Some(master), _) => (
            master,
            "Opened by a sale with no stock on file (negative stock), priced from the item master.",
        ),
        (None, Some(quoted)) if quoted >= 0.0 => (
            MasterPrice {
                sale_price: php::round(quoted, 2),
                discount_limit_price: None,
            },
            "Opened by a quotation sale with no stock or supplier price on file (negative stock), priced at the quoted price.",
        ),
        _ => return Ok(None),
    };

    Ok(Some(StockBatch {
        id: 0,
        tenant_id: 0,
        uuid: String::new(),
        branch_id,
        product_id,
        internal_batch_number: String::new(),
        manufacture_date: None,
        expiry_date: None,
        received_quantity: Decimal::from(0),
        available_quantity: Decimal::from(0),
        reserved_quantity: Decimal::from(0),
        damaged_quantity: Decimal::from(0),
        batch_cost: None,
        sale_price: Some(price(found.sale_price)?),
        grn_item_id: None,
        grn_id: None,
        status_id: Status::id_of(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE).await?,
        notes: Some(notes.to_owned()),
        created_by: None,
        updated_by: None,
        deleted_by: None,
        created_at: None,
        updated_at: None,
        deleted_at: None,
        discount_limit_price: found.discount_limit_price.map(price).transpose()?,
        min_sale_price: None,
        product: Default::default(),
        branch: Default::default(),
        status: Default::default(),
        serials: Default::default(),
        grn: Default::default(),
        grn_item: Default::default(),
        creator: Default::default(),
        updater: Default::default(),
        deleter: Default::default(),
        tenant: Default::default(),
        // The framework's own field: the default connection.
        __connection: Default::default(),
    }))
}

fn unique(ids: &[u64]) -> Vec<u64> {
    let mut seen = HashSet::new();

    ids.iter().copied().filter(|id| seen.insert(*id)).collect()
}
