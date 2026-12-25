//! Turns an order into its invoice, which sells the goods and takes over the advances.

use laravel::model::update;
use serde_json::{Value, json};

use super::payments::{drop_nulls, payments_of, split};
use super::{assert_open, items_of, refuse, status_id};
use crate::invoice_service::{self, InvoiceHeader};
use crate::models::lookups::Status;
use crate::models::sales::{Invoice, SalesOrder};
use crate::support::{clock, php, shared};
use crate::{audit_log, vat_settings};

/// Sells an order. The invoice prices the goods again by today's lots, so its total can differ from
/// what the order quoted; the order then takes over the invoice's totals.
pub async fn convert_to_invoice(order: &mut SalesOrder) -> laravel::Result<Invoice> {
    assert_open(order, "invoiced").await?;
    if order.customer_id.is_none() {
        return refuse("A sales order needs a customer before it can be invoiced.");
    }

    shared::transaction(async |_| {
        let vat_enabled = vat_settings::enabled().await?;
        let items = items_of(order).await?;
        let lines: Vec<Value> = items
            .iter()
            .map(|item| {
                let is_stocked = !item.is_custom && !item.is_unlisted;
                let vat_rate = if vat_enabled {
                    php::float(item.vat_rate.clone())
                } else {
                    0.0
                };
                let mut line = json!({
                    "product_id": item.product_id.filter(|_| is_stocked),
                    "unit_id": item.unit_id,
                    "is_unlisted": item.is_unlisted,
                    "main_category_id": item.main_category_id.filter(|_| item.is_unlisted),
                    "sub_category_id": item.sub_category_id.filter(|_| item.is_unlisted),
                    "product_name": item.product_name,
                    "product_sku": item.product_sku,
                    "quantity": php::float(item.quantity.clone()),
                    "unit_price": php::float(item.unit_price.clone()),
                    "batch_id": item.stock_batch_id.filter(|_| is_stocked),
                    "vat_rate": vat_rate,
                    "discount_type": item.discount_type,
                    "discount_value": php::float(item.discount_value.clone()),
                });
                drop_nulls(&mut line);

                line
            })
            .collect();
        let splits: Vec<Value> = payments_of(order).await?.iter().map(split).collect();
        let line_discounts: f64 = items.iter().map(|item| php::float(item.discount_amount.clone())).sum();

        let header = InvoiceHeader {
            channel: "sales_order".into(),
            branch_id: order.branch_id.unwrap_or_default(),
            customer_id: order.customer_id,
            delivery_address_id: order.delivery_address_id,
            sales_rep_id: order.sales_rep_id,
            // Only the order's own discount: those of the lines are on the lines.
            discount: php::round(php::float(order.discount.clone()) - line_discounts, 2),
            note: order.note.clone(),
            ..InvoiceHeader::default()
        };
        let invoice = Box::pin(invoice_service::create(&header, &lines, &splits, None)).await?;

        let quoted = php::float(order.net_total.clone());
        let invoiced = php::float(invoice.net_total.clone());
        update!(order {
            converted_invoice_id: Some(invoice.id),
            converted_at: Some(clock::now()),
            status_id: status_id(Status::SO_INVOICED).await?,
            payment_status_id: invoice.payment_status_id,
            subtotal: invoice.subtotal.clone(),
            vat_total: invoice.vat_total.clone(),
            discount: invoice.discount.clone(),
            net_total: invoice.net_total.clone(),
            advance_paid: invoice.paid_amount.clone(),
            balance: invoice.balance.clone(),
        })
        .await?;

        let mut context = json!({
            "reference": order.order_number,
            "invoice": invoice.invoice_number,
            "total": php::float_to_string(invoiced),
            "repriced_from": ((quoted - invoiced).abs() > 0.001).then(|| php::float_to_string(quoted)),
        });
        drop_nulls(&mut context);
        audit_log::record("sales_order.invoiced", &*order, context).await?;

        Ok(invoice)
    })
    .await
}
