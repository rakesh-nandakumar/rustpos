//! `App\Services\SupplierPricing`: the prices of a product from its one supplier.
//!
//! What the supplier charges before any discount (Supplier Price), what we sell it for (Selling
//! Price), and the most a cashier may take off that price on their own (Max. Cashier Discount).
//! They live in `product_suppliers`, in at most one row per product, and are only a starting point:
//! a GRN line is filled in from them and stays editable. Nothing here changes a lot, a price at the
//! till, or a past receipt.

use std::collections::BTreeMap;

use laravel::db::{self, FromRow, col, values};
use laravel::model::{Relation, create, update};
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{audit_log, cost_tracking, price_settings};
use crate::models::catalog::{Product, ProductSupplier};
use crate::models::inventory::{Grn, GrnItem, StockBatch};
use crate::models::lookups::GrnStatus;
use crate::models::purchasing::Supplier;
use crate::support::{json, mixed, php, shared};
use crate::tenancy::{Scoped, stamps};

const MAX_PRICE: f64 = 9_999_999_999.99;

const FIXED: &str = "fixed";
const PERCENTAGE: &str = "percentage";

/// The supplier prices as a form submitted them, in any type.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct SubmittedPrices {
    pub supplier_price: Value,
    pub sale_price: Value,
    pub max_discount: Value,
    pub max_discount_type: Value,
}

/// The product's default prices as a form submitted them, in any type.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct SubmittedDefaults {
    pub default_supplier_price: Value,
    pub default_selling_price: Value,
    pub max_discount: Value,
    pub max_discount_type: Value,
}

/// The supplier prices as the product form holds them.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct SupplierPrices {
    pub supplier_price: Option<f64>,
    pub sale_price: Option<f64>,
    pub max_discount: Option<f64>,
    pub max_discount_type: String,
}

/// The product's default prices as the product form holds them.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct DefaultPrices {
    pub default_supplier_price: Option<f64>,
    pub default_selling_price: Option<f64>,
    pub max_discount: Option<f64>,
    pub max_discount_type: String,
}

/// What a GRN line starts from: see [`prefill`].
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Prefill {
    pub unit_cost: Option<f64>,
    pub sale_price: Option<f64>,
    pub discount_limit_price: Option<f64>,
    pub max_discount: Option<f64>,
    pub max_discount_type: Option<String>,
    pub min_sale_price: Option<f64>,
    pub from_list: bool,
}

tokio::task_local! {
    /// Set while [`record_receipt`] saves a product.
    static KEEPS_ONLY: ();
}

/// PHP's `$product->createsSupplierPrices`: whether saving a product's default prices may start its
/// supplier's price row. A GRN only keeps an existing row in step.
pub(crate) fn creates_supplier_prices() -> bool {
    KEEPS_ONLY.try_with(|()| ()).is_err()
}

/// The saved prices of some products from one supplier, by product id.
pub async fn lists_for(
    product_ids: &[u64],
    supplier_id: Option<u64>,
) -> laravel::Result<BTreeMap<u64, ProductSupplier>> {
    let Some(supplier_id) = supplier_id.filter(|id| *id != 0 && !product_ids.is_empty()) else {
        return Ok(BTreeMap::new());
    };

    let rows = ProductSupplier::scoped()
        .await?
        .filter(ProductSupplier::supplier_id.eq(supplier_id))
        .filter(ProductSupplier::product_id.is_in(product_ids.iter().copied()))
        .get()
        .await?;

    Ok(rows.into_iter().map(|row| (row.product_id, row)).collect())
}

/// Selling Price - Max. Cashier Discount: the lowest price a cashier may give without a code.
/// `None` until both are known.
pub fn cashier_limit(
    sale_price: Option<f64>,
    max_discount: Option<f64>,
    max_discount_type: Option<&str>,
) -> Option<f64> {
    let (selling, discount) = (sale_price?, max_discount?);
    let amount = if max_discount_type == Some(PERCENTAGE) {
        selling * discount.max(0.0).min(100.0) / 100.0
    } else {
        discount.max(0.0).min(selling)
    };

    Some(php::round((selling - amount).max(0.0), 2))
}

