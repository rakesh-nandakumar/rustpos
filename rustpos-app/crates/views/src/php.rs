//! PHP's conversions and comparisons for the values of a template.

use std::cmp::Ordering;

use data::support::php;
use minijinja::Value;
use minijinja::value::ValueKind;

/// `(bool) $value`.
pub fn truthy(value: &Value) -> bool {
    match value.kind() {
        ValueKind::Undefined | ValueKind::None => false,
        ValueKind::Bool => value.is_true(),
        ValueKind::Number => as_float(value) != 0.0,
        ValueKind::String => !php::empty(value.as_str()),
        ValueKind::Seq | ValueKind::Map | ValueKind::Iterable => value.len().is_none_or(|len| len > 0),
        _ => true,
    }
}

/// `(string) $value`.
pub fn text(value: &Value) -> String {
    match value.kind() {
        ValueKind::Undefined | ValueKind::None => String::new(),
        ValueKind::Bool => if value.is_true() { "1" } else { "" }.to_owned(),
        ValueKind::Number if !value.is_integer() => php::float_to_string(as_float(value)),
        _ => value.as_str().map_or_else(|| value.to_string(), str::to_owned),
    }
}

/// `(float) $value`.
pub fn float(value: &Value) -> f64 {
    match value.kind() {
        ValueKind::Number => as_float(value),
        ValueKind::String => php::float_from_str(value.as_str().unwrap_or_default()),
        _ => f64::from(u8::from(truthy(value))),
    }
}

/// `(int) $value`.
pub fn int(value: &Value) -> i64 {
    match value.as_i64() {
        Some(whole) if value.kind() == ValueKind::Number => whole,
        _ => {
            let number = float(value);
            if number.is_finite() { number as i64 } else { 0 }
        }
    }
}

/// What `$value + 0` gives: whole numbers stay whole.
pub fn number(value: &Value) -> Value {
    match value.kind() {
        ValueKind::Number => value.clone(),
        ValueKind::String => {
            let text = value.as_str().unwrap_or_default().trim();
            text.parse::<i64>()
                .map_or_else(|_| Value::from(php::float_from_str(text)), Value::from)
        }
        _ => Value::from(i64::from(truthy(value))),
    }
}

fn as_float(value: &Value) -> f64 {
    f64::try_from(value.clone()).unwrap_or_default()
}

/// `is_numeric($value)`.
pub fn is_numeric(value: &Value) -> bool {
    match value.kind() {
        ValueKind::Number => true,
        ValueKind::String => php::is_numeric(value.as_str().unwrap_or_default()),
        _ => false,
    }
}

/// Laravel's `blank($value)`.
pub fn is_blank(value: &Value) -> bool {
    match value.kind() {
        ValueKind::Undefined | ValueKind::None => true,
        ValueKind::String => php::blank(value.as_str()),
        ValueKind::Seq | ValueKind::Map => value.len() == Some(0),
        _ => false,
    }
}

pub fn is_missing(value: &Value) -> bool {
    value.is_undefined() || value.is_none()
}

/// PHP 8's `$a <=> $b`.
pub fn compare(a: &Value, b: &Value) -> Option<Ordering> {
    use ValueKind::{Bool, Number, String};

    let (left, right) = (kind(a), kind(b));
    match (left, right) {
        (Bool | ValueKind::None, _) | (_, Bool | ValueKind::None) => match (left, right) {
            (ValueKind::None, String) => "".cmp(b.as_str()?).into(),
            (String, ValueKind::None) => a.as_str()?.cmp("").into(),
            _ => truthy(a).cmp(&truthy(b)).into(),
        },
        (Number, Number) => as_float(a).partial_cmp(&as_float(b)),
        (Number, String) | (String, Number) | (String, String) if is_numeric(a) && is_numeric(b) => {
            float(a).partial_cmp(&float(b))
        }
        (Number | String, Number | String) => text(a).cmp(&text(b)).into(),
        _ => a.partial_cmp(b),
    }
}

fn kind(value: &Value) -> ValueKind {
    match value.kind() {
        ValueKind::Undefined => ValueKind::None,
        kind => kind,
    }
}

/// `$a == $b`.
pub fn loosely_equal(a: &Value, b: &Value) -> bool {
    compare(a, b) == Some(Ordering::Equal)
}

/// Laravel's `e($text)`.
pub fn escape(text: &str) -> String {
    let mut out = String::with_capacity(text.len() + 16);
    for letter in text.chars() {
        match letter {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            letter => out.push(letter),
        }
    }

    out
}
