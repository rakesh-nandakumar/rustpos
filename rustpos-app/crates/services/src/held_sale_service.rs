//! `App\Services\HeldSaleService`: puts a cart aside so that the cashier can serve someone else,
//! and gives it back later. A held sale is no invoice: it moves no stock and books nothing.

use laravel::model::{create, update};
use serde::Deserialize;
use serde_json::{Map, Value, json};

use crate::models::User;
use crate::models::catalog::UnlistedItemCode;
use crate::models::sales::{HeldSale, HeldSaleItem};
use crate::models::settings::ApprovalPassword;
use crate::stock_columns::{price, quantity};
use crate::support::json::{PhpJson, truthy};
use crate::support::{clock, lazy, mixed, php, shared};
use crate::tenancy::Scoped;
use crate::{audit_log, document_number_service, line_category};

/// What a held sale has besides its lines.
#[derive(Clone, Debug, Default, Deserialize)]
#[serde(default)]
pub struct HeldSaleHeader {
    pub branch_id: u64,
    pub till_id: Option<u64>,
    pub pos_session_id: Option<u64>,
    pub customer_id: Option<u64>,
    pub discount_type: Option<String>,
    pub discount_value: f64,
    pub note: Option<String>,
    /// A return that is settled on this bill. It's only booked when the bill is paid.
    pub exchange: Value,
}

/// Holds a cart. The lines are what the till sent.
pub async fn hold(header: &HeldSaleHeader, lines: &[Value]) -> laravel::Result<HeldSale> {
    shared::transaction(async |_| {
        // PHP also passes who held it, but `created_by` isn't fillable there, so it's never saved.
        let held = create!(HeldSale {
            reference: document_number_service::next("held_sale").await?,
            branch_id: header.branch_id,
            till_id: header.till_id,
            pos_session_id: header.pos_session_id,
            customer_id: header.customer_id,
            discount_type: header.discount_type.clone(),
            discount_value: price(header.discount_value)?,
            note: header.note.clone(),
            exchange: json_column(&header.exchange),
            held_at: clock::now(),
        })
        .await?;
        for line in lines {
            hold_line(&held, line).await?;
        }

        let mut context = json!({ "reference": held.reference, "items": lines.len() });
        if truthy(&header.exchange["invoice_number"]) {
            context["exchange"] = format!(
                "{} · {}",
                mixed::text(&header.exchange["invoice_number"]),
                php::number_format(mixed::float(&header.exchange["amount"]), 2)
            )
            .into();
        }
        audit_log::record("held_sale.created", &held, context).await?;

        Ok(held)
    })
    .await
}

async fn hold_line(held: &HeldSale, line: &Value) -> laravel::Result<()> {
    // An unlisted line has no product to look these up from later, so the held one keeps them.
    let is_unlisted = truthy(&line["is_unlisted"]);
    let categories = line_category::columns(is_unlisted, &line["main_category_id"], &line["sub_category_id"]).await?;
    let code = UnlistedItemCode::line_columns(is_unlisted, &line["unlisted_item_code_id"]).await?;

    create!(HeldSaleItem {
        held_sale_id: held.id,
        product_id: mixed::id(&line["product_id"]),
        product_bundle_id: mixed::id(&line["product_bundle_id"]),
        is_unlisted,
        main_category_id: categories.main_category_id,
        sub_category_id: categories.sub_category_id,
        unlisted_item_code_id: code.unlisted_item_code_id,
        unit_id: mixed::id(&line["unit_id"]),
        product_name: mixed::text(&line["product_name"]),
        quantity: quantity(mixed::float(&line["quantity"]))?,
        unit_price: price(mixed::float(&line["unit_price"]))?,
        price_override: truthy(&line["price_override"]),
        vat_rate: price(mixed::float(&line["vat_rate"]))?,
        discount_type: line["discount_type"].as_str().map(str::to_owned),
        discount_value: price(mixed::float(&line["discount_value"]))?,
        stock_batch_id: mixed::id(&line["stock_batch_id"]),
        selected_serial_ids: json_column(&line["serial_ids"]),
    })
    .await?;

    Ok(())
}

/// The cart as the till needs it to go on with the sale. The held sale is done with.
pub async fn resume(held: &mut HeldSale, invoice_id: Option<u64>) -> laravel::Result<Value> {
    let items = HeldSaleItem::scoped()
        .await?
        .filter(HeldSaleItem::held_sale_id.eq(held.id))
        .get()
        .await?;
    let exchange = held.exchange.as_ref().map(|exchange| &exchange.0);
    let cart = json!({
        "header": {
            "customer_id": held.customer_id,
            "discount_type": held.discount_type,
            "discount_value": php::float(held.discount_value.clone()),
            "exchange": exchange.filter(|exchange| truthy(exchange)),
        },
        "items": items.iter().map(cart_line).collect::<Vec<Value>>(),
    });

    audit_log::record("held_sale.resumed", &*held, json!({ "reference": held.reference })).await?;
    update!(held {
        status: "resumed",
        invoice_id,
        ended_at: Some(clock::now()),
    })
    .await?;

    Ok(cart)
}

fn cart_line(item: &HeldSaleItem) -> Value {
    json!({
        "product_id": item.product_id,
        "product_bundle_id": item.product_bundle_id,
        "is_unlisted": item.is_unlisted,
        "unlisted_item_code_id": item.unlisted_item_code_id,
        "main_category_id": item.main_category_id,
        "sub_category_id": item.sub_category_id,
        "unit_id": item.unit_id,
        "product_name": item.product_name,
        "quantity": php::float(item.quantity.clone()),
        "unit_price": php::float(item.unit_price.clone()),
        "price_override": item.price_override,
        "vat_rate": php::float(item.vat_rate.clone()),
        "discount_type": item.discount_type,
        "discount_value": php::float(item.discount_value.clone()),
        "stock_batch_id": item.stock_batch_id,
        "serial_ids": item.selected_serial_ids,
    })
}

/// Throws a held sale away. `approver` is whoever approved it, when the till had to ask.
pub async fn discard(held: &mut HeldSale, approver: Option<&ApprovalPassword>) -> laravel::Result<()> {
    let items = HeldSaleItem::scoped()
        .await?
        .filter(HeldSaleItem::held_sale_id.eq(held.id))
        .count()
        .await?;
    let mut context = Map::new();
    context.insert("reference".into(), held.reference.clone().into());
    context.insert("items".into(), items.into());
    if let Some(approver) = approver {
        let user: Option<User> = lazy::one_with_trashed(approver.user.try_loaded(), approver.user_id).await?;
        context.insert("approver".into(), user.map(|user| user.name).into());
        context.insert("approver_id".into(), approver.user_id.into());
        context.insert("category".into(), approver.category_label().into());
    }
    audit_log::record("held_sale.discarded", &*held, Value::Object(context)).await?;

    update!(held {
        status: "discarded",
        ended_at: Some(clock::now()),
    })
    .await?;

    Ok(())
}

fn json_column(value: &Value) -> Option<PhpJson> {
    Some(value).filter(|value| !value.is_null()).cloned().map(PhpJson)
}