/// The product's prices as the product form holds them. The Supplier Price is left out while the
/// workspace hides purchase costs, so that it never reaches the browser.
pub async fn form_state(product: Option<&Product>) -> laravel::Result<SupplierPrices> {
    let row = match product {
        Some(product) => row_of(product).await?,
        None => None,
    };
    let Some(row) = row else {
        return Ok(SupplierPrices {
            max_discount_type: FIXED.to_owned(),
            ..SupplierPrices::default()
        });
    };

    Ok(SupplierPrices {
        supplier_price: shown_cost(&row.supplier_price).await?,
        sale_price: mixed::decimal(&row.sale_price),
        max_discount: mixed::decimal(&row.max_discount),
        max_discount_type: type_or_fixed(&row.max_discount_type),
    })
}

/// What is wrong with the submitted prices, one sentence each.
pub fn errors(state: &SubmittedPrices) -> Vec<String> {
    let row = cleaned(state);
    let labelled = [
        (&row.supplier_price, "Supplier Price"),
        (&row.sale_price, "Selling Price"),
        (&row.max_discount, "Max. Cashier Discount"),
    ];
    for (value, label) in labelled {
        let valid = |price: f64| price.is_finite() && (0.0..=MAX_PRICE).contains(&price);
        if !value.is_null() && !json::numeric(value).is_some_and(valid) {
            return vec![format!(
                "{label} must be a number from 0 to {}.",
                php::number_format(MAX_PRICE, 2)
            )];
        }
    }

    let mut errors = Vec::new();
    let discount_type = match &row.max_discount_type {
        Value::Null => Some(FIXED),
        given => given.as_str(),
    };
    if !matches!(discount_type, Some(FIXED | PERCENTAGE)) {
        errors.push("Choose Fixed amount or Percentage for Max. Cashier Discount.");
    }

    // A Selling Price needs a Max. Cashier Discount, and the other way round.
    match (json::numeric(&row.sale_price), json::numeric(&row.max_discount)) {
        (Some(_), None) => errors.push("Enter the Max. Cashier Discount for the Selling Price (0 for none)."),
        (None, Some(_)) => errors.push("Enter the Selling Price the Max. Cashier Discount comes off."),
        (Some(selling), Some(discount)) if discount_type == Some(FIXED) && discount > selling + 0.0001 => {
            errors.push("The fixed Max. Cashier Discount cannot be more than the Selling Price.");
        }
        (Some(_), Some(discount)) if discount_type == Some(PERCENTAGE) && discount > 100.0 + 0.0001 => {
            errors.push("The percentage Max. Cashier Discount cannot be more than 100%.");
        }
        _ => {}
    }

    errors.into_iter().map(str::to_owned).collect()
}

/// Saves the prices of the product from its supplier, and makes them the product's defaults. With
/// all of them cleared, or without a supplier, the row goes. While the workspace hides purchase
/// costs, the Supplier Price stays as it was.
pub async fn sync(product: &mut Product, state: &SubmittedPrices) -> laravel::Result<()> {
    sync_with(product, state, true).await
}

/// [`sync`] with `$mirrorToProduct`: whether the prices become the product's defaults too.
pub async fn sync_with(product: &mut Product, state: &SubmittedPrices, mirror_to_product: bool) -> laravel::Result<()> {
    let defaults = shared::transaction(async |_| {
        let row = save_row(product, state).await?;
        // Without a supplier there was nothing to clear on its tab, so the defaults stay.
        if mirror_to_product && has_supplier(product) {
            write_defaults(product.id, &row).await?;

            return Ok(Some(row));
        }

        Ok(None)
    })
    .await?;

    if let Some(row) = defaults {
        product.default_supplier_price = row.supplier_price;
        product.default_selling_price = row.sale_price;
        product.max_discount = row.max_discount;
        product.max_discount_type = row.max_discount_type;
    }

    Ok(())
}

/// Prices as they are stored.
#[derive(Clone, Debug)]
struct Row {
    supplier_price: Option<Decimal>,
    sale_price: Option<Decimal>,
    max_discount: Option<Decimal>,
    max_discount_type: String,
}

impl Row {
    fn is_empty(&self) -> bool {
        self.supplier_price.is_none() && self.sale_price.is_none() && self.max_discount.is_none()
    }

    fn is_stored_in(&self, row: &ProductSupplier) -> bool {
        self.supplier_price == row.supplier_price
            && self.sale_price == row.sale_price
            && self.max_discount == row.max_discount
            && self.max_discount_type == row.max_discount_type
    }
}

fn has_supplier(product: &Product) -> bool {
    product.supplier_id.is_some_and(|id| id != 0)
}

