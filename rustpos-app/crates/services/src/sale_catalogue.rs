//! `App\Services\Concerns\ReadsSaleCatalogue` and `App\Services\LegacyInvoiceCatalogue`: what the
//! keyboard editors of quotations and legacy invoices ask while someone types: every active product
//! to search and scan in the browser, the price and stock of the ones they picked, and a code that
//! the browser couldn't match.
//!
//! Also ports `App\Services\LegacyInvoiceCatalogue`.

use std::collections::{BTreeMap, HashSet};

use laravel::model::Relation;
use laravel::numeric::Decimal;
use serde::Serialize;
use serde_json::{Value, json};

use crate::models::catalog::{Product, ProductUnit};
use crate::models::inventory::StockBatch;
use crate::models::lookups::UnitOfMeasure;
use crate::models::{Branch, BranchStock};
use crate::support::{php, quantity};
use crate::tenancy::{Scoped, context};
use crate::vat_settings;

const MAX_DETAILS: usize = 500;

/// What is being typed. Whoever may make it may look products up for it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Document {
    Quotation,
    LegacyInvoice,
}

impl Document {
    async fn authorize(self) -> laravel::Result<()> {
        authorize(match self {
            Self::Quotation => "isms_quotations.access",
            Self::LegacyInvoice => "isms_invoices.create",
        })
        .await
    }

    fn inactive_message(self, product: &Product) -> String {
        match self {
            Self::Quotation => format!("{} is switched off and cannot be quoted.", product.name),
            Self::LegacyInvoice => format!("{} is switched off and cannot be put on an invoice.", product.name),
        }
    }
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Entry {
    pub id: u64,
    pub name: String,
    pub sku: Option<String>,
    pub barcode: Option<String>,
    pub unit_label: Option<String>,
    /// The barcodes of its cartons.
    pub codes: Vec<Carton>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Carton {
    pub code: String,
    /// How many base units are in it.
    pub factor: f64,
    pub unit: Option<String>,
}

/// What a line starts from.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Details {
    pub id: u64,
    pub name: String,
    pub sku: String,
    pub barcode: Option<String>,
    pub unit_label: Option<String>,
    pub is_active: bool,
    pub is_serial_tracked: bool,
    /// The newest price at the branch, sold out or not.
    pub price: Option<f64>,
    pub stock: f64,
    pub vat_rate: f64,
}

/// Answers 403 unless the signed-in user of this workspace has the permission.
pub async fn authorize(permission: &str) -> laravel::Result<()> {
    let context = context::current();
    let allowed = match context.web_user() {
        Some(user) => {
            context.tenant_id().is_some()
                && !context.is_central()
                && user.is_active()
                && Some(user.tenant_id) == context.tenant_id()
                && user.has_permission_to(permission).await?
        }
        None => false,
    };

    laravel::abort_unless(allowed, 403)
}

/// The branch, if the user may work in it.
pub async fn accessible_branch(branch_id: u64) -> laravel::Result<Branch> {
    laravel::abort_unless(context::current().can_access_branch(branch_id).await?, 403)?;

    Branch::scoped()
        .await?
        .filter(Branch::is_active.eq(true))
        .find_or_fail(branch_id)
        .await
}

/// Every active product.
pub async fn catalogue(document: Document) -> laravel::Result<Vec<Entry>> {
    document.authorize().await?;
    let units = unit_labels().await?;
    let products: Vec<(u64, String, Option<String>, Option<String>, Option<u64>)> = Product::scoped()
        .await?
        .filter(Product::is_active.eq(true))
        .order_by(Product::name)
        .select_column(Product::id)
        .add_select(["name", "sku", "barcode", "base_unit_id"])
        .get()
        .await?;

    let cartons: Vec<(u64, String, Decimal, u64)> = ProductUnit::scoped()
        .await?
        .filter(ProductUnit::barcode.is_not_null())
        .filter(ProductUnit::conversion_factor.gt(Decimal::from(0)))
        .order_by(ProductUnit::id)
        .select_column(ProductUnit::product_id)
        .add_select(["barcode", "conversion_factor", "unit_id"])
        .get()
        .await?;
    let mut codes: BTreeMap<u64, Vec<Carton>> = BTreeMap::new();
    for (product_id, code, factor, unit_id) in cartons {
        codes.entry(product_id).or_default().push(Carton {
            code,
            factor: php::float(factor),
            unit: units.get(&unit_id).cloned(),
        });
    }

    Ok(products
        .into_iter()
        .map(|(id, name, sku, barcode, base_unit_id)| Entry {
            id,
            name,
            sku,
            barcode,
            unit_label: base_unit_id.and_then(|id| units.get(&id).cloned()),
            codes: codes.remove(&id).unwrap_or_default(),
        })
        .collect())
}

/// The products that were picked, deleted ones included.
pub async fn product_details(document: Document, ids: &[u64], branch_id: Option<u64>) -> laravel::Result<Vec<Details>> {
    document.authorize().await?;
    if let Some(branch_id) = branch_id {
        accessible_branch(branch_id).await?;
    }
    let mut seen = HashSet::new();
    let ids: Vec<u64> = ids
        .iter()
        .copied()
        .filter(|id| *id != 0 && seen.insert(*id))
        .take(MAX_DETAILS)
        .collect();
    if ids.is_empty() {
        return Ok(Vec::new());
    }

    let units = unit_labels().await?;
    let (prices, stock) = match branch_id {
        Some(branch_id) => (prices(&ids, branch_id).await?, stock(&ids, branch_id).await?),
        None => Default::default(),
    };
    let vat_enabled = vat_settings::enabled().await?;

    let mut details = Vec::with_capacity(ids.len());
    for product in Product::with_trashed()
        .await?
        .filter(Product::id.is_in(ids))
        .get()
        .await?
    {
        details.push(Details {
            is_serial_tracked: product.tracks_serials().await?,
            is_active: product.is_active && product.deleted_at.is_none(),
            unit_label: product.base_unit_id.and_then(|id| units.get(&id).cloned()),
            price: prices.get(&product.id).copied(),
            stock: stock.get(&product.id).copied().unwrap_or(0.0),
            vat_rate: if vat_enabled { php::float(product.vat_rate) } else { 0.0 },
            id: product.id,
            name: product.name,
            sku: product.sku,
            barcode: product.barcode,
        });
    }

    Ok(details)
}

/// The newest price of each product at a branch.
async fn prices(ids: &[u64], branch_id: u64) -> laravel::Result<BTreeMap<u64, f64>> {
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.is_in(ids.to_vec()))
        .filter(StockBatch::sale_price.is_not_null())
        .order_by(StockBatch::created_at.desc())
        .order_by(StockBatch::id.desc())
        .select_column(StockBatch::product_id)
        .add_select(["sale_price"])
        .get::<(u64, Decimal)>()
        .await?;

