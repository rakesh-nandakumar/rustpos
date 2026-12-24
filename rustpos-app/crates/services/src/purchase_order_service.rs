//! `App\Services\PurchaseOrderService`: orders to suppliers, from the draft to the goods received.

use std::collections::BTreeMap;

use laravel::model::{create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::models::Branch;
use crate::models::lookups::Status;
use crate::models::purchasing::{PurchaseOrder, PurchaseOrderItem, Supplier};
use crate::stock_columns::{price, quantity as units};
use crate::support::json::{PhpJson, truthy};
use crate::support::{clock, exceptions, lazy, mixed, php, quantity, shared};
use crate::tenancy::{Scoped, context};
use crate::{audit_log, document_number_service, whats_app};

/// PHP's `$header` array.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct OrderHeader {
    pub supplier_id: u64,
    pub branch_id: u64,
    pub expected_date: Option<Date>,
    pub notes: Option<String>,
    pub ai_generated: bool,
    pub ai_summary: Option<Value>,
}

/// One of PHP's `$lines`.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct OrderLine {
    pub product_id: u64,
    pub unit_id: Option<u64>,
    pub quantity: f64,
    pub unit_cost: Option<f64>,
    pub ai_recommended_quantity: Option<f64>,
    pub ai_reason: Option<Value>,
}

/// Saves a new draft.
pub async fn create(header: &OrderHeader, lines: &[OrderLine]) -> laravel::Result<PurchaseOrder> {
    shared::transaction(async |_| {
        let order = create!(PurchaseOrder {
            po_number: document_number_service::next("purchase_order").await?,
            supplier_id: header.supplier_id,
            branch_id: header.branch_id,
            status_id: status_id(Status::PO_DRAFT).await?,
            expected_date: header.expected_date,
            notes: header.notes.clone(),
            ai_generated: header.ai_generated,
            ai_summary: header.ai_summary.clone().map(PhpJson),
        })
        .await?;

        for line in lines {
            create!(PurchaseOrderItem {
                purchase_order_id: order.id,
                product_id: line.product_id,
                unit_id: line.unit_id,
                ordered_quantity: units(line.quantity)?,
                unit_cost: line.unit_cost.map(price).transpose()?,
                ai_recommended_quantity: line.ai_recommended_quantity.map(units).transpose()?,
                ai_reason: line.ai_reason.clone().map(PhpJson),
            })
            .await?;
        }

        audit_log::record(
            "purchase_order.created",
            &order,
            json!({
                "po_number": order.po_number,
                "supplier_id": order.supplier_id,
                "items_count": lines.len(),
            }),
        )
        .await?;
        if header.ai_generated {
            let recommended = lines.iter().filter(|line| line.ai_reason.as_ref().is_some_and(truthy));
            let mode = header.ai_summary.as_ref().and_then(|summary| summary.get("mode"));
            audit_log::record(
                "purchase_order.ai_recommended",
                &order,
                json!({
                    "po_number": order.po_number,
                    "mode": mode,
                    "ai_lines_count": recommended.count(),
                    "total_lines_count": lines.len(),
                }),
            )
            .await?;
        }

        Ok(order)
    })
    .await
}

/// Confirms a draft. A buyer must check every line first, above all those that Vellix AI filled in:
/// only a confirmed order can be sent to the supplier or received with a GRN.
pub async fn confirm(order: &mut PurchaseOrder, confirmed_by_user_id: u64) -> laravel::Result<()> {
    if !order.is_draft().await? {
        return Err(exceptions::runtime("Only draft purchase orders can be confirmed."));
    }
    if items_of(order).await?.is_empty() {
        return Err(exceptions::runtime(
            "Add at least one item before confirming this purchase order.",
        ));
    }

    update!(order {
        status_id: status_id(Status::PO_CONFIRMED).await?,
        confirmed_by: Some(confirmed_by_user_id),
        confirmed_at: Some(clock::now()),
    })
    .await?;
    // A loaded status is still the old one. Without it, the next check reads the new one.
    order.status = Default::default();

    audit_log::record(
        "purchase_order.confirmed",
        &*order,
        json!({ "po_number": order.po_number, "ai_generated": order.ai_generated }),
    )
    .await?;

    Ok(())
}

pub async fn send(order: &mut PurchaseOrder) -> laravel::Result<()> {
    if !order.is_confirmed().await? {
        return Err(exceptions::runtime("Only confirmed purchase orders can be sent."));
    }

    update!(order {
        status_id: status_id(Status::PO_SENT).await?
    })
    .await?;
    audit_log::record("purchase_order.sent", &*order, json!({ "po_number": order.po_number })).await?;

    Ok(())
}