/// Writes the supplier's row of the product, or deletes it. Call it in a transaction.
async fn save_row(product: &Product, state: &SubmittedPrices) -> laravel::Result<Row> {
    let current = ProductSupplier::scoped()
        .await?
        .filter(ProductSupplier::product_id.eq(product.id))
        .lock_for_update()
        .first()
        .await?;
    let submitted = cleaned(state);
    let row = Row {
        supplier_price: if cost_tracking::enabled().await? {
            stored(&submitted.supplier_price)?
        } else {
            current.as_ref().and_then(|current| current.supplier_price.clone())
        },
        sale_price: stored(&submitted.sale_price)?,
        max_discount: stored(&submitted.max_discount)?,
        max_discount_type: match submitted.max_discount_type.as_str() {
            Some(PERCENTAGE) => PERCENTAGE.to_owned(),
            _ => FIXED.to_owned(),
        },
    };

    let Some(supplier_id) = product.supplier_id.filter(|id| *id != 0 && !row.is_empty()) else {
        if let Some(current) = current {
            let supplier_id = current.supplier_id;
            current.delete().await?;
            audit(product, supplier_id, None).await?;
        }

        return Ok(row);
    };

    match current {
        Some(current) if current.supplier_id == supplier_id && row.is_stored_in(&current) => return Ok(row),
        Some(mut current) => {
            let Row {
                supplier_price,
                sale_price,
                max_discount,
                max_discount_type,
            } = row.clone();
            update!(current {
                supplier_id,
                supplier_price,
                sale_price,
                max_discount,
                max_discount_type
            })
            .await?;
        }
        None => {
            let Row {
                supplier_price,
                sale_price,
                max_discount,
                max_discount_type,
            } = row.clone();
            create!(ProductSupplier {
                product_id: product.id,
                supplier_id,
                supplier_price,
                sale_price,
                max_discount,
                max_discount_type,
            })
            .await?;
        }
    }
    audit(product, supplier_id, Some(&row)).await?;

    Ok(row)
}

/// The product's default prices as the product form holds them, the Supplier Price left out while
/// purchase costs are hidden.
pub async fn defaults_state(product: Option<&Product>) -> laravel::Result<DefaultPrices> {
    let Some(product) = product else {
        return Ok(DefaultPrices {
            max_discount_type: FIXED.to_owned(),
            ..DefaultPrices::default()
        });
    };

    Ok(DefaultPrices {
        default_supplier_price: shown_cost(&product.default_supplier_price).await?,
        default_selling_price: mixed::decimal(&product.default_selling_price),
        max_discount: mixed::decimal(&product.max_discount),
        max_discount_type: type_or_fixed(&product.max_discount_type),
    })
}

/// What is wrong with the default prices submitted on the product form, one sentence each. A blank
/// Max. Discount is 0 when there is a Selling Price to take it off.
pub fn defaults_errors(state: &SubmittedDefaults) -> Vec<String> {
    let no_discount = state.max_discount.is_null() || state.max_discount == "";
    let priced = !mixed::blank(&state.default_selling_price);

    errors(&SubmittedPrices {
        supplier_price: state.default_supplier_price.clone(),
        sale_price: state.default_selling_price.clone(),
        max_discount: match (no_discount, priced) {
            (false, _) => state.max_discount.clone(),
            (true, true) => json!(0),
            (true, false) => Value::Null,
        },
        max_discount_type: state.max_discount_type.clone(),
    })
}

/// Writes the product's default prices to its supplier's row, for a product that was saved with
/// default prices or moved to another supplier.
pub async fn mirror_defaults(product: &Product) -> laravel::Result<()> {
    // A discount that the product never got (a GRN set its prices) leaves the row's as it was.
    let current = match product.max_discount {
        Some(_) => None,
        None => row_of(product).await?,
    };
    let (discount, discount_type) = match (&product.max_discount, &current) {
        (Some(discount), _) => (json!(discount.to_string()), &product.max_discount_type),
        (None, Some(current)) => (
            current
                .max_discount
                .as_ref()
                .map_or_else(|| default_discount(product), |discount| json!(discount.to_string())),
            &current.max_discount_type,
        ),
        (None, None) => (default_discount(product), &product.max_discount_type),
    };
    let submitted = SubmittedPrices {
        supplier_price: json!(product.default_supplier_price.as_ref().map(Decimal::to_string)),
        sale_price: json!(product.default_selling_price.as_ref().map(Decimal::to_string)),
        max_discount: discount,
        max_discount_type: json!(discount_type),
    };

    shared::transaction(async |_| save_row(product, &submitted).await).await?;

    Ok(())
}

