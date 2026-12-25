//! `App\Services\SalesOrderService`: orders of customers, from the first quote to the invoice.
//!
//! An order quotes prices and takes advances. Only its invoice moves stock. `header`, `lines` and
//! `payments` are what the form sent, and `device_till` is the till that this device works on (see
//! [`pos_session_service`](crate::pos_session_service)): a payment is recorded in its open shift.

mod discounts;
mod invoicing;
mod lines;
mod message;
mod payments;

pub use invoicing::convert_to_invoice;
pub use message::{whatsapp_link, whatsapp_message};
pub use payments::{record_payment, void_payment};

use laravel::model::{create, update};
use laravel::numeric::Decimal;
use serde_json::{Value, json};

use crate::form_rules::optional_date;
use crate::models::Branch;
use crate::models::customers::Customer;
use crate::models::lookups::Status;
use crate::models::sales::{Invoice, SalesOrder, SalesOrderItem, SalesOrderPayment};
use crate::stock_columns::price;
use crate::support::json::truthy;
use crate::support::{clock, exceptions, lazy, mixed, php, shared};
use crate::tenancy::Scoped;
use crate::{
    app_settings, audit_log, customer_credit_limit_service, document_number_service, invoice_service, payment_service,
};

/// Creates an order with its advances. It becomes an invoice at once when the workspace is set to.
pub async fn create(
    header: &Value,
    lines: &[Value],
    payments: &[Value],
    device_till: Option<u64>,
) -> laravel::Result<SalesOrder> {
    if lines.is_empty() {
        return refuse("A sales order needs at least one line.");
    }
    discounts::assert_allowed(header, lines).await?;

    shared::transaction(async |_| {
        let status = &header["status_code"];
        let status = if status.is_null() {
            Status::SO_CONFIRMED.to_owned()
        } else {
            mixed::text(status)
        };
        let mut order = create!(SalesOrder {
            order_number: document_number_service::next("sales_order").await?,
            branch_id: mixed::id(&header["branch_id"]),
            customer_id: mixed::id(&header["customer_id"]),
            delivery_address_id: mixed::id(&header["delivery_address_id"]),
            sales_rep_id: mixed::id(&header["sales_rep_id"]),
            status_id: status_id(&status).await?,
            payment_status_id: payment_status_id(Status::UNPAID).await?,
            order_date: optional_date(&header["order_date"])?.unwrap_or_else(clock::today),
            deadline_date: optional_date(&header["deadline_date"])?,
            discount_type: text(&header["discount_type"]),
            discount_value: price(mixed::float(&header["discount_value"]))?,
            note: text(&header["note"]),
        })
        .await?;

        lines::sync(&order, lines).await?;
        payments::sync(&order, payments, device_till).await?;
        recalculate(&mut order).await?;
        assert_advances_within_total(&order)?;

        let customer: Option<Customer> = lazy::one_with_trashed(None, order.customer_id).await?;
        let balance = php::float(order.balance.clone());
        customer_credit_limit_service::assert_within_limit(customer.as_ref(), balance, false).await?;

        let branch: Option<Branch> = lazy::one_with_trashed(None, order.branch_id).await?;
        audit_log::record(
            "sales_order.created",
            &order,
            json!({
                "reference": order.order_number,
                "customer": customer.map(|customer| customer.business_name),
                "items": lines.len(),
                "custom_items": lines.iter().filter(|line| truthy(&line["is_custom"])).count(),
                "deadline": order.deadline_date.map(|date| date.to_string()),
                "total": two_places(&order.net_total),
                "branch": branch.map(|branch| branch.name),
            }),
        )
        .await?;

        if app_settings::sales_order_auto_invoice().await? {
            Box::pin(convert_to_invoice(&mut order)).await?;
        }
        refresh(&mut order).await?;

        Ok(order)
    })
    .await
}

