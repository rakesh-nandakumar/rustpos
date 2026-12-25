//! One line of a sale, and what it comes to.

use serde::Serialize;
use serde_json::{Map, Value};

use crate::models::catalog::ProductBundle;
use crate::models::inventory::StockBatch;
use crate::support::json::truthy;
use crate::support::{mixed, php};
use crate::tenancy::Scoped;

/// A line as the till, a form or an order sent it, with what [`super::create`] works out for it. The
/// keys are PHP's, and those that start with `_` are set by the server.
#[derive(Clone, Debug, Default)]
pub struct SaleLine {
    data: Map<String, Value>,
    /// The lot that a sale of a product that never arrived here would open. It isn't saved.
    pub unopened_lot: Option<Box<StockBatch>>,
}

impl SaleLine {
    pub fn new(data: &Value) -> Self {
        Self {
            data: data.as_object().cloned().unwrap_or_default(),
            unopened_lot: None,
        }
    }

    pub fn get(&self, key: &str) -> &Value {
        self.data.get(key).unwrap_or(&Value::Null)
    }

    /// `! empty($line[$key])`.
    pub fn has(&self, key: &str) -> bool {
        truthy(self.get(key))
    }

    /// `(int) ($line[$key] ?? 0)`.
    pub fn id(&self, key: &str) -> u64 {
        mixed::id(self.get(key)).unwrap_or(0)
    }

    /// `(float) ($line[$key] ?? 0)`.
    pub fn float(&self, key: &str) -> f64 {
        mixed::float(self.get(key))
    }

    /// `$line[$key] ?? null`.
    pub fn text(&self, key: &str) -> Option<String> {
        Some(self.get(key)).filter(|value| !value.is_null()).map(mixed::text)
    }

    pub fn set(&mut self, key: &str, value: impl Into<Value>) {
        self.data.insert(key.to_owned(), value.into());
    }

    pub fn forget(&mut self, keys: &[&str]) {
        for key in keys {
            self.data.remove(*key);
        }
    }

    pub fn data(&self) -> &Map<String, Value> {
        &self.data
    }

    /// The price that a quotation agreed for the line.
    pub fn quoted_price(&self) -> Option<f64> {
        self.data.get("_quoted_unit_price").map(mixed::float)
    }

    /// A product with a lot and a price of its own: not a bundle, and not a free-form line.
    pub(super) fn is_product(&self) -> bool {
        self.has("product_id") && !self.has("product_bundle_id")
    }

    /// What the cashier's own discount takes off `gross`.
    pub(super) fn manual_discount(&self, gross: f64) -> f64 {
        let kind = self.text("discount_type");
        let value = self.float("discount_value");
        if php::empty(kind.as_deref()) || value <= 0.0 || gross <= 0.0 {
            return 0.0;
        }
        // An amount is off each unit: 100 on a line of 2 takes off 200.
        let discount = if kind.as_deref() == Some("percentage") {
            gross * (value / 100.0)
        } else {
            value * self.float("quantity")
        };

        php::round(discount.max(0.0).min(gross), 2)
    }

    /// The line's total before any discount.
    pub(super) fn gross(&self) -> f64 {
        match self.get("line_total") {
            Value::Null => self.float("quantity") * self.float("unit_price"),
            total => mixed::float(total),
        }
    }

    /// The rate that counts: none at all while the workspace has VAT switched off.
    pub(super) fn vat_rate(&self, vat_enabled: bool) -> f64 {
        if vat_enabled { self.float("vat_rate") } else { 0.0 }
    }

    /// The only place that works out a line's totals, so that the invoice's always match the sum of
    /// its items. VAT is on what is left after the discounts.
    pub(super) async fn totals(&self, vat_enabled: bool) -> laravel::Result<LineTotals> {
        if self.has("product_bundle_id") {
            let bundle = ProductBundle::scoped()
                .await?
                .find_or_fail(self.id("product_bundle_id"))
                .await?;
            let total = php::float(bundle.sale_price) * self.float("quantity");

            return Ok(LineTotals {
                line_total: total,
                gross_total: total,
                discount_amount: 0.0,
                deal_discount_amount: 0.0,
                vat_amount: if vat_enabled { self.float("vat_amount") } else { 0.0 },
            });
        }

        let gross = self.gross();
        let discount = self.manual_discount(gross);
        // A deal only gets what the manual discount left, so both never take a line below zero.
        let deal = self
            .float("deal_discount_amount")
            .max(0.0)
            .min((gross - discount).max(0.0));
        let deal = php::round(deal, 2);
        let line_total = php::round(gross - discount - deal, 2);

        Ok(LineTotals {
            line_total,
            gross_total: php::round(gross, 2),
            discount_amount: discount,
            deal_discount_amount: deal,
            vat_amount: php::round(line_total * self.vat_rate(vat_enabled) / 100.0, 2),
        })
    }
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Serialize)]
pub struct LineTotals {
    pub line_total: f64,
    pub gross_total: f64,
    pub discount_amount: f64,
    pub deal_discount_amount: f64,
    pub vat_amount: f64,
}
