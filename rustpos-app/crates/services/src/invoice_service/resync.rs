//! Writes the invoice of a sales order again, after the order was edited.

use std::collections::BTreeMap;

use laravel::model::{create, update};
use laravel::numeric::Decimal;
use serde_json::json;

use super::{refresh, refuse};
use crate::models::catalog::Product;
use crate::models::returns::ReturnItem;
use crate::models::sales::{Invoice, InvoiceItem, SalesOrder, SalesOrderItem};
use crate::stock_columns::{cost, price};
use crate::support::{php, shared};
use crate::tenancy::Scoped;
use crate::{audit_log, invoice_cost_service, payment_service, vat_settings};

/// Lines that are the same goods in the same unit.
type Key = (String, Option<u64>);

/// Rebuilds the invoice's lines and totals from its order. The payments and the stock movements
/// stay as they were when the order was invoiced, so the order can't become worth less than what
/// was paid on it.
pub async fn resync_from_sales_order(invoice: &mut Invoice, order: &SalesOrder) -> laravel::Result<()> {
    let items = SalesOrderItem::scoped()
        .await?
        .filter(SalesOrderItem::sales_order_id.eq(order.id))
        .get()
        .await?;
    let total = |column: fn(&SalesOrderItem) -> &Decimal| php::round(sum(items.iter().map(column)), 2);
    let subtotal = total(|item| &item.gross_total);
    let line_discounts = total(|item| &item.discount_amount);
    let vat_total = total(|item| &item.vat_amount);

    // The order's own discount. Those of its lines are on the lines.
    let order_discount = php::round(php::float(order.discount.clone()) - line_discounts, 2);
    let discount = php::round(line_discounts + order_discount, 2);
    let net_total = php::round((subtotal - discount + vat_total).max(0.0), 2);
    let paid = php::float(invoice.paid_amount.clone());
    if net_total < paid - 0.001 {
        return refuse(format!(
            "This order was paid Rs. {} but is now worth only Rs. {}. The invoice cannot be edited below what was \
             banked — settle the excess with a credit note first.",
            php::number_format(paid, 2),
            php::number_format(net_total, 2)
        ));
    }

    shared::transaction(async |_| {
        let mut originals: BTreeMap<Key, Vec<InvoiceItem>> = BTreeMap::new();
        for line in items_of(invoice).await? {
            let key = (goods(line.product_id, &line.product_name), line.unit_id);
            originals.entry(key).or_default().push(line);
        }
        let products = Product::scoped()
            .await?
            .filter(Product::id.is_in(items.iter().filter_map(|item| item.product_id)))
            .get()
            .await?;
        let base_unit = |item: &SalesOrderItem| {
            let product = products.iter().find(|product| Some(product.id) == item.product_id);

            product.and_then(|product| product.base_unit_id)
        };
        let key = |item: &SalesOrderItem| {
            let unit_id = item.unit_id.or_else(|| base_unit(item));

            (goods(item.product_id, &item.product_name), unit_id)
        };

        let has_returns = ReturnItem::scoped()
            .await?
            .filter(ReturnItem::from_active_return().await?)
            .filter(ReturnItem::invoice_id.eq(invoice.id))
            .exists()
            .await?;
        if has_returns {
            let mut replacements: BTreeMap<Key, Vec<&SalesOrderItem>> = BTreeMap::new();
            for item in &items {
                replacements.entry(key(item)).or_default().push(item);
            }
            reprice(originals, &replacements).await?;
        } else {
            InvoiceItem::scoped()
                .await?
                .filter(InvoiceItem::invoice_id.eq(invoice.id))
                .delete()
                .await?;
            for item in &items {
                let key = key(item);
                let sold = originals.get(&key).map_or(&[][..], Vec::as_slice);
                copy(invoice, item, key.1, sold).await?;
            }
        }

        update!(invoice {
            subtotal: price(subtotal)?,
            vat_total: price(vat_total)?,
            total: price(php::round(subtotal + vat_total, 2))?,
            discount: price(discount)?,
            net_total: price(net_total)?,
            invoice_payable: price(net_total)?,
        })
        .await?;
        Box::pin(invoice_cost_service::capture_net_sales(invoice)).await?;
        Box::pin(payment_service::recompute_invoice_payment(invoice)).await?;

        audit_log::record(
            "sales_order.resynced",
            order,
            json!({
                "reference": order.order_number,
                "invoice": invoice.invoice_number,
                "total": php::float_to_string(net_total),
            }),
        )
        .await?;

        refresh(invoice).await
    })
    .await
}