/// No discount, once there is a price.
fn default_discount(product: &Product) -> Value {
    product.default_selling_price.as_ref().map_or(Value::Null, |_| json!(0))
}

/// A confirmed GRN line: what the supplier charged and the Final Selling Price become the product's
/// defaults for the next GRN. A blank or zero price changes nothing, and so does a Supplier Price
/// while purchase costs are hidden. The Max. Discount belongs to the product form alone.
pub async fn record_receipt(
    product_id: u64,
    supplier_price: Option<f64>,
    selling_price: Option<f64>,
) -> laravel::Result<()> {
    let Some(mut product) = Product::scoped().await?.find(product_id).await? else {
        return Ok(());
    };

    let mut default_supplier_price = product.default_supplier_price.clone();
    if let Some(price) = supplier_price.filter(|price| *price >= 0.0)
        && cost_tracking::enabled().await?
    {
        default_supplier_price = Some(php::decimal(php::round(price, 2))?);
    }
    let mut default_selling_price = product.default_selling_price.clone();
    if let Some(price) = selling_price.filter(|price| *price > 0.0) {
        default_selling_price = Some(php::decimal(php::round(price, 2))?);
    }

    KEEPS_ONLY
        .scope((), async {
            update!(product {
                default_supplier_price,
                default_selling_price
            })
            .await
            .map(|_| ())
        })
        .await
}

/// Sets the product's default prices without going through its own save.
async fn write_defaults(product_id: u64, row: &Row) -> laravel::Result<()> {
    Product::unscoped()
        .filter(Product::id.eq(product_id))
        .update_values(stamps::touch(values! {
            default_supplier_price: row.supplier_price.clone(),
            default_selling_price: row.sale_price.clone(),
            max_discount: row.max_discount.clone(),
            max_discount_type: row.max_discount_type.clone(),
        }))
        .await?;

    Ok(())
}

/// What the product last cost from this supplier (after discounts and free goods), on the newest
/// confirmed receipt. `None` while purchase costs are hidden.
pub async fn last_cost(product: Option<&Product>, supplier_id: Option<u64>) -> laravel::Result<Option<f64>> {
    let (Some(product), Some(supplier_id)) = (product, supplier_id.filter(|id| *id != 0)) else {
        return Ok(None);
    };
    if !cost_tracking::enabled().await? {
        return Ok(None);
    }

    let cost = GrnItem::scoped()
        .await?
        .filter(GrnItem::product_id.eq(product.id))
        .filter(GrnItem::effective_unit_cost.is_not_null())
        .filter(GrnItem::grn.exists_where(
            Grn::grn_status_id.eq(GrnStatus::CONFIRMED) & Grn::supplier_id.eq(supplier_id) & Grn::visible().await?,
        ))
        .order_by(GrnItem::id.desc())
        .value(GrnItem::effective_unit_cost)
        .await?;

    Ok(mixed::decimal(&cost.flatten()))
}

/// A product with the prices of its last receipt and newest lot.
#[derive(Debug, FromRow)]
struct Priced {
    id: u64,
    default_supplier_price: Option<Decimal>,
    default_selling_price: Option<Decimal>,
    max_discount: Option<Decimal>,
    max_discount_type: Option<String>,
    last_charged: Option<Decimal>,
    lot_cost: Option<Decimal>,
    lot_sale_price: Option<Decimal>,
    lot_discount_limit: Option<Decimal>,
    lot_minimum: Option<Decimal>,
}