/// Edits an order. One that is already invoiced keeps its branch, customer and payments; its
/// invoice gets the new lines, and payments can be added.
pub async fn update(
    order: &mut SalesOrder,
    header: &Value,
    lines: &[Value],
    payments: &[Value],
    device_till: Option<u64>,
) -> laravel::Result<()> {
    if order.is_cancelled().await? {
        return refuse(format!(
            "Order {} is cancelled and cannot be edited.",
            order.order_number
        ));
    }
    if lines.is_empty() {
        return refuse("A sales order needs at least one line.");
    }

    let is_converted = order.is_converted();
    if is_converted {
        assert_invoiced_edits(order, header, payments).await?;
    }
    let mut lines = lines.to_vec();
    let may_discount = discounts::assert_edits_allowed(order, header, &lines).await?;
    if !may_discount {
        discounts::keep_saved(order, &mut lines).await?;
    }

    shared::transaction(async |_| {
        let (discount_type, discount_value) = if may_discount {
            (
                text(&header["discount_type"]),
                price(mixed::float(&header["discount_value"]))?,
            )
        } else {
            (order.discount_type.clone(), order.discount_value.clone())
        };
        update!(order {
            branch_id: sent_or(&header["branch_id"], order.branch_id),
            customer_id: mixed::id(&header["customer_id"]),
            delivery_address_id: mixed::id(&header["delivery_address_id"]),
            sales_rep_id: mixed::id(&header["sales_rep_id"]),
            order_date: optional_date(&header["order_date"])?.unwrap_or(order.order_date),
            deadline_date: optional_date(&header["deadline_date"])?,
            discount_type,
            discount_value,
            note: text(&header["note"]),
        })
        .await?;

        lines::sync(order, &lines).await?;
        let added = payments::sync(order, payments, device_till).await?;
        recalculate(order).await?;
        assert_advances_within_total(order)?;

        if is_converted && let Some(mut invoice) = live_invoice(order).await? {
            Box::pin(invoice_service::resync_from_sales_order(&mut invoice, order)).await?;
            for payment in &added {
                Box::pin(payment_service::settle_invoice(
                    &mut invoice,
                    &[payments::split(payment)],
                ))
                .await?;
            }
        }

        audit_log::record(
            "sales_order.updated",
            &*order,
            json!({
                "reference": order.order_number,
                "items": lines.len(),
                "total": two_places(&order.net_total),
            }),
        )
        .await?;

        refresh(order).await
    })
    .await
}

/// The invoice took the branch, the customer and the payments of its order, so those stay.
async fn assert_invoiced_edits(order: &SalesOrder, header: &Value, payments: &[Value]) -> laravel::Result<()> {
    if sent_or(&header["branch_id"], order.branch_id) != order.branch_id {
        return refuse("This order is already invoiced — its branch cannot be changed.");
    }
    if sent_or(&header["customer_id"], order.customer_id) != order.customer_id {
        return refuse("This order is already invoiced — its customer cannot be changed.");
    }

    payments::assert_none_changed(order, payments).await
}

/// Works out the totals of an order from its lines and payments.
pub async fn recalculate(order: &mut SalesOrder) -> laravel::Result<()> {
    let items = items_of(order).await?;
    let total = |column: fn(&SalesOrderItem) -> &Decimal| {
        let sum: f64 = items.iter().map(|item| php::float(column(item).clone())).sum();

        php::round(sum, 2)
    };
    let subtotal = total(|item| &item.gross_total);
    let line_discounts = total(|item| &item.discount_amount);
    let vat_total = total(|item| &item.vat_amount);

    let order_discount = lines::discount(
        php::round(subtotal - line_discounts, 2),
        1.0,
        order.discount_type.as_deref(),
        php::float(order.discount_value.clone()),
    );
    let discount = php::round(line_discounts + order_discount, 2);
    let net_total = php::round((subtotal - discount + vat_total).max(0.0), 2);

    let paid: Option<Decimal> = SalesOrderPayment::scoped()
        .await?
        .filter(SalesOrderPayment::sales_order_id.eq(order.id))
        .sum(SalesOrderPayment::amount)
        .await?;
    let paid = php::round(paid.map_or(0.0, php::float), 2);
    let payment_status = if paid <= 0.001 {
        Status::UNPAID
    } else if paid + 0.001 >= net_total {
        Status::PAID
    } else {
        Status::PARTIAL
    };

    update!(order {
        subtotal: price(subtotal)?,
        vat_total: price(vat_total)?,
        discount: price(discount)?,
        net_total: price(net_total)?,
        advance_paid: price(paid)?,
        balance: price(php::round((net_total - paid).max(0.0), 2))?,
        payment_status_id: payment_status_id(payment_status).await?,
    })
    .await?;

    Ok(())
}

