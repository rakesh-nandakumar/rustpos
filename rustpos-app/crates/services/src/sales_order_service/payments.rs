//! The advances of an order. Cash goes into the drawer of this device's till when it's taken, so
//! the order's invoice doesn't count it again.

use laravel::model::{create, update};
use laravel::time::tz::TimeZone;
use serde_json::{Map, Value, json};

use super::{assert_advances_within_total, recalculate, refresh, refuse, text};
use crate::form_rules::optional_date;
use crate::models::lookups::{PaymentMethod, Status};
use crate::models::returns::CreditNote;
use crate::models::sales::{CashMovement, Invoice, PosSession, SalesOrder, SalesOrderPayment, Till};
use crate::stock_columns::price;
use crate::support::json::{PhpJson, encode, truthy};
use crate::support::{clock, lazy, mixed, php, shared};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::{audit_log, cash_movement_service, payment_service, pos_session_service};

/// Takes a payment on an order. If the order is already invoiced, it pays the invoice.
pub async fn record_payment(order: &mut SalesOrder, payment: &Value, device_till: Option<u64>) -> laravel::Result<()> {
    if order.is_cancelled().await? {
        return refuse(format!(
            "Order {} is cancelled and cannot accept a payment.",
            order.order_number
        ));
    }
    let Some(method) = PaymentMethod::find_active_by_code(&mixed::text(&payment["method"])).await? else {
        return refuse("That payment method is not available.");
    };
    if let Some(problem) = PaymentMethod::validate_required_fields(&method.code, payment).await? {
        return refuse(problem);
    }
    let amount = amount_of(payment);
    if amount <= 0.001 {
        return refuse("A payment needs an amount greater than zero.");
    }
    assert_credit_note_usable(order, payment, amount).await?;
    // The desk has no place to give a file, so it isn't asked for one.
    let missing = method
        .own_fields()
        .iter()
        .filter(|field| field["type"] != "file" && truthy(&field["required"]))
        .find_map(|field| method.missing_field(field, &payment["custom_fields"]));
    if let Some(problem) = missing {
        return refuse(problem);
    }

    shared::transaction(async |_| {
        let (row, movement) = take(order, payment, amount, device_till).await?;
        let mut invoice: Option<Invoice> = lazy::one_with_trashed(None, order.converted_invoice_id).await?;
        if let Some(invoice) = invoice.as_mut().filter(|invoice| invoice.deleted_at.is_none()) {
            Box::pin(payment_service::settle_invoice(invoice, &[split(&row)])).await?;
        }
        recalculate(order).await?;
        assert_advances_within_total(order)?;

        let mut context = json!({
            "reference": order.order_number,
            "method": payment["method"],
            "amount": format!("Rs. {}", php::number_format(amount, 2)),
            "invoice": invoice.map(|invoice| invoice.invoice_number),
            "till": till_name(movement.as_ref()).await?,
        });
        drop_nulls(&mut context);
        audit_log::record("sales_order.payment_added", &*order, context).await?;

        refresh(order).await
    })
    .await
}

/// Deletes a payment that was entered by mistake, and takes its cash out of the drawer again.
pub async fn void_payment(
    order: &mut SalesOrder,
    payment: &mut SalesOrderPayment,
    device_till: Option<u64>,
) -> laravel::Result<()> {
    if payment.sales_order_id != order.id {
        return refuse("That payment does not belong to this order.");
    }
    if payment.deleted_at.is_some() {
        return refuse("That payment is already deleted.");
    }
    if order.is_cancelled().await? {
        return refuse(format!(
            "Order {} is cancelled and its payments cannot be changed.",
            order.order_number
        ));
    }
    if order.is_converted() {
        return refuse(
            "This order is already invoiced — a payment banked on its invoice cannot be deleted. Adjust the invoice \
             instead.",
        );
    }

    shared::transaction(async |_| {
        remove(order, payment, device_till).await?;
        recalculate(order).await?;
        audit_log::record(
            "sales_order.payment_voided",
            &*order,
            json!({
                "reference": order.order_number,
                "method": payment.method,
                "amount": format!("Rs. {}", php::number_format(php::float(payment.amount.clone()), 2)),
            }),
        )
        .await?;

        refresh(order).await
    })
    .await
}

/// Makes the payments of an order those of its form, and returns the new ones. One that is still
/// there unchanged keeps its row and its cash.
pub(super) async fn sync(
    order: &SalesOrder,
    payments: &[Value],
    device_till: Option<u64>,
) -> laravel::Result<Vec<SalesOrderPayment>> {
    let mut unmatched = payments_of(order).await?;
    let mut created = Vec::new();
    for payment in payments {
        let amount = amount_of(payment);
        if amount <= 0.001 {
            continue;
        }
        assert_credit_note_usable(order, payment, amount).await?;

        let sent = fingerprint(payment);
        let Some(index) = unmatched.iter().position(|saved| fingerprint(&stored(saved)) == sent) else {
            created.push(take(order, payment, amount, device_till).await?.0);
            continue;
        };
        let mut saved = unmatched.remove(index);
        let received = mixed::text(&payment["received_at"]);
        let received_on: String = received.chars().take(10).collect();
        if !php::empty(Some(&received)) && saved.received_at.map(|date| date.to_string()) != Some(received_on) {
            update!(saved {
                received_at: optional_date(&payment["received_at"])?,
            })
            .await?;
        }
    }

    for mut payment in unmatched {
        remove(order, &mut payment, device_till).await?;
    }

    Ok(created)
}

