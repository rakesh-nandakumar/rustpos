//! The lines of an order: the lot and price that each one is quoted from, and its totals.

use laravel::model::create;
use serde_json::Value;

use super::{refuse, text};
use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::models::sales::{SalesOrder, SalesOrderItem};
use crate::stock_columns::{price, quantity};
use crate::support::json::truthy;
use crate::support::{mixed, php};
use crate::tenancy::{Scoped, context};
use crate::{batch_service, line_category, vat_settings};

/// What the system decides about a line, whatever was sent.
#[derive(Default)]
struct Resolved {
    product_id: Option<u64>,
    stock_batch_id: Option<u64>,
    is_custom: bool,
    is_unlisted: bool,
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    product_name: String,
    product_sku: Option<String>,
    custom_description: Option<String>,
    custom_specification: Option<String>,
    unit_price: f64,
    /// `None` takes the one that was sent.
    vat_rate: Option<f64>,
}

/// The lot that a product is quoted from, which is `None` when it has no stock now.
struct Quote {
    batch_id: Option<u64>,
    unit_price: f64,
}

/// Replaces the lines of an order. A custom or unlisted line has no product: its name and price are
/// what the operator typed.
pub async fn sync(order: &SalesOrder, lines: &[Value]) -> laravel::Result<()> {
    SalesOrderItem::scoped()
        .await?
        .filter(SalesOrderItem::sales_order_id.eq(order.id))
        .delete()
        .await?;

    let ids: Vec<u64> = lines
        .iter()
        .filter(|line| !truthy(&line["is_custom"]) && !truthy(&line["is_unlisted"]))
        .filter_map(|line| mixed::id(&line["product_id"]))
        .collect();
    let products = Product::scoped().await?.filter(Product::id.is_in(ids)).get().await?;
    let vat_enabled = vat_settings::enabled().await?;

    for line in lines {
        let resolved = if truthy(&line["is_custom"]) {
            Resolved {
                is_custom: true,
                product_name: typed_name(line, "Custom item"),
                custom_description: text(&line["custom_description"]),
                custom_specification: text(&line["custom_specification"]),
                unit_price: mixed::float(&line["unit_price"]),
                ..Resolved::default()
            }
        } else if truthy(&line["is_unlisted"]) {
            let categories = line_category::columns(true, &line["main_category_id"], &line["sub_category_id"]).await?;
            Resolved {
                is_unlisted: true,
                main_category_id: categories.main_category_id,
                sub_category_id: categories.sub_category_id,
                product_name: typed_name(line, "Unlisted item"),
                unit_price: mixed::float(&line["unit_price"]).max(0.0),
                ..Resolved::default()
            }
        } else {
            let id = mixed::id(&line["product_id"]);
            let Some(product) = products.iter().find(|product| Some(product.id) == id) else {
                return refuse(format!("Product #{} not found.", mixed::text(&line["product_id"])));
            };
            let quote = quote_lot(product, line, order.branch_id.unwrap_or_default()).await?;
            Resolved {
                product_id: Some(product.id),
                stock_batch_id: quote.batch_id,
                product_name: product.name.clone(),
                product_sku: Some(product.sku.clone()),
                unit_price: quote.unit_price,
                vat_rate: Some(php::float(product.vat_rate.clone())),
                ..Resolved::default()
            }
        };
        save(order, line, resolved, vat_enabled).await?;
    }

    Ok(())
}

async fn save(order: &SalesOrder, line: &Value, resolved: Resolved, vat_enabled: bool) -> laravel::Result<()> {
    let units = mixed::float(&line["quantity"]).max(0.0);
    let vat_rate = if vat_enabled {
        resolved.vat_rate.unwrap_or_else(|| mixed::float(&line["vat_rate"]))
    } else {
        0.0
    };
    let discount_type = text(&line["discount_type"]);
    let discount_value = mixed::float(&line["discount_value"]);

    let gross_total = php::round(units * resolved.unit_price, 2);
    let discount_amount = discount(gross_total, units, discount_type.as_deref(), discount_value);
    let line_total = php::round(gross_total - discount_amount, 2);

    create!(SalesOrderItem {
        sales_order_id: order.id,
        product_id: resolved.product_id,
        unit_id: mixed::id(&line["unit_id"]),
        stock_batch_id: resolved.stock_batch_id,
        is_custom: resolved.is_custom,
        is_unlisted: resolved.is_unlisted,
        main_category_id: resolved.main_category_id,
        sub_category_id: resolved.sub_category_id,
        product_name: resolved.product_name,
        product_sku: resolved.product_sku,
        custom_description: resolved.custom_description,
        custom_specification: resolved.custom_specification,
        quantity: quantity(units)?,
        unit_price: price(resolved.unit_price)?,
        vat_rate: price(vat_rate)?,
        vat_amount: price(php::round(line_total * vat_rate / 100.0, 2))?,
        gross_total: price(gross_total)?,
        discount_type,
        discount_value: price(discount_value)?,
        discount_amount: price(discount_amount)?,
        line_total: price(line_total)?,
    })
    .await?;

    Ok(())
}