/// What a GRN line starts from once its supplier and product are known, by product id.
///
/// The product's own prices come first, then the supplier's row, then the last receipt:
///
/// - Supplier Price: else what a supplier last charged for it (this one before anyone else), else
///   the newest lot's cost.
/// - Selling Price and Cashier Discount Limit: always from the same source, never one from each.
/// - Minimum Selling Price: the one entered for the newest lot, with its price. The supplier's
///   prices have none: its goods are held to cost + markup.
pub async fn prefill(
    product_ids: &[u64],
    supplier_id: Option<u64>,
    branch_id: Option<u64>,
) -> laravel::Result<BTreeMap<u64, Prefill>> {
    let mut product_ids: Vec<u64> = product_ids.iter().copied().filter(|id| *id != 0).collect();
    product_ids.sort_unstable();
    product_ids.dedup();
    if product_ids.is_empty() {
        return Ok(BTreeMap::new());
    }

    let supplier_id = supplier_id.filter(|id| *id != 0);
    let lists = lists_for(&product_ids, supplier_id).await?;
    let costs = cost_tracking::enabled().await?;
    let calculated = price_settings::cost_calculated().await?;
    let last_prices = !calculated && price_settings::last_prices().await?;
    let products = priced_products(&product_ids, supplier_id, branch_id).await?;

    Ok(products
        .into_iter()
        .map(|product| {
            let line = if calculated {
                from_prices(&product, lists.get(&product.id), costs)
            } else {
                from_newest_lot(&product, costs, last_prices)
            };

            (product.id, line)
        })
        .collect())
}

async fn priced_products(
    product_ids: &[u64],
    supplier_id: Option<u64>,
    branch_id: Option<u64>,
) -> laravel::Result<Vec<Priced>> {
    let mut lots = StockBatch::everywhere()
        .await?
        .filter(col("stock_batches.product_id").eq(col("products.id")))
        .filter(StockBatch::active().await?);
    if let Some(branch_id) = branch_id {
        lots = lots.filter(StockBatch::branch_id.eq(branch_id));
    }
    let lots = lots
        .order_by(StockBatch::created_at.desc())
        .order_by(StockBatch::id.desc())
        .limit(1);

    // What a supplier last charged, before discounts. A lot's own cost is what it came to after
    // them, and would discount the goods twice.
    let mut charged = GrnItem::scoped()
        .await?
        .select_column(GrnItem::id)
        .select([db::raw!("COALESCE(grn_items.batch_cost, grn_items.unit_cost)")])
        .join("grns", col("grns.id").eq(col("grn_items.grn_id")))
        .filter(col("grn_items.product_id").eq(col("products.id")))
        .filter(col("grns.grn_status_id").eq(GrnStatus::CONFIRMED))
        .filter(col("grn_items.batch_cost").is_not_null() | col("grn_items.unit_cost").is_not_null());
    if let Some(branch_id) = branch_id {
        charged = charged.filter(col("grns.branch_id").eq(branch_id));
    }
    if let Some(supplier_id) = supplier_id {
        charged = charged.order_by(db::raw!("CASE WHEN grns.supplier_id = {supplier_id} THEN 0 ELSE 1 END"));
    }
    let charged = charged.order_by(col("grn_items.id").desc()).limit(1);

    Product::with_trashed()
        .await?
        .filter(Product::id.is_in(product_ids.iter().copied()))
        .select_column(Product::id)
        .select([
            "products.id",
            "products.default_supplier_price",
            "products.default_selling_price",
            "products.max_discount",
            "products.max_discount_type",
        ])
        .add_select([
            charged.alias("last_charged"),
            lots.clone().select_column(StockBatch::batch_cost).alias("lot_cost"),
            lots.clone()
                .select_column(StockBatch::sale_price)
                .alias("lot_sale_price"),
            lots.clone()
                .select_column(StockBatch::discount_limit_price)
                .alias("lot_discount_limit"),
            lots.select_column(StockBatch::min_sale_price).alias("lot_minimum"),
        ])
        .get::<Priced>()
        .await
}

/// Entered costs: the newest lot's cost and price. With Last Prices, also its Last Price, and as
/// the Max. Cashier Discount what that leaves, so that a new Selling Price keeps the same discount.
fn from_newest_lot(product: &Priced, costs: bool, last_prices: bool) -> Prefill {
    let selling = mixed::decimal(&product.lot_sale_price);
    let limit = mixed::decimal(&product.lot_discount_limit).filter(|_| last_prices);
    let discount = limit
        .zip(selling)
        .map(|(limit, selling)| php::round((selling - limit).max(0.0), 2));

    Prefill {
        unit_cost: mixed::decimal(&product.lot_cost).filter(|_| costs),
        sale_price: selling,
        discount_limit_price: limit,
        max_discount: discount,
        max_discount_type: discount.map(|_| FIXED.to_owned()),
        min_sale_price: None,
        from_list: false,
    }
}

