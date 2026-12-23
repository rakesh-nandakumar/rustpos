//! `App\Support\Quantity`: a quantity with its unit, written the same way everywhere.

use super::php;
use crate::models::lookups::UnitOfMeasure;

/// Such as `2.5 KG`: at most 4 decimals, without trailing zeros.
pub fn format(quantity: f64, unit: Option<&UnitOfMeasure>) -> String {
    let quantity = php::number_format_with(quantity, 4, ".", "");
    let quantity = quantity.trim_end_matches('0').trim_end_matches('.');

    match unit_label(unit) {
        Some(unit) => format!("{quantity} {unit}"),
        None => quantity.to_owned(),
    }
}

pub fn unit_label(unit: Option<&UnitOfMeasure>) -> Option<&str> {
    unit.map(|unit| unit.code.as_str())
}