/// Moves an order to another status, except to and from invoiced: only its invoice does that.
pub async fn update_status(order: &mut SalesOrder, status_code: &str) -> laravel::Result<()> {
    if status_code == Status::SO_INVOICED && !order.is_converted() {
        return refuse("Convert the order into an invoice to mark it invoiced.");
    }
    if order.is_converted() && status_code != Status::SO_INVOICED {
        return refuse("This order has already been invoiced.");
    }

    let from: Option<Status> = lazy::one(order.status.try_loaded(), order.status_id).await?;
    update!(order {
        status_id: status_id(status_code).await?,
    })
    .await?;
    refresh(order).await?;

    let to: Option<Status> = lazy::one(None, order.status_id).await?;
    audit_log::record(
        "sales_order.status_changed",
        &*order,
        json!({
            "reference": order.order_number,
            "from": from.map(|status| status.name),
            "to": to.map(|status| status.name),
        }),
    )
    .await?;

    Ok(())
}

pub async fn cancel(order: &mut SalesOrder, reason: Option<&str>) -> laravel::Result<()> {
    assert_open(order, "cancelled").await?;

    update!(order {
        status_id: status_id(Status::SO_CANCELLED).await?,
    })
    .await?;
    audit_log::record(
        "sales_order.cancelled",
        &*order,
        json!({ "reference": order.order_number, "reason": reason }),
    )
    .await?;

    refresh(order).await
}

async fn assert_open(order: &SalesOrder, verb: &str) -> laravel::Result<()> {
    if order.is_converted() {
        return refuse(format!(
            "Order {} has already been invoiced and cannot be {verb}.",
            order.order_number
        ));
    }
    if order.is_cancelled().await? {
        return refuse(format!(
            "Order {} is cancelled and cannot be {verb}.",
            order.order_number
        ));
    }

    Ok(())
}

/// An invoice can never settle more than its order is worth.
fn assert_advances_within_total(order: &SalesOrder) -> laravel::Result<()> {
    let paid = php::float(order.advance_paid.clone());
    let net_total = php::float(order.net_total.clone());
    if paid > net_total + 0.001 {
        return refuse(format!(
            "Advance payments of Rs. {} exceed the order total of Rs. {}. Reduce the advances — an invoice can never \
             settle more than the order is worth.",
            php::number_format(paid, 2),
            php::number_format(net_total, 2)
        ));
    }

    Ok(())
}

async fn items_of(order: &SalesOrder) -> laravel::Result<Vec<SalesOrderItem>> {
    SalesOrderItem::scoped()
        .await?
        .filter(SalesOrderItem::sales_order_id.eq(order.id))
        .get()
        .await
}

/// The invoice of a converted order, unless it was deleted.
async fn live_invoice(order: &SalesOrder) -> laravel::Result<Option<Invoice>> {
    let invoice: Option<Invoice> = lazy::one_with_trashed(None, order.converted_invoice_id).await?;

    Ok(invoice.filter(|invoice| invoice.deleted_at.is_none()))
}

/// `$order->refresh()`.
async fn refresh(order: &mut SalesOrder) -> laravel::Result<()> {
    *order = SalesOrder::unscoped().find_or_fail(order.id).await?;

    Ok(())
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_SALES_ORDER, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("Unknown sales order status: {code}")))
}

async fn payment_status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_INVOICE_PAYMENT, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no invoice payment status \"{code}\".")))
}

/// `$value ?? null` for a text column.
fn text(value: &Value) -> Option<String> {
    (!value.is_null()).then(|| mixed::text(value))
}

/// `$value ?? $saved` for an id.
fn sent_or(value: &Value, saved: Option<u64>) -> Option<u64> {
    if value.is_null() { saved } else { mixed::id(value) }
}

/// A money column as PHP prints it.
fn two_places(amount: &Decimal) -> String {
    amount.round(2).to_string()
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