/// The payments that the invoice took must all still be there, unchanged. New ones may join them.
pub(super) async fn assert_none_changed(order: &SalesOrder, payments: &[Value]) -> laravel::Result<()> {
    let mut sent: Vec<String> = payments
        .iter()
        .filter(|payment| amount_of(payment) > 0.001)
        .map(fingerprint)
        .collect();
    for saved in payments_of(order).await? {
        if php::float(saved.amount.clone()) <= 0.001 {
            continue;
        }
        let saved = fingerprint(&stored(&saved));
        let Some(index) = sent.iter().position(|sent| *sent == saved) else {
            return refuse(
                "This order is already invoiced — a payment that was banked on its invoice cannot be changed or \
                 removed. Payments can only be added.",
            );
        };
        sent.remove(index);
    }

    Ok(())
}

/// The payment as [`payment_service::settle_invoice`] takes it.
pub(super) fn split(payment: &SalesOrderPayment) -> Value {
    let mut split = json!({
        "method": payment.method,
        "amount": php::float(payment.amount.clone()),
        "reference": payment.reference,
        "cheque_number": payment.cheque_number,
        "cheque_bank": payment.cheque_bank,
        "cheque_branch_code": payment.cheque_branch,
        "cheque_date": payment.cheque_date.map(|date| date.to_string()),
        "credit_note_id": payment.credit_note_id,
        "custom_fields": payment.custom_fields,
    });
    drop_nulls(&mut split);

    split
}

pub(super) async fn payments_of(order: &SalesOrder) -> laravel::Result<Vec<SalesOrderPayment>> {
    SalesOrderPayment::scoped()
        .await?
        .filter(SalesOrderPayment::sales_order_id.eq(order.id))
        .get()
        .await
}

/// Records a payment in the open shift of this device's till.
async fn take(
    order: &SalesOrder,
    payment: &Value,
    amount: f64,
    device_till: Option<u64>,
) -> laravel::Result<(SalesOrderPayment, Option<CashMovement>)> {
    let branch_id = order.branch_id.unwrap_or_default();
    let session = pos_session_service::require_device_session(device_till, branch_id).await?;
    let session = pos_session_service::lock_cashier_open(session.id).await?;

    // PHP also passes who took it, but `created_by` isn't fillable there, so it's never saved.
    let mut row = create!(SalesOrderPayment {
        sales_order_id: order.id,
        method: mixed::text(&payment["method"]),
        amount: price(amount)?,
        reference: text(&payment["reference"]),
        cheque_number: text(&payment["cheque_number"]),
        cheque_bank: text(&payment["cheque_bank"]),
        cheque_branch: text(&payment["cheque_branch"]),
        cheque_date: optional_date(&payment["cheque_date"])?,
        credit_note_id: mixed::id(&payment["credit_note_id"]),
        custom_fields: Some(&payment["custom_fields"])
            .filter(|fields| !fields.is_null())
            .cloned()
            .map(PhpJson),
        received_at: Some(optional_date(&payment["received_at"])?.unwrap_or_else(clock::today)),
    })
    .await?;
    if !row.is_cash() {
        return Ok((row, None));
    }

    let invoice: Option<Invoice> = lazy::one_with_trashed(None, order.converted_invoice_id).await?;
    let note = match invoice {
        Some(invoice) => format!("Order {} payment ({})", order.order_number, invoice.invoice_number),
        None => format!("Order {} advance", order.order_number),
    };
    let movement = cash_movement_service::record_order_cash(order, &session, amount, Some(&note)).await?;
    update!(row {
        cash_movement_id: Some(movement.id),
    })
    .await?;

    Ok((row, Some(movement)))
}

/// Removes a payment. While the shift that took its cash is open, the cash movement goes too. After
/// that, the cash leaves the drawer of this device's shift.
async fn remove(order: &SalesOrder, payment: &mut SalesOrderPayment, device_till: Option<u64>) -> laravel::Result<()> {
    let movement: Option<CashMovement> = lazy::one(None, payment.cash_movement_id).await?;
    if let Some(movement) = movement {
        let session = PosSession::everywhere().await?.find(movement.pos_session_id).await?;
        let is_open = match &session {
            Some(session) => session.is_cashier_open().await?,
            None => false,
        };
        if is_open {
            pos_session_service::lock_cashier_open(movement.pos_session_id).await?;
            movement.delete().await?;
        } else {
            let branch_id = order.branch_id.unwrap_or_default();
            let session = pos_session_service::require_device_session(device_till, branch_id).await?;
            let session = pos_session_service::lock_cashier_open(session.id).await?;
            let amount = php::float(movement.amount.clone());
            cash_movement_service::record_order_cash_reversal(order, &session, amount).await?;
        }
    }

    payment.trash().await
}