/// Calculated costs: the product's own prices, then the supplier's row, then the last receipt.
///
/// A product with a Selling Price and no Max. Discount only ever got its price from a GRN. The
/// newest lot's limit and minimum then stand for it, as long as that lot has the same price.
fn from_prices(product: &Priced, list: Option<&ProductSupplier>, costs: bool) -> Prefill {
    let own_price = mixed::decimal(&product.default_selling_price);
    let own_discount = mixed::decimal(&product.max_discount);
    let lot_price = mixed::decimal(&product.lot_sale_price);
    let list_price = list.and_then(|list| mixed::decimal(&list.sale_price));
    let configured = own_price.is_some() && own_discount.is_some();
    let same_lot = own_price
        .zip(lot_price)
        .is_some_and(|(own, lot)| (own - lot).abs() < 0.005);

    // The price that has a discount of its own, and that discount.
    let priced = if configured {
        Some((own_price, own_discount, product.max_discount_type.as_deref()))
    } else {
        list.filter(|_| list_price.is_some()).map(|list| {
            (
                list_price,
                mixed::decimal(&list.max_discount),
                Some(list.max_discount_type.as_str()),
            )
        })
    };
    let lot_stands = own_price.is_none() || same_lot;
    let cost = [
        &product.default_supplier_price,
        list.map_or(&None, |list| &list.supplier_price),
        &product.last_charged,
        &product.lot_cost,
    ]
    .into_iter()
    .find_map(mixed::decimal);

    Prefill {
        unit_cost: cost.filter(|_| costs),
        sale_price: match priced {
            Some((selling, ..)) => selling,
            None => own_price.or(lot_price),
        },
        discount_limit_price: match priced {
            Some((selling, discount, kind)) => cashier_limit(selling, discount, kind),
            None => mixed::decimal(&product.lot_discount_limit).filter(|_| lot_stands),
        },
        max_discount: priced.and_then(|(_, discount, _)| discount),
        max_discount_type: priced.map(|(_, _, kind)| type_or_fixed(kind.unwrap_or_default())),
        min_sale_price: mixed::decimal(&product.lot_minimum).filter(|_| priced.is_none() && lot_stands),
        from_list: list.is_some() || configured,
    }
}

async fn audit(product: &Product, supplier_id: u64, prices: Option<&Row>) -> laravel::Result<()> {
    let supplier = Supplier::with_trashed()
        .await?
        .filter(Supplier::id.eq(supplier_id))
        .value(Supplier::name)
        .await?
        .unwrap_or_else(|| format!("Supplier#{supplier_id}"));
    let prices = prices.map(|row| SupplierPrices {
        supplier_price: mixed::decimal(&row.supplier_price),
        sale_price: mixed::decimal(&row.sale_price),
        max_discount: mixed::decimal(&row.max_discount),
        max_discount_type: row.max_discount_type.clone(),
    });

    audit_log::record(
        "product.supplier_prices_updated",
        product,
        json!({
            "name": product.name,
            "code": product.sku,
            "suppliers": [{ "supplier": supplier, "prices": prices }],
        }),
    )
    .await?;

    Ok(())
}

/// `$product->supplierPrice()->first()`.
async fn row_of(product: &Product) -> laravel::Result<Option<ProductSupplier>> {
    ProductSupplier::scoped()
        .await?
        .filter(ProductSupplier::product_id.eq(product.id))
        .first()
        .await
}

/// A cost for a form, or `None` while the workspace hides purchase costs.
async fn shown_cost(cost: &Option<Decimal>) -> laravel::Result<Option<f64>> {
    let enabled = cost_tracking::enabled().await?;

    Ok(mixed::decimal(cost).filter(|_| enabled))
}

fn type_or_fixed(kind: &str) -> String {
    if php::empty(Some(kind)) { FIXED } else { kind }.to_owned()
}

/// The submitted prices, with blanks as null.
fn cleaned(state: &SubmittedPrices) -> SubmittedPrices {
    let clean = |value: &Value| match value.as_str().map(php::trim) {
        Some("") => Value::Null,
        Some(text) => json!(text),
        None => value.clone(),
    };

    SubmittedPrices {
        supplier_price: clean(&state.supplier_price),
        sale_price: clean(&state.sale_price),
        max_discount: clean(&state.max_discount),
        max_discount_type: clean(&state.max_discount_type),
    }
}

/// `$value === null ? null : round((float) $value, 2)`, for a decimal column.
fn stored(value: &Value) -> laravel::Result<Option<Decimal>> {
    if value.is_null() {
        return Ok(None);
    }

    php::decimal(php::round(mixed::float(value), 2)).map(Some)
}