/// The order as a WhatsApp message. The only markup is WhatsApp's own `*bold*`.
pub async fn whatsapp_message(order: &PurchaseOrder) -> laravel::Result<String> {
    let symbol = context::current().currency_symbol().await?;
    let money = |amount: f64| format!("{symbol}{}", php::number_format(amount, 2));
    let branch: Option<Branch> = lazy::one_with_trashed(order.branch.try_loaded(), order.branch_id).await?;

    let mut out = format!("*PURCHASE ORDER {}*\n", order.po_number);
    if let Some(branch) = branch {
        out += &format!("Branch: {}\n", branch.name);
    }
    if let Some(date) = order.expected_date {
        out += &format!("Expected date: {date}\n");
    }
    if let Some(notes) = order.notes.as_deref().filter(|notes| !php::blank(Some(notes))) {
        out += &format!("Notes: {notes}\n");
    }

    out += "\nItems:\n";
    let mut total = 0.0;
    for (index, item) in items_of(order).await?.iter().enumerate() {
        let cost = mixed::decimal(&item.unit_cost).unwrap_or(0.0);
        let ordered = php::float(item.ordered_quantity.clone());
        let line_total = cost * ordered;
        total += line_total;
        let product = item.product.as_ref();
        out += &format!(
            "{}. {} — {} × {} = {}\n",
            index + 1,
            product.map_or("Unknown product", |product| &product.name),
            quantity::format(ordered, item.unit.as_ref()),
            money(cost),
            money(line_total),
        );
    }
    out += &format!("\nTotal: {}\n", money(total));
    out += "\nPlease confirm this order. Thank you!";

    Ok(out)
}

/// The link that opens WhatsApp with the message, or `None` when the supplier has no phone number.
pub async fn whatsapp_link(order: &PurchaseOrder) -> laravel::Result<Option<String>> {
    let supplier: Option<Supplier> = lazy::one_with_trashed(order.supplier.try_loaded(), order.supplier_id).await?;
    let phone = supplier.and_then(|supplier| supplier.phone);

    match phone.filter(|phone| !php::blank(Some(phone))) {
        Some(phone) => Ok(Some(whats_app::link(&phone, &whatsapp_message(order).await?))),
        None => Ok(None),
    }
}

pub async fn cancel(order: &mut PurchaseOrder, reason: &str) -> laravel::Result<()> {
    let status = order.current_status().await?;
    if status.is_some_and(|status| status.code == Status::PO_RECEIVED) {
        return Err(exceptions::runtime(
            "A fully received purchase order cannot be cancelled.",
        ));
    }

    let notes = format!("{}\n[CANCELLED] {reason}", order.notes.as_deref().unwrap_or(""));
    update!(order {
        status_id: status_id(Status::PO_CANCELLED).await?,
        notes: Some(php::trim(&notes).to_owned()),
    })
    .await?;
    audit_log::record("purchase_order.cancelled", &*order, json!({ "reason": reason })).await?;

    Ok(())
}

/// Counts a confirmed GRN's goods, in base units by product id, towards the order.
pub async fn apply_grn_receipt(order: &mut PurchaseOrder, received: &BTreeMap<u64, f64>) -> laravel::Result<()> {
    for mut item in items_of(order).await? {
        let received = received.get(&item.product_id).copied().unwrap_or(0.0);
        if received > 0.0 {
            let received: Decimal = units(received)?;
            update!(item { received_quantity += received }).await?;
        }
    }

    // Read again, without what a caller had loaded.
    *order = PurchaseOrder::scoped().await?.find_or_fail(order.id).await?;
    let status = if order.is_fully_received().await? {
        Status::PO_RECEIVED
    } else {
        Status::PO_PARTIAL
    };
    update!(order {
        status_id: status_id(status).await?
    })
    .await?;
    audit_log::record("purchase_order.receipt_applied", &*order, json!({ "status": status })).await?;

    Ok(())
}

async fn items_of(order: &PurchaseOrder) -> laravel::Result<Vec<PurchaseOrderItem>> {
    PurchaseOrderItem::scoped()
        .await?
        .filter(PurchaseOrderItem::purchase_order_id.eq(order.id))
        .with((PurchaseOrderItem::product, PurchaseOrderItem::unit))
        .order_by(PurchaseOrderItem::id.asc())
        .get()
        .await
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_PURCHASE_ORDER, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no purchase order status \"{code}\".")))
}
