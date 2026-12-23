//! `App\Support\SerialInput`: cleans up the serials that a form submits, before a service sees them.
//!
//! A GRN submits serial *numbers*, typed with commas or new lines between them. A sale, damage or
//! transfer submits the *ids* of the serials picked from a lot.

use serde_json::Value;

use super::{json, mixed, php};

/// The serial numbers in a text or a list: trimmed, without blanks.
pub fn numbers(raw: &Value) -> Vec<String> {
    parts(raw)
        .iter()
        .map(|part| php::trim(&mixed::text(part)).to_owned())
        .filter(|part| !part.is_empty())
        .collect()
}

/// The serial ids in a text or a list: positive, each once.
pub fn ids(raw: &Value) -> Vec<u64> {
    let mut ids = Vec::new();
    for id in parts(raw).iter().filter_map(|part| u64::try_from(int(part)).ok()) {
        if id > 0 && !ids.contains(&id) {
            ids.push(id);
        }
    }

    ids
}

/// `(int) $value` for a scalar or null.
pub fn int(value: &Value) -> i64 {
    match value {
        Value::Number(number) => number.as_i64().unwrap_or_else(|| number.as_f64().unwrap_or(0.0) as i64),
        Value::String(text) => php::int(text),
        value => i64::from(value == &Value::Bool(true)),
    }
}

/// `is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw)`.
fn parts(raw: &Value) -> Vec<Value> {
    if let Some(items) = json::values(raw) {
        return items.into_iter().cloned().collect();
    }
    let separator = |char: char| matches!(char, ' ' | '\t' | '\n' | '\x0B' | '\x0C' | '\r' | ',' | ';');

    mixed::text(raw).split(separator).map(Value::from).collect()
}
