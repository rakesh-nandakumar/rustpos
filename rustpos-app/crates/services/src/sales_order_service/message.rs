//! An order as a WhatsApp message, for whoever prepares it.

use laravel::numeric::Decimal;

use crate::models::Branch;
use crate::models::customers::Customer;
use crate::models::lookups::Status;
use crate::models::people::SalesRep;
use crate::models::sales::{SalesOrder, SalesOrderItem};
use crate::support::{lazy, php, quantity};
use crate::tenancy::{Scoped, context};
use crate::{app_settings, whats_app};

/// The only markup is WhatsApp's own `*bold*`.
pub async fn whatsapp_message(order: &SalesOrder) -> laravel::Result<String> {
    let symbol = context::current().currency_symbol().await?;
    let money = |amount: &Decimal| format!("{symbol}{}", php::number_format(php::float(amount.clone()), 2));
    let is_positive = |amount: &Decimal| php::float(amount.clone()) > 0.0;

    let mut out = format!("*SALES ORDER {}*\n", order.order_number);
    let customer: Option<Customer> = lazy::one_with_trashed(order.customer.try_loaded(), order.customer_id).await?;
    if let Some(customer) = customer {
        out += &format!("Customer: {}", customer.business_name);
        if let Some(phone) = filled(Some(&customer.phone)) {
            out += &format!(" ({phone})");
        }
        out.push('\n');
    }
    let branch: Option<Branch> = lazy::one_with_trashed(order.branch.try_loaded(), order.branch_id).await?;
    if let Some(branch) = branch {
        out += &format!("Branch: {}\n", branch.name);
    }
    let rep: Option<SalesRep> = lazy::one(order.rep.try_loaded(), order.sales_rep_id).await?;
    if let Some(rep) = rep {
        out += &format!("Sales rep: {}\n", rep.full_name);
    }
    out += &format!("Order date: {}\n", order.order_date);
    if let Some(deadline) = order.deadline_date {
        out += &format!("*Delivery deadline: {deadline}*\n");
    }
    let status: Option<Status> = lazy::one(order.status.try_loaded(), order.status_id).await?;
    if let Some(status) = status {
        out += &format!("Status: {}\n", status.name);
    }

    out += "\nItems:\n";
    let items = SalesOrderItem::scoped()
        .await?
        .filter(SalesOrderItem::sales_order_id.eq(order.id))
        .with(SalesOrderItem::unit)
        .get()
        .await?;
    for (index, item) in items.iter().enumerate() {
        let name = if php::empty(Some(&item.product_name)) {
            "Item"
        } else {
            &item.product_name
        };
        out += &format!(
            "{}. {name} — {} × {} = {}\n",
            index + 1,
            quantity::format(php::float(item.quantity.clone()), item.unit.as_ref()),
            money(&item.unit_price),
            money(&item.line_total),
        );
        if let Some(description) = filled(item.custom_description.as_ref()) {
            out += &format!("   {description}\n");
        }
        if let Some(specification) = filled(item.custom_specification.as_ref()) {
            out += &format!("   Spec: {specification}\n");
        }
    }

    out += &format!("\nSubtotal: {}\n", money(&order.subtotal));
    if is_positive(&order.discount) {
        out += &format!("Discount: -{}\n", money(&order.discount));
    }
    if is_positive(&order.vat_total) {
        out += &format!("VAT: {}\n", money(&order.vat_total));
    }
    out += &format!("*Total: {}*\n", money(&order.net_total));
    if is_positive(&order.advance_paid) {
        out += &format!("Advance paid: {}\n", money(&order.advance_paid));
        out += &format!("Balance due: {}\n", money(&order.balance));
    }
    if let Some(note) = filled(order.note.as_ref()) {
        out += &format!("\nNote: {note}\n");
    }

    Ok(out)
}

/// The link that sends the message to the number or group in the settings, or `None` without one.
pub async fn whatsapp_link(order: &SalesOrder) -> laravel::Result<Option<String>> {
    match app_settings::sales_order_whatsapp_target().await? {
        Some(target) => Ok(whats_app::link_for_target(&target, &whatsapp_message(order).await?)),
        None => Ok(None),
    }
}

fn filled(text: Option<&String>) -> Option<&str> {
    text.map(String::as_str).filter(|text| php::filled(Some(text)))
}
