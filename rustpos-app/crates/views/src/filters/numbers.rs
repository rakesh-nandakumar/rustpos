//! Numbers as PHP rounds and writes them.

use data::support::php;
use minijinja::value::ValueKind;
use minijinja::{Environment, Value};

use crate::php::{float, is_missing, number, text};

pub fn add(environment: &mut Environment<'_>) {
    environment.add_filter("number_format", number_format);
    environment.add_filter("round", |value: &Value, places: Option<i32>| {
        php::round(float(value), places.unwrap_or(0))
    });
    environment.add_filter("floor", |value: &Value| float(value).floor());
    environment.add_filter("ceil", |value: &Value| float(value).ceil());
    environment.add_filter("abs", |value: &Value| {
        let value = number(value);
        match value.as_i64() {
            Some(whole) if value.is_integer() => Value::from(whole.abs()),
            _ => Value::from(float(&value).abs()),
        }
    });

    environment.add_filter("money", |value: &Value, symbol: &Value| {
        format!("{} {}", text(symbol), php::number_format(float(value), 2))
    });
    environment.add_filter("quantity", quantity);
    environment.add_filter("profit_amount", |value: &Value, deduction: Option<bool>| {
        let value = float(value);
        in_parentheses(
            value < 0.0 || (deduction == Some(true) && value == 0.0),
            money_text(value),
        )
    });
    environment.add_filter("profit_measure", |value: &Value, unit: Option<&str>| {
        if is_missing(value) {
            return "N/A".to_owned();
        }
        let value = float(value);
        in_parentheses(value < 0.0, money_text(value) + unit.unwrap_or("%"))
    });
    environment.add_filter("profit_ratio", |value: &Value, of: &Value, times: Option<f64>| {
        let (value, of) = (float(value), float(of));
        (value.is_finite() && of.is_finite() && of > 0.000_001).then(|| value / of * times.unwrap_or(100.0))
    });
}

fn number_format(value: &Value, decimals: Option<usize>, point: Option<&str>, thousands: Option<&str>) -> String {
    php::number_format_with(
        float(value),
        decimals.unwrap_or(0),
        point.unwrap_or("."),
        thousands.unwrap_or(","),
    )
}

fn money_text(value: f64) -> String {
    php::number_format(value.abs(), 2)
}

/// Accountants' minus sign.
fn in_parentheses(is_negative: bool, text: String) -> String {
    if is_negative { format!("({text})") } else { text }
}

/// `Quantity::format($quantity, $unit)`, for a unit of measure or none.
fn quantity(value: &Value, unit: Option<Value>) -> String {
    let text = php::number_format_with(float(value), 4, ".", "");
    let text = text.trim_end_matches('0').trim_end_matches('.');
    let unit = unit.filter(|unit| unit.kind() == ValueKind::Map).and_then(|unit| {
        ["code", "name"]
            .into_iter()
            .filter_map(|name| unit.get_attr(name).ok())
            .find(|label| !is_missing(label))
    });

    match unit {
        Some(unit) => format!("{text} {}", crate::php::text(&unit)),
        None => text.to_owned(),
    }
}
