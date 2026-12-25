//! `App\Services\Returns\PosExchange`: goods of an earlier sale come back at the till, and what they
//! are worth pays towards the new goods on the bill.
//!
//! The return is only quoted while the bill is open: nothing is written, and the quote is held and
//! resumed with the bill. Checkout books it in the transaction that also makes the new sale, so
//! neither exists without the other. A return can't pay for two sales: its lines are checked again
//! under a lock on the old invoice, its request key works once, and
//! `returns.exchange_invoice_id` is unique.

use laravel::model::update;
use serde_json::{Value, json};

use super::open_invoices;
use super::returnable_sale::{self, Line};
use crate::form_rules::Rules;
use crate::models::lookups::{PaymentMethod, ReturnReason};
use crate::models::returns::{RefundMethod, ReturnDoc};
use crate::models::sales::{Invoice, PosSession};
use crate::return_service::is_request_key;
use crate::stock_columns::price;
use crate::support::json::truthy;
use crate::support::{exceptions, mixed, php, text};
use crate::tenancy::Scoped;
use crate::{audit_log, cash_movement_service, return_service};

/// Checks the shape of a staged exchange, in a checkout or a held bill. `prefix` is where it is in
/// the data, such as `exchange.`.
pub fn check(rules: &mut Rules<'_>, data: &Value, prefix: &str) {
    let path = |field: &str| format!("{prefix}{field}");
    rules.field(&path("invoice_id")).required().integer().min(1.0);
    rules.field(&path("lines")).required().array().max_items(200);
    rules.field(&path("reason_code")).nullable().text().max(40.0);
    rules.field(&path("note")).nullable().text().max(500.0);
    rules.field(&path("add_back_to_stock")).nullable().boolean();
    rules.field(&path("in_return_box")).nullable().boolean();
    rules.field(&path("stock_reason")).nullable().text().max(500.0);
    rules
        .field(&path("request_key"))
        .nullable()
        .text()
        .check("format is invalid", |key| is_request_key(&mixed::text(key)));
    for field in ["amount", "cash_back"] {
        // `cash_back` is what the cashier agreed to give back in cash. Only a checkout has it.
        rules
            .field(&path(field))
            .nullable()
            .numeric()
            .min(0.0)
            .max(99_999_999.99);
        if field == "cash_back" {
            rules.field(&path("cash_back_password")).nullable().text().max(20.0);
        }
    }
    // Laravel checks the rules of a list's items after all the other rules.
    let count = crate::support::json::get(data, &path("lines"))
        .and_then(Value::as_array)
        .map_or(0, Vec::len);
    for index in 0..count {
        let path = path(&format!("lines.{index}.invoice_item_id"));
        rules.field(&path).label(&path).required().integer().min(1.0);
    }
    for index in 0..count {
        let path = path(&format!("lines.{index}.quantity"));
        rules
            .field(&path)
            .label(&path)
            .required()
            .numeric()
            .min(0.0001)
            .max(1_000_000.0);
    }
}

/// Checks a return against its sale and says what it is worth, without writing anything. The
/// branch of the sale has to be the current one.
pub async fn quote(request: &Value) -> laravel::Result<Value> {
    let mut rules = Rules::new(request);
    check(&mut rules, request, "");
    let problems = rules.messages();
    if !problems.is_empty() {
        return refuse(problems.join(" "));
    }

    let invoice = open_invoices()
        .await?
        .find(mixed::id(&request["invoice_id"]).unwrap_or(0))
        .await?;
    let Some(invoice) = invoice else {
        return refuse("The sale this exchange returns goods from is not one of this branch's, or it was cancelled.");
    };
    let sale = returnable_sale::payload(&invoice).await?;

    let reason = match &request["reason_code"] {
        code if mixed::blank(code) => None,
        code => {
            let reason = ReturnReason::scoped()
                .await?
                .filter(ReturnReason::is_active.eq(true))
                .filter(text::eq("return_reasons.code", &mixed::text(code))?)
                .first()
                .await?;
            if reason.is_none() {
                return refuse("That return reason is no longer in use. Choose another.");
            }

            reason
        }
    };
    let note = mixed::text(&request["note"]);
    let note = php::trim(&note);
    if reason.as_ref().is_some_and(|reason| reason.requires_note) && note.is_empty() {
        return refuse("This reason needs a note saying what it is.");
    }

    let is_damaged = reason.as_ref().is_some_and(|reason| reason.triggers_damage);
    let wants_stock = request["add_back_to_stock"].is_null() || truthy(&request["add_back_to_stock"]);
    let is_restocked = !is_damaged && wants_stock;
    let is_in_box = !is_damaged && !is_restocked;
    let stock_reason = mixed::text(&request["stock_reason"]);
    let stock_reason = php::trim(&stock_reason);
    if is_in_box && stock_reason.is_empty() {
        return refuse("Explain why the goods are not being added back to stock.");
    }

    let lines = quoted_lines(request, &sale.lines, &invoice.invoice_number)?;
    let sum: f64 = lines.iter().map(|line| mixed::float(&line["amount"])).sum();
    let total = php::round(sum, 2);
    // Never more than the sale brought in, less what earlier returns gave back.
    let amount = php::round(total.min(sale.refundable), 2);
    if amount <= 0.001 {
        return refuse(format!(
            "Nothing was paid on {} that these goods could give back, so there is nothing to exchange them for.",
            invoice.invoice_number
        ));
    }

    Ok(json!({
        "invoice_id": invoice.id,
        "invoice_number": invoice.invoice_number,
        "customer": sale.customer,
        "lines": lines,
        "total": total,
        "amount": amount,
        "reason_code": reason.as_ref().map(|reason| &reason.code),
        "reason": reason.as_ref().map(|reason| &reason.name),
        "note": (!note.is_empty()).then_some(note),
        "add_back_to_stock": is_restocked,
        "in_return_box": is_in_box,
        "damaged": is_damaged,
        "stock_reason": is_in_box.then_some(stock_reason),
        "request_key": request["request_key"],
    }))
}

