//! `App\Support\Invoice\LegacyInvoiceTotals`: what an invoice from before this system comes to. The
//! form's checks and the saved invoice both use it, and the browser's editor does the same sums.
//!
//! The rules are the till's own:
//!
//! - A line is quantity × unit price, before any discount.
//! - A line's discount is a percentage of that, or an amount off each unit, and never takes the
//!   line below zero.
//! - Discounts on the bill come off what the lines leave, in their order. A percentage is a share of
//!   what is still left, and none takes the bill below zero.
//! - Every step rounds to two decimals.
//!
//! Without lines, the entered total stands alone, and only discounts on the bill apply to it.

use serde::Serialize;
use serde_json::Value;

use crate::support::{mixed, php};

pub const FIXED: &str = "fixed";
pub const PERCENTAGE: &str = "percentage";

#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct LegacyLine {
    pub gross_total: f64,
    pub discount_type: Option<&'static str>,
    pub discount_value: f64,
    pub discount_amount: f64,
    pub line_total: f64,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct BillDiscount {
    /// The row's place in the list that was sent.
    pub index: usize,
    pub label: String,
    pub r#type: &'static str,
    pub value: f64,
    pub amount: f64,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct LegacyTotals {
    pub lines: Vec<LegacyLine>,
    pub subtotal: f64,
    pub line_discount_total: f64,
    pub bill_discounts: Vec<BillDiscount>,
    pub bill_discount_total: f64,
    pub discount: f64,
    pub net_total: f64,
}

pub fn calculate(lines: &[Value], bill_discounts: &[Value], lump_total: f64) -> LegacyTotals {
    let mut rows = Vec::with_capacity(lines.len());
    let (mut subtotal, mut line_discount_total, mut after_lines) = (0.0, 0.0, 0.0);
    for line in lines {
        let quantity = mixed::float(&line["quantity"]);
        let gross = php::round(quantity * mixed::float(&line["unit_price"]), 2);
        let value = mixed::float(&line["discount_value"]).max(0.0);
        // A number without a kind is an amount off each unit, as at the till.
        let kind = kind_of(&line["discount_type"]).or((value > 0.0).then_some(FIXED));
        let discount = line_discount(gross, quantity, kind, value);

        rows.push(LegacyLine {
            gross_total: gross,
            discount_type: kind.filter(|_| discount > 0.0),
            discount_value: if discount > 0.0 { php::round(value, 2) } else { 0.0 },
            discount_amount: discount,
            line_total: php::round(gross - discount, 2),
        });
        subtotal += gross;
        line_discount_total += discount;
        after_lines += gross - discount;
    }
    if rows.is_empty() {
        subtotal = php::round(lump_total.max(0.0), 2);
        after_lines = subtotal;
    }

    let subtotal = php::round(subtotal, 2);
    let line_discount_total = php::round(line_discount_total, 2);
    let mut remaining = php::round(after_lines, 2);
    let mut bill = Vec::new();
    let mut bill_total = 0.0;
    for (index, discount) in bill_discounts.iter().enumerate() {
        let value = mixed::float(&discount["value"]).max(0.0);
        // A row that was left empty has no kind or no value.
        let Some(kind) = kind_of(&discount["type"]).filter(|_| value > 0.0) else {
            continue;
        };
        let amount = if kind == PERCENTAGE {
            php::round(remaining * value / 100.0, 2)
        } else {
            php::round(value, 2)
        };
        let amount = php::round(amount.min(remaining), 2);
        remaining = php::round(remaining - amount, 2);
        bill_total += amount;

        bill.push(BillDiscount {
            index,
            label: php::trim(&mixed::text(&discount["label"])).to_owned(),
            r#type: kind,
            value: php::round(value, 2),
            amount,
        });
    }
    let bill_total = php::round(bill_total, 2);

    LegacyTotals {
        lines: rows,
        subtotal,
        line_discount_total,
        bill_discounts: bill,
        bill_discount_total: bill_total,
        discount: php::round(line_discount_total + bill_total, 2),
        net_total: php::round(subtotal - line_discount_total - bill_total, 2).max(0.0),
    }
}

fn kind_of(kind: &Value) -> Option<&'static str> {
    [FIXED, PERCENTAGE].into_iter().find(|known| kind == known)
}

fn line_discount(gross: f64, quantity: f64, kind: Option<&str>, value: f64) -> f64 {
    let Some(kind) = kind.filter(|_| value > 0.0 && gross > 0.0) else {
        return 0.0;
    };
    let discount = if kind == PERCENTAGE {
        gross * (value / 100.0)
    } else {
        value * quantity
    };

    php::round(discount.max(0.0).min(gross), 2)
}