/// A percentage of `amount`, or a fixed sum for each of `quantity`, but never more than `amount`.
pub fn discount(amount: f64, quantity: f64, kind: Option<&str>, value: f64) -> f64 {
    if php::empty(kind) || value <= 0.0 || amount <= 0.0 {
        return 0.0;
    }
    let discount = if kind == Some("percentage") {
        amount * (value / 100.0)
    } else {
        value * quantity
    };

    php::round(discount.max(0.0).min(amount), 2)
}

/// Picks the lot that the invoice will sell from, so that the order quotes its price. A product
/// without batch tracking has one price: that of its newest receipt.
async fn quote_lot(product: &Product, line: &Value, branch_id: u64) -> laravel::Result<Quote> {
    let tracking = product.tracking().await?;

    if !tracking.is_batch_tracked {
        let lot = match batch_service::unified_batch_for(product.id, branch_id).await? {
            Some(lot) => Some(lot),
            None => front_lot(product, branch_id, tracking.is_expiry_tracked).await?,
        };
        if let Some(lot) = lot
            && let Some(sale_price) = mixed::decimal(&lot.sale_price)
            && lot.has_available_stock()
            && lot.is_active().await?
        {
            return Ok(Quote {
                batch_id: Some(lot.id),
                unit_price: sale_price,
            });
        }

        return quote_from_latest_receipt(product, branch_id).await;
    }

    if let Some(lot_id) = mixed::id(&line["batch_id"]) {
        return quote_chosen_lot(product, lot_id, branch_id, tracking.is_expiry_tracked).await;
    }
    match front_lot(product, branch_id, tracking.is_expiry_tracked).await? {
        Some(lot) => quote(&lot),
        None => quote_from_latest_receipt(product, branch_id).await,
    }
}

async fn front_lot(product: &Product, branch_id: u64, is_expiry_tracked: bool) -> laravel::Result<Option<StockBatch>> {
    let lots = batch_service::sellable_for(product.id, branch_id, Some(is_expiry_tracked), false).await?;

    Ok(lots.into_iter().next())
}

/// The lot that the operator picked. Only the next one to sell is free to take.
async fn quote_chosen_lot(
    product: &Product,
    lot_id: u64,
    branch_id: u64,
    is_expiry_tracked: bool,
) -> laravel::Result<Quote> {
    let Some(lot) = StockBatch::everywhere().await?.find(lot_id).await? else {
        return refuse(format!("Selected batch for {} was not found.", product.name));
    };
    if lot.product_id != product.id {
        return refuse(format!("Lot #{} does not belong to product {}.", lot.id, product.name));
    }
    if lot.branch_id != branch_id {
        return refuse(format!(
            "Lot {} does not belong to this branch.",
            lot.internal_batch_number
        ));
    }
    if !lot.has_available_stock() || !lot.is_active().await? {
        return refuse(format!("Lot {} is not available for sale.", lot.internal_batch_number));
    }
    let quote = quote(&lot)?;

    let may_override = match context::current().user() {
        Some(user) => user.has_permission_to("inventory_batches.override").await?,
        None => false,
    };
    if !may_override {
        let front = batch_service::front_lot_id(product.id, branch_id, Some(is_expiry_tracked), false).await?;
        if front.is_some_and(|front| front != lot.id) {
            return refuse(format!(
                "Lot {} is not the next lot to sell from. Selecting another lot requires the 'override batch \
                 selection' permission.",
                lot.internal_batch_number
            ));
        }
    }

    Ok(quote)
}

fn quote(lot: &StockBatch) -> laravel::Result<Quote> {
    match mixed::decimal(&lot.sale_price) {
        Some(unit_price) => Ok(Quote {
            batch_id: Some(lot.id),
            unit_price,
        }),
        None => refuse(format!("Lot {} has no price on file.", lot.internal_batch_number)),
    }
}

/// An order may promise goods that aren't in stock. They're quoted at the price of the last receipt.
async fn quote_from_latest_receipt(product: &Product, branch_id: u64) -> laravel::Result<Quote> {
    let lot = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product.id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::sale_price.is_not_null())
        .order_by(StockBatch::created_at.desc())
        .first()
        .await?;

    match lot.and_then(|lot| mixed::decimal(&lot.sale_price)) {
        Some(unit_price) => Ok(Quote {
            batch_id: None,
            unit_price,
        }),
        None => refuse(format!(
            "Product {} has no stock and no priced batch available for quotation.",
            product.name
        )),
    }
}

fn typed_name(line: &Value, fallback: &str) -> String {
    let name = mixed::text(&line["product_name"]);
    let name = php::trim(&name);

    if php::empty(Some(name)) {
        fallback.into()
    } else {
        name.into()
    }
}
