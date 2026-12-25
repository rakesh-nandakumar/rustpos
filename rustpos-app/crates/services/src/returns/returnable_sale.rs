//! `App\Services\Returns\ReturnableSale`: one sale, read for returning against. It is found by what
//! is printed on it, and says for each line what is left to give back.
//!
//! The returns screens, the till's return panel and the scanner all use this answer.

use laravel::db::Builder;
use laravel::model::Relation;
use serde::Serialize;

use super::refund_options::{self, RefundOption};
use super::returned_quantity;
use crate::documents::invoice_code;
use crate::invoice_cost_service;
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::inventory::BarcodeLabel;
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::models::returns::{RefundMethod, ReturnDoc, ReturnItem};
use crate::models::sales::{Invoice, InvoiceItem};
use crate::support::{clock, lazy, php, text};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;

/// A line of a sale, and what is left of it to return.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Line {
    pub invoice_item_id: u64,
    pub product_id: Option<u64>,
    pub name: String,
    pub code: Option<String>,
    pub unit_id: Option<u64>,
    pub unit: Option<String>,
    pub quantity: f64,
    pub returned: f64,
    pub returnable: f64,
    pub unit_price: f64,
    /// What the customer paid for the whole line, after every discount and with VAT.
    pub paid_total: f64,
    pub paid_unit: f64,
    /// The line has no product, so a return of it puts nothing back into stock.
    pub is_unlisted: bool,
}

impl Line {
    /// What returning this much of the line is worth, to the cent.
    pub fn amount(&self, quantity: f64) -> f64 {
        amount_of(self.paid_total, self.quantity, quantity)
    }
}

