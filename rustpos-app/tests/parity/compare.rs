//! Compares a Rust run with PHP's golden file.

use std::collections::BTreeSet;

use serde_json::{Map, Value};

/// Every place where the two differ, PHP's value first. Mail, jobs and files are compared by the
/// tests of the code that sends them.
pub fn differences(golden: &Value, record: &Value) -> Vec<String> {
    let mut found = Vec::new();
    compare(&golden["steps"], &record["steps"], "steps", &mut found);
    compare(&golden["db"], &record["db"], "db", &mut found);
    for part in ["mail", "jobs", "files"] {
        if golden[part].as_array().is_none_or(|items| !items.is_empty()) && golden[part] != Value::Object(Map::new()) {
            found.push(format!(
                "{part}: PHP recorded {}, which this runner doesn't check yet",
                golden[part]
            ));
        }
    }
    found
}

fn compare(php: &Value, rust: &Value, path: &str, found: &mut Vec<String>) {
    // PHP's empty array is `[]` even where a filled one is an object.
    let empty = |value: &Value| {
        value.is_null() || value.as_array().is_some_and(Vec::is_empty) || value.as_object().is_some_and(Map::is_empty)
    };
    if empty(php) && empty(rust) {
        return;
    }

    match (php, rust) {
        (Value::Object(object), _) if object.contains_key("$object") => compare(&object["props"], rust, path, found),
        (Value::Object(object), Value::Object(other)) if object.contains_key("$model") => {
            if object["$model"] != other.get("$model").cloned().unwrap_or_default() {
                found.push(format!("{path}: {} vs {rust}", object["$model"]));
            } else if !same(&object["attributes"]["id"], &rust["key"]) {
                found.push(format!("{path}.id: {} vs {}", object["attributes"]["id"], rust["key"]));
            }
        }
        (Value::Object(object), Value::Object(other)) => {
            for key in object.keys().chain(other.keys()).collect::<BTreeSet<_>>() {
                let (php, rust) = (&php[key.as_str()], &rust[key.as_str()]);
                compare(php, rust, &format!("{path}.{key}"), found);
            }
        }
        (Value::Array(items), Value::Array(others)) => {
            if items.len() != others.len() {
                found.push(format!("{path}: {} items vs {}", items.len(), others.len()));
            }
            for (index, (php, rust)) in items.iter().zip(others).enumerate() {
                compare(php, rust, &format!("{path}.{index}"), found);
            }
        }
        _ if same(php, rust) => {}
        _ => found.push(format!("{path}: {php} vs {rust}")),
    }
}

/// Whether two scalars are the same value: `54` and `"54"`, or `true` and `"1"`. A text is the
/// same only as itself, so `"10.00"` isn't `"10"`.
fn same(php: &Value, rust: &Value) -> bool {
    if php == rust || *php == "<masked>" {
        return true;
    }
    if let (Value::String(php), Value::String(rust)) = (php, rust) {
        return generated(php) && php.len() == rust.len();
    }
    let number = |value: &Value| match value {
        Value::Bool(value) => Some(f64::from(u8::from(*value))),
        Value::Number(number) => number.as_f64(),
        Value::String(text) => text.parse().ok(),
        _ => None,
    };

    number(php).is_some_and(|php| number(rust) == Some(php))
}

/// PHP's runner numbers its random ids and strings. Rust's stay random, so only their length counts.
fn generated(text: &str) -> bool {
    text.starts_with("00000000-0000-4000-8000-")
        || text.starts_with("01J00000000")
        || (text.len() >= 16
            && text.starts_with("0000")
            && text.as_bytes().chunks(8).all(|part| text.as_bytes().starts_with(part)))
}