/// Gives the lines of an invoice with returns their new prices. The lines themselves stay, because
/// the returns name them and take their costs from them.
async fn reprice(
    originals: BTreeMap<Key, Vec<InvoiceItem>>,
    replacements: &BTreeMap<Key, Vec<&SalesOrderItem>>,
) -> laravel::Result<()> {
    if !originals.keys().eq(replacements.keys()) {
        return refuse("Products on an invoice with returns cannot be replaced.");
    }

    for (lines, items) in originals.into_values().zip(replacements.values()) {
        let quantity = sum(lines.iter().map(|line| &line.quantity));
        if (quantity - sum(items.iter().map(|item| &item.quantity))).abs() > 0.000001 {
            return refuse("Quantities on an invoice with returns cannot be changed.");
        }
        let total = |column: fn(&SalesOrderItem) -> &Decimal| sum(items.iter().map(|item| column(item)));
        let unit_price = total(|item| &item.gross_total) / quantity.max(0.000001);
        let totals = [
            total(|item| &item.gross_total),
            total(|item| &item.line_total),
            total(|item| &item.vat_amount),
            total(|item| &item.discount_amount),
        ]
        .map(|total| php::round(total, 2));

        let mut remaining = totals;
        let count = lines.len();
        for (index, mut line) in lines.into_iter().enumerate() {
            let share = php::float(line.quantity.clone());
            let mut parts = [0.0; 4];
            for (part, (total, left)) in parts.iter_mut().zip(totals.iter().zip(&mut remaining)) {
                *part = if index + 1 == count {
                    *left
                } else {
                    php::round(total * share / quantity.max(0.000001), 2)
                };
                *left -= *part;
            }
            let [gross_total, line_total, vat_amount, discount_amount] = parts;
            update!(line {
                unit_price: price(unit_price)?,
                gross_total: price(gross_total)?,
                line_total: price(line_total)?,
                vat_amount: price(vat_amount)?,
                discount_amount: price(discount_amount)?,
            })
            .await?;
        }
    }

    Ok(())
}

/// Writes a line of the order as a line of the invoice. Its cost and net sales come from the lines
/// that were sold before, by quantity. It moves no stock.
async fn copy(
    invoice: &Invoice,
    item: &SalesOrderItem,
    unit_id: Option<u64>,
    sold: &[InvoiceItem],
) -> laravel::Result<()> {
    let sold_quantity = sum(sold.iter().map(|line| &line.quantity));
    let ratio = if sold_quantity > 0.0 {
        php::float(item.quantity.clone()) / sold_quantity
    } else {
        0.0
    };
    // Known only when it's known for every line that was sold.
    let share = |column: fn(&InvoiceItem) -> &Option<Decimal>| {
        let known: Option<Vec<&Decimal>> = sold.iter().map(|line| column(line).as_ref()).collect();

        known
            .filter(|known| !known.is_empty())
            .map(|known| cost(sum(known.into_iter()) * ratio))
            .transpose()
    };
    let has_lot = !item.is_custom && !item.is_unlisted;
    let vat_rate = if vat_settings::enabled().await? {
        php::float(item.vat_rate.clone())
    } else {
        0.0
    };

    create!(InvoiceItem {
        invoice_id: invoice.id,
        cogs_total: share(|line| &line.cogs_total)?,
        original_net_sales: share(|line| &line.original_net_sales)?,
        product_id: item.product_id,
        unit_id,
        is_unlisted: item.is_unlisted,
        main_category_id: item.main_category_id,
        sub_category_id: item.sub_category_id,
        stock_batch_id: item.stock_batch_id.filter(|_| has_lot),
        product_name: item.product_name.clone(),
        product_sku: item.product_sku.clone(),
        quantity: item.quantity.clone(),
        unit_price: item.unit_price.clone(),
        vat_rate: price(vat_rate)?,
        vat_amount: item.vat_amount.clone(),
        gross_total: item.gross_total.clone(),
        discount_type: item.discount_type.clone(),
        discount_value: item.discount_value.clone(),
        discount_amount: item.discount_amount.clone(),
        line_total: item.line_total.clone(),
    })
    .await?;

    Ok(())
}

async fn items_of(invoice: &Invoice) -> laravel::Result<Vec<InvoiceItem>> {
    InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await
}

fn goods(product_id: Option<u64>, name: &str) -> String {
    product_id.map_or_else(|| format!("custom-{name}"), |id| id.to_string())
}

fn sum<'a>(values: impl Iterator<Item = &'a Decimal>) -> f64 {
    values.map(|value| php::float(value.clone())).sum()
}
