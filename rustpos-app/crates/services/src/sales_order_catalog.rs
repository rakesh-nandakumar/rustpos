//! `App\Services\SalesOrderCatalog` and `App\Services\SalesOrderCatalogService`: the products that
//! an order can be quoted from, each with its price, stock and lots at one branch.
//!
//! PHP has one class for the order form's grid ([`for_branch`]) and one for the full-screen terminal
//! ([`terminal`]). They differ in what they show for a product without stock: the terminal gives the
//! range over all its lots and moves it to the end.
//!
//! An order may promise goods that aren't in stock. Those have one lot without an id, at the price of
//! the last receipt; [`sales_order_service`](crate::sales_order_service) quotes them itself.
//!
//! Also ports `App\Services\SalesOrderCatalogService`.

use std::cmp::Reverse;
use std::collections::BTreeMap;

use laravel::db::FromRow;
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime};
use serde::Serialize;

use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::inventory::StockBatch;
use crate::models::lookups::UnitOfMeasure;
use crate::product_tracking_settings::{self, TrackedRow, TrackingFlags};
use crate::support::{mixed, php, stored_image};
use crate::tenancy::Scoped;
use crate::vat_settings;

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Card {
    pub id: u64,
    pub name: String,
    pub sku: String,
    pub barcode: Option<String>,
    pub price_min: Option<f64>,
    pub price_max: Option<f64>,
    pub lot_count: usize,
    pub is_batch_tracked: bool,
    /// The one to sell first comes first.
    pub lots: Vec<Lot>,
    pub vat_rate: f64,
    pub image_url: Option<String>,
    pub main_category: Option<String>,
    pub sub_category: Option<String>,
    pub quantity: f64,
    pub base_unit: Option<Unit>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Lot {
    /// `None` when the lot only quotes a price.
    pub id: Option<u64>,
    pub batch: Option<String>,
    pub price: f64,
    pub cost: Option<f64>,
    pub expiry: Option<Date>,
    pub available: f64,
    pub is_quote_only: bool,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Unit {
    pub code: String,
    pub name: String,
    pub is_fractional: bool,
}

#[derive(FromRow)]
struct ProductRow {
    id: u64,
    name: String,
    sku: String,
    barcode: Option<String>,
    image_url: Option<String>,
    vat_rate: Decimal,
    is_batch_tracked: bool,
    is_expiry_tracked: bool,
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    base_unit_id: Option<u64>,
    stock: Option<Decimal>,
}

impl TrackedRow for ProductRow {
    fn track(&mut self, flags: TrackingFlags) {
        self.is_batch_tracked = flags.is_batch_tracked;
        self.is_expiry_tracked = flags.is_expiry_tracked;
    }
}

#[derive(Clone, FromRow)]
struct LotRow {
    id: u64,
    product_id: u64,
    internal_batch_number: String,
    sale_price: Decimal,
    batch_cost: Option<Decimal>,
    expiry_date: Option<Date>,
    available_quantity: Decimal,
    created_at: Option<DateTime>,
}

#[derive(Clone, Copy, PartialEq)]
enum Screen {
    Form,
    Terminal,
}

/// The names that the cards show, by id.
struct Names {
    main_categories: BTreeMap<u64, String>,
    sub_categories: BTreeMap<u64, String>,
    units: BTreeMap<u64, Unit>,
}

/// The catalogue of the order form, which is empty until a branch is chosen.
pub async fn for_branch(branch_id: Option<u64>) -> laravel::Result<Vec<Card>> {
    match branch_id {
        Some(branch_id) => cards(Screen::Form, Some(branch_id), None).await,
        None => Ok(Vec::new()),
    }
}

/// The product with this exact barcode, for a scan that the browser can't match: a product that is
/// newer than the catalogue it holds.
pub async fn find_by_barcode(branch_id: Option<u64>, code: &str) -> laravel::Result<Option<Card>> {
    let code = php::trim(code);
    let Some(branch_id) = branch_id.filter(|_| !code.is_empty()) else {
        return Ok(None);
    };

    Ok(cards(Screen::Form, Some(branch_id), Some(code))
        .await?
        .into_iter()
        .next())
}

/// The catalogue of the full-screen terminal. Without a branch, the products have no prices, and the
/// stock is that of every branch the user can see.
pub async fn terminal(branch_id: Option<u64>) -> laravel::Result<Vec<Card>> {
    let mut cards = cards(Screen::Terminal, branch_id, None).await?;
    let in_stock = |card: &Card| card.lots.iter().any(|lot| !lot.is_quote_only && lot.available > 0.0);
    cards.sort_by_key(|card| !in_stock(card));

    Ok(cards)
}

async fn cards(screen: Screen, branch_id: Option<u64>, barcode: Option<&str>) -> laravel::Result<Vec<Card>> {
    let mut query = Product::scoped().await?.filter(Product::is_active.eq(true));
    if let Some(barcode) = barcode {
        query = query.filter(Product::barcode.eq(barcode));
    }
    let query = query.order_by(Product::name).select_column(Product::id).select([
        "products.id",
        "products.name",
        "products.sku",
        "products.barcode",
        "products.image_url",
        "products.vat_rate",
        "products.is_batch_tracked",
        "products.is_expiry_tracked",
        "products.main_category_id",
        "products.sub_category_id",
        "products.base_unit_id",
    ]);
    let mut products: Vec<ProductRow> = Product::with_stock_for(query, branch_id).await?.get().await?;
    if products.is_empty() {
        return Ok(Vec::new());
    }
    product_tracking_settings::overlay(&mut products).await?;

    let vat_enabled = vat_settings::enabled().await?;
    let names = names(screen).await?;
    let mut lots = match branch_id {
        Some(branch_id) => lots_by_product(&products, branch_id).await?,
        None => BTreeMap::new(),
    };

    let mut cards = Vec::with_capacity(products.len());
    for product in products {
        let lots = lots.remove(&product.id).unwrap_or_default();
        let image_url = stored_image::resolve(product.image_url.as_deref()).await?;
        cards.push(card(screen, product, lots, image_url, vat_enabled, &names));
    }

    Ok(cards)
}

fn card(
    screen: Screen,
    product: ProductRow,
    all_lots: Vec<LotRow>,
    image_url: Option<String>,
    vat_enabled: bool,
    names: &Names,
) -> Card {
    let mut sellable: Vec<LotRow> = all_lots.iter().filter(|lot| available(lot) > 0.0).cloned().collect();
    sort_to_sell(&mut sellable, product.is_batch_tracked, product.is_expiry_tracked);

    let priced = if sellable.is_empty() && screen == Screen::Terminal {
        &all_lots
    } else {
        &sellable
    };
    let lot_count = priced.len();
    let prices = || priced.iter().map(|lot| php::float(lot.sale_price.clone()));
    let mut price_min = prices().reduce(f64::min);
    let mut price_max = prices().reduce(f64::max);

    let mut lots: Vec<Lot> = sellable.iter().map(sellable_lot).collect();
    if lots.is_empty() {
        lots.extend(last_receipt(screen, &all_lots).map(quote_only));
    }
    // Without batch tracking, the lots are only receipts, and the newest one has the price.
    if !product.is_batch_tracked
        && let Some(lot) = lots.first()
    {
        price_min = Some(lot.price);
        price_max = Some(lot.price);
    }

    let name = |names: &BTreeMap<u64, String>, id: Option<u64>| id.and_then(|id| names.get(&id).cloned());

    Card {
        id: product.id,
        name: product.name,
        sku: product.sku,
        barcode: product.barcode,
        price_min,
        price_max,
        lot_count,
        is_batch_tracked: product.is_batch_tracked,
        lots,
        vat_rate: if vat_enabled { php::float(product.vat_rate) } else { 0.0 },
        image_url,
        main_category: name(&names.main_categories, product.main_category_id),
        sub_category: name(&names.sub_categories, product.sub_category_id),
        quantity: product.stock.map_or(0.0, php::float),
        base_unit: product.base_unit_id.and_then(|id| names.units.get(&id).cloned()),
    }
}

/// Puts the lot that an order quotes by itself first. With batch tracking that's the one that
/// expires first, or else the oldest; without it, the newest receipt.
fn sort_to_sell(lots: &mut [LotRow], is_batch_tracked: bool, is_expiry_tracked: bool) {
    if !is_batch_tracked {
        lots.sort_by_key(|lot| Reverse((lot.created_at, lot.id)));
    } else if is_expiry_tracked {
        lots.sort_by_key(|lot| (lot.expiry_date.is_none(), lot.expiry_date, lot.created_at));
    } else {
        lots.sort_by_key(|lot| lot.created_at);
    }
}

/// Of two receipts in the same second, the form takes the first and the terminal the last.
fn last_receipt(screen: Screen, lots: &[LotRow]) -> Option<&LotRow> {
    match screen {
        Screen::Form => lots.iter().min_by_key(|lot| Reverse(lot.created_at)),
        Screen::Terminal => lots.iter().max_by_key(|lot| (lot.created_at, lot.id)),
    }
}

fn sellable_lot(lot: &LotRow) -> Lot {
    Lot {
        id: Some(lot.id),
        batch: Some(lot.internal_batch_number.clone()),
        price: php::float(lot.sale_price.clone()),
        cost: mixed::decimal(&lot.batch_cost),
        expiry: lot.expiry_date,
        available: available(lot),
        is_quote_only: false,
    }
}

fn quote_only(lot: &LotRow) -> Lot {
    Lot {
        id: None,
        batch: None,
        expiry: None,
        available: 0.0,
        is_quote_only: true,
        ..sellable_lot(lot)
    }
}

fn available(lot: &LotRow) -> f64 {
    php::float(lot.available_quantity.clone())
}

async fn lots_by_product(products: &[ProductRow], branch_id: u64) -> laravel::Result<BTreeMap<u64, Vec<LotRow>>> {
    let ids: Vec<u64> = products.iter().map(|product| product.id).collect();
    let rows: Vec<LotRow> = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.is_in(ids))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::sale_price.is_not_null())
        .select_column(StockBatch::id)
        .select([
            "id",
            "product_id",
            "internal_batch_number",
            "sale_price",
            "batch_cost",
            "expiry_date",
            "available_quantity",
            "created_at",
        ])
        .get()
        .await?;

    let mut lots: BTreeMap<u64, Vec<LotRow>> = BTreeMap::new();
    for row in rows {
        lots.entry(row.product_id).or_default().push(row);
    }

    Ok(lots)
}

async fn names(screen: Screen) -> laravel::Result<Names> {
    // The terminal still names a category or unit that was deleted.
    let (main_categories, sub_categories, units) = match screen {
        Screen::Form => (
            MainCategory::scoped().await?,
            SubCategory::scoped().await?,
            UnitOfMeasure::scoped().await?,
        ),
        Screen::Terminal => (
            MainCategory::with_trashed().await?,
            SubCategory::with_trashed().await?,
            UnitOfMeasure::with_trashed().await?,
        ),
    };
    let units = units.get().await?.into_iter().map(|unit| {
        let shown = Unit {
            code: unit.code,
            name: unit.name,
            is_fractional: unit.is_fractional,
        };

        (unit.id, shown)
    });

    Ok(Names {
        main_categories: main_categories
            .get()
            .await?
            .into_iter()
            .map(|row| (row.id, row.name))
            .collect(),
        sub_categories: sub_categories
            .get()
            .await?
            .into_iter()
            .map(|row| (row.id, row.name))
            .collect(),
        units: units.collect(),
    })
}