/// `lineAmount()` for the parts of a line.
pub fn amount_of(paid_total: f64, sold: f64, quantity: f64) -> f64 {
    if sold <= 0.0 || quantity <= 0.0 {
        return 0.0;
    }

    php::round(paid_total * quantity / sold, 2)
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct PreviousReturn {
    pub return_number: String,
    pub returned_at: Option<String>,
    pub status: Option<String>,
    pub method: Option<String>,
    pub amount: f64,
    pub items: Vec<PreviousItem>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct PreviousItem {
    pub product: String,
    pub quantity: f64,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct ReturnableSale {
    pub invoice_id: u64,
    pub invoice_number: String,
    pub reference: Option<String>,
    pub branch_id: Option<u64>,
    pub sold_at: Option<String>,
    pub customer_id: Option<u64>,
    pub customer: Option<String>,
    pub has_customer: bool,
    pub net_total: f64,
    pub paid_amount: f64,
    pub already_refunded: f64,
    /// The most that can be given back: what was paid, less what earlier returns gave back.
    pub refundable: f64,
    pub lines: Vec<Line>,
    /// How this sale can be refunded as it is. Naming its customer changes the answer.
    pub refunds: Vec<RefundOption>,
    pub credit_note_allowed: bool,
    pub previous_returns: Vec<PreviousReturn>,
}

/// The sold product that a barcode, a SKU or a label names. Labels count even when their lot or
/// serial can't be sold any more.
pub async fn product_by_code(code: &str) -> laravel::Result<Option<Product>> {
    let code = php::trim(code);
    if code.is_empty() {
        return Ok(None);
    }

    for column in ["products.barcode", "products.sku"] {
        let found = sold().await?.filter(text::eq(column, code)?).first().await?;
        if found.is_some() {
            return Ok(found);
        }
    }

    let labelled: Option<u64> = BarcodeLabel::scoped_without(Without {
        branch: true,
        soft_deletes: true,
        ..Without::default()
    })
    .await?
    .filter(text::eq("barcode_labels.code", code)?)
    .value(BarcodeLabel::product_id)
    .await?;
    match labelled {
        Some(product_id) => sold().await?.filter(Product::id.eq(product_id)).first().await,
        None => Ok(None),
    }
}

/// Every product on an invoice, deleted or not.
pub async fn sold() -> laravel::Result<Builder<Product>> {
    let was_sold = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice.exists_where(Invoice::visible().await?))
        .select_column(InvoiceItem::product_id);

    Ok(Product::with_trashed().await?.filter(Product::id.is_in(was_sold)))
}

/// The sale that a scanned or typed code names: its invoice number, the till's bill number, or the
/// number of a paper bill.
pub async fn by_code(code: &str) -> laravel::Result<Option<Invoice>> {
    let code = php::trim(code);
    if code.is_empty() {
        return Ok(None);
    }

    for (column, value) in invoice_code::candidates(Some(code)) {
        let found = Invoice::scoped()
            .await?
            .filter(text::eq(&format!("invoices.{column}"), &value)?)
            .first()
            .await?;
        if found.is_some() {
            return Ok(found);
        }
    }

    Invoice::scoped()
        .await?
        .filter(text::eq("invoices.physical_reference", code)?)
        .first()
        .await
}

/// All that a screen needs to put a return of this sale together.
pub async fn payload(invoice: &Invoice) -> laravel::Result<ReturnableSale> {
    let customer: Option<Customer> = lazy::one_with_trashed(None, invoice.customer_id).await?;
    let paid = php::float(invoice.paid_amount.clone());
    let refunded = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::from_active_return().await?)
        .filter(ReturnItem::invoice_id.eq(invoice.id))
        .sum(ReturnItem::grand_total)
        .await?
        .map_or(0.0, php::float);
    let has_customer = invoice.customer_id.is_some();

    Ok(ReturnableSale {
        invoice_id: invoice.id,
        invoice_number: invoice.invoice_number.clone(),
        reference: invoice.offline_reference.clone(),
        branch_id: invoice.branch_id,
        sold_at: invoice.created_at.map(clock::iso8601),
        customer_id: invoice.customer_id,
        customer: customer.map(|customer| customer.business_name),
        has_customer,
        net_total: php::round(php::float(invoice.net_total.clone()), 2),
        paid_amount: php::round(paid, 2),
        already_refunded: php::round(refunded, 2),
        refundable: php::round((paid - refunded).max(0.0), 2),
        lines: lines(invoice).await?,
        refunds: refund_options::all(has_customer).await?,
        credit_note_allowed: refund_options::credit_note_allowed(has_customer).await?,
        previous_returns: previous_returns(invoice.id).await?,
    })
}

/// Every line but the gift vouchers, which aren't goods to bring back.
async fn lines(invoice: &Invoice) -> laravel::Result<Vec<Line>> {
    // What each line brought in. A return books the same amounts, so its money always matches the
    // sale that it undoes.
    let net_sales = invoice_cost_service::net_sales(invoice).await?;
    let items = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await?;

    let mut lines = Vec::with_capacity(items.len());
    for item in items {
        if item.voucher_id.is_some() {
            continue;
        }
        let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
        let unit: Option<UnitOfMeasure> = lazy::one_with_trashed(None, item.unit_id).await?;
        let sold = php::float(item.quantity.clone());
        let returned = returned_quantity(&item).await?;
        let net = match item.original_net_sales.clone() {
            Some(net) => php::float(net),
            None => net_sales.get(&item.id).copied().unwrap_or(0.0),
        };
        let paid_total = php::round(net + php::float(item.vat_amount.clone()), 2);
        let (product_name, code) = product.map_or((None, None), |product| (Some(product.name), product.sku.into()));

        lines.push(Line {
            invoice_item_id: item.id,
            product_id: item.product_id,
            name: Some(item.product_name)
                .filter(|name| !php::empty(Some(name)))
                .or(product_name)
                .unwrap_or_else(|| "Item".to_owned()),
            code,
            unit_id: item.unit_id,
            unit: unit.map(|unit| unit.name),
            quantity: php::round(sold, 4),
            returned: php::round(returned, 4),
            returnable: php::round((sold - returned).max(0.0), 4),
            unit_price: php::round(php::float(item.unit_price), 2),
            paid_total,
            paid_unit: if sold > 0.0 {
                php::round(paid_total / sold, 2)
            } else {
                0.0
            },
            is_unlisted: item.is_unlisted,
        });
    }

    Ok(lines)
}

/// The returns made of this sale, oldest first. A deleted one never happened.
async fn previous_returns(invoice_id: u64) -> laravel::Result<Vec<PreviousReturn>> {
    let of_invoice = ReturnItem::invoice_id.eq(invoice_id) & ReturnItem::visible().await?;
    let returns = ReturnDoc::scoped()
        .await?
        .filter(ReturnDoc::items.exists_where(of_invoice))
        .order_by(ReturnDoc::created_at)
        .get()
        .await?;

    let mut previous = Vec::with_capacity(returns.len());
    for return_doc in returns {
        let status: Option<Status> = lazy::one(None, return_doc.status_id).await?;
        let method = match return_doc.refund_method_id {
            Some(id) => RefundMethod::scoped().await?.find(id).await?,
            None => None,
        };
        let items = ReturnItem::scoped()
            .await?
            .filter(ReturnItem::return_id.eq(return_doc.id))
            .get()
            .await?;
        let mut goods = Vec::with_capacity(items.len());
        for item in items {
            let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
            goods.push(PreviousItem {
                product: product.map_or_else(|| "Item".to_owned(), |product| product.name),
                quantity: php::round(php::float(item.quantity), 4),
            });
        }
        previous.push(PreviousReturn {
            return_number: return_doc.return_number,
            returned_at: return_doc.created_at.map(clock::iso8601),
            status: status.map(|status| status.name),
            method: method.map(|method| method.name),
            amount: php::round(php::float(return_doc.refund_amount), 2),
            items: goods,
        });
    }

    Ok(previous)
}
