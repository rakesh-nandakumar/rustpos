//! The cart's lines, as a sale takes them.

use std::collections::{BTreeMap, HashMap};

use serde_json::{Value, json};

use super::super::ResolutionOverrides;
use crate::models::catalog::Product;
use crate::models::promotions::Deal;
use crate::models::sales::Quotation;
use crate::support::json::truthy;
use crate::support::{mixed, php};
use crate::tenancy::Scoped;
use crate::{deal_service, vat_settings, voucher_service};

/// Puts the lots and serials that a manager chose for a refused sale on its lines.
pub(super) fn with_resolver_choices(mut items: Vec<Value>, overrides: Option<&ResolutionOverrides>) -> Vec<Value> {
    let Some(overrides) = overrides else {
        return items;
    };
    for (index, lot_id) in &overrides.lot_by_line {
        if let Some(item) = items.get_mut(*index) {
            item["batch_id"] = json!(lot_id);
        }
    }
    for (index, serial_ids) in &overrides.serials_by_line {
        if let Some(item) = items.get_mut(*index) {
            item["serial_ids"] = json!(serial_ids);
        }
    }

    items
}

pub(super) async fn build_lines(items: &[Value]) -> laravel::Result<Vec<Value>> {
    let vat_enabled = vat_settings::enabled().await?;
    let unnamed: Vec<u64> = items
        .iter()
        .filter(|item| !truthy(&item["bundle_id"]) && item["name"].is_null())
        .filter_map(|item| mixed::id(&item["product_id"]))
        .collect();
    let names: HashMap<u64, String> = if unnamed.is_empty() {
        HashMap::new()
    } else {
        Product::scoped()
            .await?
            .filter(Product::id.is_in(unnamed))
            .get()
            .await?
            .into_iter()
            .map(|product| (product.id, product.name))
            .collect()
    };

    Ok(items.iter().map(|item| build_line(item, vat_enabled, &names)).collect())
}

fn build_line(item: &Value, vat_enabled: bool, names: &HashMap<u64, String>) -> Value {
    let quantity = mixed::float(&item["quantity"]);
    let unit_price = mixed::float(&item["price"]);

    if truthy(&item["bundle_id"]) {
        return json!({
            "product_bundle_id": mixed::id(&item["bundle_id"]),
            "quantity": quantity,
            "unit_price": unit_price,
            "vat_rate": 0,
            "vat_amount": 0,
            "line_total": unit_price * quantity,
        });
    }

    // A gift voucher sells at its value: no product, no stock, no VAT and no discount.
    if !mixed::blank(&item["gift_voucher_code"]) {
        let code = voucher_service::normalise_code(Some(&mixed::text(&item["gift_voucher_code"]))).unwrap_or_default();
        let terms = &item["gift_voucher_terms"];

        return json!({
            "is_unlisted": false,
            "gift_voucher_code": code,
            "gift_voucher_terms": if terms.is_object() || terms.is_array() { terms.clone() } else { Value::Null },
            "product_name": format!("Gift Voucher {code}"),
            "quantity": 1.0,
            "unit_price": unit_price,
            "vat_rate": 0.0,
            "vat_amount": 0.0,
            "line_total": unit_price,
            "discount_type": null,
            "discount_value": 0.0,
        });
    }

    let vat_rate = if vat_enabled {
        mixed::float(&item["vat_rate"])
    } else {
        0.0
    };
    let line_total = unit_price * quantity;

    // An unlisted item has no product, so the sale takes what the cashier typed.
    if truthy(&item["is_unlisted"]) {
        let name = mixed::text(&item["name"]);
        let name = php::trim(&name);

        return json!({
            "is_unlisted": true,
            "product_name": if php::empty(Some(name)) { "Unlisted item" } else { name },
            "unit_id": mixed::id(&item["unit_id"]),
            "main_category_id": item["main_category_id"],
            "sub_category_id": item["sub_category_id"],
            "unlisted_item_code_id": item["unlisted_item_code_id"],
            "quantity": quantity,
            "unit_price": unit_price,
            "vat_rate": vat_rate,
            "vat_amount": line_total * (vat_rate / 100.0),
            "line_total": line_total,
            "discount_type": item["discount_type"],
            "discount_value": mixed::float(&item["discount_value"]),
        });
    }

    let product_id = mixed::id(&item["product_id"]).unwrap_or(0);
    let name = match &item["name"] {
        Value::Null => names.get(&product_id).cloned().unwrap_or_else(|| "Unknown".into()),
        name => mixed::text(name),
    };
    let is_repriced = truthy(&item["price_override"]);

    json!({
        "product_id": product_id,
        "product_name": name,
        "quantity": quantity,
        "unit_price": unit_price,
        "vat_rate": vat_rate,
        "vat_amount": line_total * (vat_rate / 100.0),
        "line_total": line_total,
        "_pos_price_override": is_repriced,
        "_pos_price_sale_only": is_repriced && truthy(&item["price_sale_only"]),
        "price_approval_password": item["price_approval_password"],
        "batch_id": item.get("batch_id").filter(|id| !id.is_null()).map(|id| mixed::id(id).unwrap_or(0)),
        "serial_ids": item["serial_ids"],
        "discount_type": item["discount_type"],
        "discount_value": mixed::float(&item["discount_value"]),
    })
}

/// The price that a quotation agreed for each of its lines in the cart, by the line's place. A line
/// whose price the cashier changed sells at that price instead.
pub(super) async fn quoted_prices(
    items: &[Value],
    lines: &[Value],
    quotation: &Quotation,
) -> laravel::Result<BTreeMap<usize, f64>> {
    let mut prices = BTreeMap::new();
    for (index, (item, line)) in items.iter().zip(lines).enumerate() {
        let id = mixed::id(&item["quotation_item_id"]);
        let Some(quoted) = quotation.items.iter().find(|quoted| Some(quoted.id) == id) else {
            continue;
        };
        let product_id = mixed::id(&line["product_id"]);
        let is_agreed = !quoted.is_unlisted
            && !truthy(&item["bundle_id"])
            && !truthy(&line["_pos_price_override"])
            && product_id.is_some()
            && quoted.product_id == product_id;
        if is_agreed {
            prices.insert(index, php::float(quoted.unit_price.clone()));
        }
    }

    Ok(prices)
}

/// Roughly what a line's own discount and its deal take off.
pub(super) async fn discount_estimate(item: &Value, deal: Option<&Deal>) -> laravel::Result<f64> {
    if truthy(&item["bundle_id"]) {
        return Ok(0.0);
    }

    let quantity = mixed::float(&item["quantity"]);
    let gross = mixed::float(&item["price"]) * quantity;
    let value = mixed::float(&item["discount_value"]);
    let mut estimate = 0.0;
    if truthy(&item["discount_type"]) && value > 0.0 && gross > 0.0 {
        let amount = if item["discount_type"] == "percentage" {
            gross * (value / 100.0)
        } else {
            value * quantity
        };
        estimate += amount.max(0.0).min(gross);
    }
    if let Some(deal) = deal {
        estimate += deal_service::compute_discount(deal, gross, quantity).await?;
    }

    Ok(estimate)
}
