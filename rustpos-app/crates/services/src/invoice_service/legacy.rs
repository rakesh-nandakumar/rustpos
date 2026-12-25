//! Invoices of the paper books, from before this system.

use laravel::model::create;
use laravel::time::civil::{DateTime, Time};
use serde_json::{Value, json};

use super::{refresh, refuse, status_id};
use crate::documents::legacy_invoice_totals::{self, FIXED};
use crate::form_rules::{any_date, unreadable_date};
use crate::models::catalog::Product;
use crate::models::lookups::Status;
use crate::models::sales::{Invoice, InvoiceItem};
use crate::stock_columns::{price, quantity};
use crate::support::{mixed, php, shared};
use crate::tenancy::Scoped;
use crate::{audit_log, document_number_service, payment_service};

/// Records an invoice of the paper books, on its own date and with its own number if it has one. It
/// moves no stock, and its lines are optional: without them the entered total stands alone. What
/// the customer had already settled becomes a payment, so that only the rest can be collected.
///
/// `header` is what the form sent. Its `discount` is an amount off the bill, before the
/// `bill_discounts`.
pub async fn create_legacy(header: &Value, lines: &[Value], settled_amount: f64) -> laravel::Result<Invoice> {
    shared::transaction(async |_| {
        let mut bill_discounts = header["bill_discounts"].as_array().cloned().unwrap_or_default();
        let discount = mixed::float(&header["discount"]);
        if discount > 0.0 {
            let row = json!({ "label": "Invoice discount", "type": FIXED, "value": discount });
            bill_discounts.insert(0, row);
        }
        let totals = legacy_invoice_totals::calculate(lines, &bill_discounts, mixed::float(&header["total"]));
        let net_total = totals.net_total;
        let settled = php::round(settled_amount.min(net_total), 2);
        if net_total <= 0.0 {
            return refuse("A legacy invoice must have a value greater than zero.");
        }

        let at = paper_time(header)?;
        let number = mixed::text(&header["invoice_number"]);
        let number = php::trim(&number);
        let mut invoice = create!(Invoice {
            uuid: "",
            invoice_number: if number.is_empty() {
                document_number_service::next("invoice").await?
            } else {
                number.to_owned()
            },
            branch_id: mixed::id(&header["branch_id"]),
            customer_id: mixed::id(&header["customer_id"]),
            channel: "legacy",
            is_legacy: true,
            order_status_id: status_id(Status::CTX_INVOICE_ORDER, Status::DELIVERED).await?,
            payment_status_id: status_id(Status::CTX_INVOICE_PAYMENT, Status::UNPAID).await?,
            subtotal: price(totals.subtotal)?,
            vat_total: price(0.0)?,
            total: price(totals.subtotal)?,
            discount: price(totals.discount)?,
            net_total: price(net_total)?,
            invoice_payable: price(net_total)?,
            paid_amount: price(0.0)?,
            balance: price(net_total)?,
            note: Some(&header["note"]).filter(|note| !note.is_null()).map(mixed::text),
            created_at: at,
            updated_at: at,
        })
        .await?;

        for (line, priced) in lines.iter().zip(&totals.lines) {
            let product_id = mixed::id(&line["product_id"]);
            let product = match product_id {
                Some(id) => Product::scoped().await?.find(id).await?,
                None => None,
            };
            create!(InvoiceItem {
                invoice_id: invoice.id,
                product_id,
                unit_id: mixed::id(&line["unit_id"]).or(product.and_then(|product| product.base_unit_id)),
                product_name: mixed::text(&line["product_name"]),
                quantity: quantity(mixed::float(&line["quantity"]))?,
                unit_price: price(mixed::float(&line["unit_price"]))?,
                vat_rate: price(0.0)?,
                vat_amount: price(0.0)?,
                gross_total: price(priced.gross_total)?,
                discount_type: priced.discount_type.map(str::to_owned),
                discount_value: price(priced.discount_value)?,
                discount_amount: price(priced.discount_amount)?,
                line_total: price(priced.line_total)?,
            })
            .await?;
        }

        if settled > 0.001 {
            refresh(&mut invoice).await?;
            payment_service::record_legacy_opening_settlement(&mut invoice, settled).await?;
        }

        audit_log::record(
            "invoice.legacy_created",
            &invoice,
            json!({
                "reference": invoice.invoice_number,
                "total": php::float_to_string(net_total),
                "already_settled": php::float_to_string(settled),
                "invoice_date": at.strftime("%Y-%m-%d %H:%M").to_string(),
                "line_discounts": php::float_to_string(totals.line_discount_total),
                // The invoice itself only keeps their sum.
                "bill_discounts": totals.bill_discounts,
            }),
        )
        .await?;
        refresh(&mut invoice).await?;

        Ok(invoice)
    })
    .await
}

/// The date of the paper invoice, at its time if that is known, or else at the start of the day.
fn paper_time(header: &Value) -> laravel::Result<DateTime> {
    let date = any_date(&header["invoice_date"]).ok_or_else(|| unreadable_date(&header["invoice_date"]))?;
    let time = mixed::text(&header["invoice_time"]);
    let time = php::trim(&time);
    if time.is_empty() {
        return Ok(date.at(0, 0, 0, 0));
    }
    let time = Time::strptime("%H:%M:%S", time)
        .or_else(|_| Time::strptime("%H:%M", time))
        .map_err(|_| unreadable_date(&header["invoice_time"]))?;

    Ok(date.to_datetime(time))
}