fn quoted_lines(request: &Value, returnable: &[Line], invoice_number: &str) -> laravel::Result<Vec<Value>> {
    let mut seen = Vec::new();
    let mut lines = Vec::new();
    for asked in crate::support::json::values(&request["lines"]).unwrap_or_default() {
        let id = mixed::id(&asked["invoice_item_id"]).unwrap_or(0);
        let Some(source) = returnable.iter().find(|line| line.invoice_item_id == id) else {
            return refuse(format!("One of the returned lines is not on invoice {invoice_number}."));
        };
        let name = &source.name;
        if seen.contains(&id) {
            return refuse(format!("“{name}” is listed twice in the exchange."));
        }
        seen.push(id);

        let quantity = php::round(mixed::float(&asked["quantity"]), 4);
        if quantity > source.returnable + 0.000001 {
            return refuse(if source.returnable > 0.0 {
                format!(
                    "Only {} of “{name}” can still come back on {invoice_number}.",
                    short_number(source.returnable)
                )
            } else {
                format!("“{name}” on {invoice_number} has already been returned in full.")
            });
        }

        lines.push(json!({
            "invoice_item_id": id,
            "product_id": source.product_id,
            "name": name,
            "unit": source.unit,
            "quantity": quantity,
            "unit_price": source.unit_price,
            "amount": source.amount(quantity),
        }));
    }

    Ok(lines)
}

/// Books the return of a [`quote`]. Only checkout calls it, in the transaction that also makes the
/// new sale.
pub async fn book(quote: &Value, branch_id: u64, session_id: Option<u64>) -> laravel::Result<ReturnDoc> {
    // The refund method takes its name from this payment method, so that has to exist first.
    PaymentMethod::exchange().await?;

    let invoice = Invoice::scoped()
        .await?
        .find_or_fail(mixed::id(&quote["invoice_id"]).unwrap_or(0))
        .await?;
    let header = json!({
        "request_key": quote["request_key"],
        "customer_id": invoice.customer_id,
        "branch_id": branch_id,
        "pos_session_id": session_id,
        "refund_method": RefundMethod::EXCHANGE,
        "note": quote["note"],
    });
    let lines: Vec<Value> = crate::support::json::values(&quote["lines"])
        .unwrap_or_default()
        .into_iter()
        .map(|line| {
            json!({
                "invoice_id": invoice.id,
                "invoice_item_id": mixed::id(&line["invoice_item_id"]).unwrap_or(0),
                "product_id": line["product_id"],
                "quantity": mixed::float(&line["quantity"]),
                "unit_price": mixed::float(&line["unit_price"]),
                "paid_total": mixed::float(&line["amount"]),
                "return_reason_code": quote["reason_code"],
                "is_add_back_to_stock": truthy(&quote["add_back_to_stock"]),
                "is_in_return_box": truthy(&quote["in_return_box"]),
                "reason_note": quote["stock_reason"],
            })
        })
        .collect();

    // A key that was used before gives back the return it made. That one has already paid for a sale.
    let (return_doc, is_new) = return_service::create_once(&header, &lines, None).await?;
    if !is_new || return_doc.exchange_invoice_id.is_some() {
        return refuse(
            "This exchange was already used on another sale. Remove it from the bill and take the return again.",
        );
    }

    Ok(return_doc)
}

/// Gives back in cash, out of this shift's drawer, what the new goods didn't cover. The caller has
/// checked the approval and locked the shift.
pub async fn give_cash_back(return_doc: &mut ReturnDoc, session: &PosSession, amount: f64) -> laravel::Result<()> {
    let amount = php::round(amount, 2);
    cash_movement_service::record_refund_cash(return_doc, session, amount).await?;

    update!(return_doc {
        exchange_cash_back: price(amount)?
    })
    .await
}

/// Ties the booked return to the sale that it paid towards.
pub async fn link(
    return_doc: &mut ReturnDoc,
    invoice: &Invoice,
    amount: f64,
    approver: Option<&str>,
) -> laravel::Result<()> {
    update!(return_doc {
        exchange_invoice_id: invoice.id
    })
    .await?;

    let mut recorded = json!({
        "reference": return_doc.return_number,
        "invoice": invoice.invoice_number,
        "amount": php::float_to_string(php::round(amount, 2)),
    });
    let cash_back = mixed::decimal(&return_doc.exchange_cash_back).unwrap_or(0.0);
    let cash_back = php::round(cash_back, 2);
    if cash_back > 0.0 {
        recorded["cash_back"] = php::float_to_string(cash_back).into();
        recorded["approver"] = approver.into();
    }
    audit_log::record("return.exchanged", &*return_doc, recorded).await?;

    Ok(())
}

/// `rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.')`.
fn short_number(value: f64) -> String {
    php::number_format_with(value, 4, ".", "")
        .trim_end_matches('0')
        .trim_end_matches('.')
        .to_owned()
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