    let mut prices = BTreeMap::new();
    for (product_id, price) in lots {
        prices.entry(product_id).or_insert_with(|| php::float(price));
    }

    Ok(prices)
}

async fn stock(ids: &[u64], branch_id: u64) -> laravel::Result<BTreeMap<u64, f64>> {
    let stock = BranchStock::everywhere()
        .await?
        .filter(BranchStock::branch_id.eq(branch_id))
        .filter(BranchStock::product_id.is_in(ids.to_vec()))
        .get()
        .await?;

    Ok(stock
        .into_iter()
        .map(|row| (row.product_id, php::float(row.quantity)))
        .collect())
}

/// One code that was scanned or typed: a product's barcode, else its SKU, else the barcode of a
/// carton, which brings the number of units in it.
///
/// The browser gets `ok`, with a `message` when it's false, and otherwise with `product_id`,
/// `quantity` and `unit`.
pub async fn scan(document: Document, code: &str) -> laravel::Result<Value> {
    document.authorize().await?;
    let code: String = php::trim(code).chars().take(100).collect();
    if code.is_empty() {
        return Ok(not_found("Scan or type a barcode."));
    }

    let mut product = Product::scoped()
        .await?
        .filter(Product::barcode.eq(&code))
        .first()
        .await?;
    if product.is_none() {
        product = Product::scoped().await?.filter(Product::sku.eq(&code)).first().await?;
    }
    let mut quantity = 1.0;
    let mut unit = None;
    if product.is_none() {
        let carton = ProductUnit::scoped()
            .await?
            .with(ProductUnit::unit)
            .filter(ProductUnit::barcode.eq(&code))
            .filter(ProductUnit::product.exists_where(Product::visible().await?))
            .first()
            .await?;
        if let Some(carton) = carton
            && php::float(carton.conversion_factor.clone()) > 0.0
        {
            product = Product::scoped().await?.find(carton.product_id).await?;
            quantity = php::float(carton.conversion_factor.clone());
            unit = carton.unit.as_ref().map(|unit| unit.name.clone());
        }
    }

    Ok(match product {
        None => not_found(format!("No product has the barcode or code \"{code}\".")),
        Some(product) if !product.is_active => not_found(document.inactive_message(&product)),
        Some(product) => json!({ "ok": true, "product_id": product.id, "quantity": quantity, "unit": unit }),
    })
}

fn not_found(message: impl Into<String>) -> Value {
    json!({ "ok": false, "message": message.into() })
}

/// The label of each unit of measure, by its id.
pub async fn unit_labels() -> laravel::Result<BTreeMap<u64, String>> {
    let units = UnitOfMeasure::scoped().await?.get().await?;

    Ok(units
        .iter()
        .filter_map(|unit| Some((unit.id, quantity::unit_label(Some(unit))?.to_owned())))
        .collect())
}
