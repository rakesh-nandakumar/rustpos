//! PHP's `mixed` values: what a form or a JSON payload submitted, before anything is known about
//! its type.

use laravel::numeric::Decimal;
use serde_json::Value;

use super::php;

pub use super::json::numeric;

/// `(float) $value` for a scalar or null.
pub fn float(value: &Value) -> f64 {
    match value {
        Value::Number(number) => number.as_f64().unwrap_or(0.0),
        Value::String(text) => php::float_from_str(text),
        Value::Bool(true) => 1.0,
        _ => 0.0,
    }
}

/// `$column === null ? null : (float) $column`.
pub fn decimal(column: &Option<Decimal>) -> Option<f64> {
    column.clone().map(php::float)
}

/// A positive integer id, or `None` for a blank, zero, negative or non-numeric value:
/// `is_numeric($value) && (int) $value > 0 ? (int) $value : null`.
pub fn id(value: &Value) -> Option<u64> {
    numeric(value).map(|id| id as u64).filter(|id| *id > 0)
}

/// `(string) $value` for a scalar or null.
pub fn text(value: &Value) -> String {
    match value {
        Value::String(text) => text.clone(),
        Value::Number(number) => match number.as_f64().filter(|_| number.is_f64()) {
            Some(float) => php::float_to_string(float),
            None => number.to_string(),
        },
        Value::Bool(true) => "1".into(),
        _ => String::new(),
    }
}

/// Laravel's `blank($value)`.
pub fn blank(value: &Value) -> bool {
    match value {
        Value::Null => true,
        Value::String(text) => php::blank(Some(text)),
        Value::Array(items) => items.is_empty(),
        Value::Object(map) => map.is_empty(),
        Value::Bool(_) | Value::Number(_) => false,
    }
}
