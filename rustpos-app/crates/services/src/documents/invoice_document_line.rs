//! Port of `App\Support\Invoice\InvoiceDocumentLine`: one printable row.

use serde::{Deserialize, Serialize};

use crate::models::catalog::ProductBundle;
use crate::models::inventory::{ProductSerial, StockBatch};
use crate::models::lookups::UnitOfMeasure;
use crate::models::sales::InvoiceItem;
use crate::support::php;
use crate::tenancy::Scoped;

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct InvoiceDocumentLine {
    pub name: String,
    pub sku: Option<String>,
    pub quantity: f64,
    pub unit: Option<String>,
    pub unit_price: f64,
    pub gross_total: f64,
    pub discount_type: Option<String>,
    pub discount_value: f64,
    pub discount_amount: f64,
    pub line_total: f64,
    pub vat_rate: f64,
    pub vat_amount: f64,
    pub serial_number: Option<String>,
    pub batch_number: Option<String>,
    pub batch_expiry: Option<String>,
    pub bundle_name: Option<String>,
    pub bundle_group_key: Option<String>,
    pub deal_discount_amount: f64,
}

pub async fn from_item(item: &InvoiceItem) -> laravel::Result<InvoiceDocumentLine> {
    // Each relation is read as PHP lazy-loads it, with the related model's scopes.
    let unit = match item.unit_id {
        Some(id) => UnitOfMeasure::with_trashed().await?.find(id).await?,
        None => None,
    };
    let serial = match item.product_serial_id {
        Some(id) => ProductSerial::scoped().await?.find(id).await?,
        None => None,
    };
    let batch = match item.stock_batch_id {
        Some(id) => StockBatch::scoped().await?.find(id).await?,
        None => None,
    };
    let bundle = match item.product_bundle_id {
        Some(id) => ProductBundle::scoped().await?.find(id).await?,
        None => None,
    };
    let deal_discount = php::float(item.deal_discount_amount.clone());

    Ok(InvoiceDocumentLine {
        name: item.product_name.clone(),
        sku: item.product_sku.clone(),
        quantity: php::float(item.quantity.clone()),
        unit: unit.map(|unit| unit.code),
        unit_price: php::float(item.unit_price.clone()),
        // `gross_total` is never null in the schema, so PHP's fallback to `line_total` never runs.
        gross_total: php::float(item.gross_total.clone()),
        discount_type: item.discount_type.clone(),
        discount_value: php::float(item.discount_value.clone()),
        // A cashier's discount and an automatic deal both reduce `line_total`.
        discount_amount: php::float(item.discount_amount.clone()) + deal_discount,
        line_total: php::float(item.line_total.clone()),
        vat_rate: php::float(item.vat_rate.clone()),
        vat_amount: php::float(item.vat_amount.clone()),
        serial_number: serial.map(|serial| serial.serial_number),
        batch_number: batch.as_ref().map(|batch| batch.internal_batch_number.clone()),
        batch_expiry: batch
            .and_then(|batch| batch.expiry_date)
            .map(|date| date.strftime("%d %b %Y").to_string()),
        bundle_name: bundle.map(|bundle| bundle.name),
        bundle_group_key: item.bundle_group_key.clone(),
        deal_discount_amount: deal_discount,
    })
}

impl InvoiceDocumentLine {
    /// "10%" for a percentage, "Less" for any other discount.
    pub fn discount_label(&self) -> Option<String> {
        if self.discount_amount <= 0.0 {
            return None;
        }
        if self.deal_discount_amount <= 0.0 && self.discount_type.as_deref() == Some("percentage") {
            return Some(format!("{}%", trimmed_number(self.discount_value, 2)));
        }

        Some("Less".into())
    }

    pub fn has_discount(&self) -> bool {
        self.discount_amount > 0.0
    }

    pub fn quantity_label(&self) -> String {
        let quantity = trimmed_number(self.quantity, 4);

        match &self.unit {
            Some(unit) => format!("{quantity} {unit}"),
            None => quantity,
        }
    }

    /// The serial and batch identifiers that a tracked sale prints.
    pub fn trace_lines(&self) -> Vec<String> {
        let mut lines = Vec::new();
        if let Some(serial) = &self.serial_number {
            lines.push(format!("S/N {serial}"));
        }
        if let Some(batch) = &self.batch_number {
            let expiry = self
                .batch_expiry
                .as_ref()
                .map(|date| format!(" · exp {date}"))
                .unwrap_or_default();
            lines.push(format!("Batch {batch}{expiry}"));
        }

        lines
    }
}

/// `number_format` without trailing zeros.
pub(super) fn trimmed_number(value: f64, decimals: usize) -> String {
    php::number_format_with(value, decimals, ".", "")
        .trim_end_matches('0')
        .trim_end_matches('.')
        .to_owned()
}