/// Checks the credit note that a payment names, if any: it must be the customer's own, issued, and
/// have enough left.
async fn assert_credit_note_usable(order: &SalesOrder, payment: &Value, amount: f64) -> laravel::Result<()> {
    if !truthy(&payment["credit_note_id"]) {
        return Ok(());
    }
    let Some(customer_id) = order.customer_id else {
        return refuse("An order needs a customer before a credit note can be applied.");
    };

    let note: Option<CreditNote> = lazy::one(None, mixed::id(&payment["credit_note_id"])).await?;
    let Some(note) = note.filter(|note| note.customer_id == Some(customer_id)) else {
        return refuse("That credit note does not belong to this order's customer.");
    };
    let status: Option<Status> = lazy::one(None, note.status_id).await?;
    if status.is_none_or(|status| status.code != Status::ISSUED) {
        return refuse("That credit note is not available to apply.");
    }
    let remaining = note.remaining_amount();
    if amount > remaining + 0.001 {
        return refuse(format!(
            "Credit note {} only has Rs. {} left; Rs. {} was entered.",
            note.cn_number,
            php::number_format(remaining, 2),
            php::number_format(amount, 2)
        ));
    }

    Ok(())
}

/// What makes a payment the same payment: everything but the day it was received.
fn fingerprint(payment: &Value) -> String {
    let text = |key: &str| {
        let text = payment[key].as_str().map(php::trim);

        text.filter(|text| !text.is_empty())
    };
    let cheque_date: Option<String> = text("cheque_date").map(|date| date.chars().take(10).collect());

    let decoded = payment["custom_fields"]
        .as_str()
        .and_then(|fields| serde_json::from_str::<Value>(fields).ok());
    let mut fields: Vec<(String, Value)> = match decoded.as_ref().unwrap_or(&payment["custom_fields"]) {
        Value::Object(map) => map.iter().map(|(key, value)| (key.clone(), value.clone())).collect(),
        Value::Array(items) => {
            let items = items.iter().enumerate();
            items.map(|(index, value)| (index.to_string(), value.clone())).collect()
        }
        _ => Vec::new(),
    };
    fields.retain(|(_, value)| !value.is_null() && *value != "");
    fields.sort_by(|(left, _), (right, _)| left.cmp(right));
    let fields: Map<String, Value> = fields.into_iter().collect();

    encode(&json!({
        "method": text("method"),
        "amount": php::number_format_with(amount_of(payment), 2, ".", ""),
        "reference": text("reference"),
        "credit_note_id": mixed::id(&payment["credit_note_id"]),
        "cheque_number": text("cheque_number"),
        "cheque_bank": text("cheque_bank"),
        "cheque_branch": text("cheque_branch"),
        "cheque_date": cheque_date,
        "custom_fields": (!fields.is_empty()).then_some(fields),
    }))
}

/// `$payment->toArray()`, for [`fingerprint`]. Laravel writes a date as its midnight in UTC, so east
/// of there it's the day before, and a form that sends the real cheque date doesn't match it.
fn stored(payment: &SalesOrderPayment) -> Value {
    let cheque_date = payment.cheque_date.map(|date| {
        let midnight = TimeZone::UTC.to_datetime(clock::instant(date.at(0, 0, 0, 0)));

        midnight.date().to_string()
    });

    json!({
        "method": payment.method,
        "amount": payment.amount.round(2).to_string(),
        "reference": payment.reference,
        "credit_note_id": payment.credit_note_id,
        "cheque_number": payment.cheque_number,
        "cheque_bank": payment.cheque_bank,
        "cheque_branch": payment.cheque_branch,
        "cheque_date": cheque_date,
        "custom_fields": payment.custom_fields,
    })
}

/// The till whose drawer took the cash.
async fn till_name(movement: Option<&CashMovement>) -> laravel::Result<Option<String>> {
    let session: Option<PosSession> = lazy::one(None, movement.map(|movement| movement.pos_session_id)).await?;
    let Some(session) = session else {
        return Ok(None);
    };

    // The till of a session that the user sees may still be another branch's, or deleted.
    Till::scoped_without(Without {
        branch: true,
        soft_deletes: true,
        ..Without::default()
    })
    .await?
    .filter(Till::id.eq(session.till_id))
    .value(Till::name)
    .await
}

fn amount_of(payment: &Value) -> f64 {
    php::round(mixed::float(&payment["amount"]), 2)
}

/// `array_filter($values, fn ($value) => $value !== null)`.
pub(super) fn drop_nulls(values: &mut Value) {
    if let Some(map) = values.as_object_mut() {
        map.retain(|_, value| !value.is_null());
    }
}
