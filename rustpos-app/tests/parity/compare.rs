//! Compares a Rust run with PHP's golden file.

use std::collections::BTreeSet;

use serde_json::{Map, Value, json};

/// Every place where the two differ, PHP's value first. Mail and jobs are compared by the tests of
/// the code that sends them.
pub fn differences(golden: &Value, record: &Value) -> Vec<String> {
    let mut found = Vec::new();
    compare(&golden["steps"], &record["steps"], "steps", &mut found);
    let mut record = record.clone();
    let mut golden = golden.clone();
    compare(
        &bell_queued(&mut golden),
        &bell_written(&mut record),
        "bell",
        &mut found,
    );
    compare(&golden["db"], &record["db"], "db", &mut found);
    compare_files(&golden["files"], &record["files"], &mut found);
    for part in ["mail", "jobs"] {
        if golden[part].as_array().is_none_or(|items| !items.is_empty()) && golden[part] != Value::Object(Map::new()) {
            found.push(format!(
                "{part}: PHP recorded {}, which this runner doesn't check yet",
                golden[part]
            ));
        }
    }
    found
}

/// The messages for the panel's bell, which PHP queues for its worker.
fn bell_queued(golden: &mut Value) -> Value {
    let mut messages = Vec::new();
    if let Some(jobs) = golden["jobs"].as_array_mut() {
        jobs.retain(|job| {
            let is_bell = job["class"] == "Illuminate\\Notifications\\SendQueuedNotifications";
            if is_bell {
                messages.extend(job["messages"].as_array().into_iter().flatten().cloned());
            }

            !is_bell
        });
    }

    in_order(messages)
}

/// The same messages from Rust, which writes their rows itself.
fn bell_written(record: &mut Value) -> Value {
    let Some(tables) = record["db"].as_object_mut() else {
        return Value::Null;
    };
    let rows = tables.remove("notifications").unwrap_or_default();
    let rows: Vec<Value> = match &rows["inserted"] {
        Value::Array(rows) => rows.clone(),
        Value::Object(rows) => rows.values().cloned().collect(),
        _ => Vec::new(),
    };
    let messages = rows.iter().map(|row| {
        let data = row["data"].as_str().unwrap_or_default();

        json!({ "to": [row["notifiable_id"]], "data": serde_json::from_str::<Value>(data).unwrap_or_default() })
    });

    in_order(messages.collect())
}

/// By person, then by text: the rows have random ids and the same time, so they can't tell the order.
fn in_order(mut messages: Vec<Value>) -> Value {
    messages.sort_by_cached_key(|message| {
        let to = &message["to"][0];
        let person = to.as_str().map_or_else(|| to.to_string(), ToOwned::to_owned);

        (
            person,
            message["data"]["title"].to_string(),
            message["data"]["body"].to_string(),
        )
    });

    Value::Array(messages)
}

/// Files by path. A path may hold a generated id, so each one is looked up rather than indexed.
fn compare_files(php: &Value, rust: &Value, found: &mut Vec<String>) {
    let mut left: Vec<_> = rust.as_object().into_iter().flatten().collect();
    for (path, file) in php.as_object().into_iter().flatten() {
        match left.iter().position(|(other, _)| same_text(path, other)) {
            Some(index) => compare(file, left.remove(index).1, &format!("files.{path}"), found),
            None => found.push(format!("files.{path}: only PHP wrote it")),
        }
    }
    found.extend(left.iter().map(|(path, _)| format!("files.{path}: only Rust wrote it")));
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
            } else if rust["key"].is_null() {
                // Not saved, so the row can't be compared with the database.
                for (field, value) in rust["relations"].as_object().into_iter().flatten() {
                    let php = &object["attributes"][field.as_str()];
                    compare(php, value, &format!("{path}.{field}"), found);
                }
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
        (Value::String(php), Value::String(rust)) if is_html(php) => {
            found.push(format!("{path}: {}", first_difference(&unix_lines(php), rust)));
        }
        _ => found.push(format!("{path}: {php} vs {rust}")),
    }
}

/// Whether a text is a rendered view.
fn is_html(text: &str) -> bool {
    text.trim_start().starts_with('<')
}

/// Git gives the Blade files CRLF line ends on Windows, so PHP recorded them. They're LF in the
/// repository, and on a server.
fn unix_lines(text: &str) -> String {
    text.replace("\r\n", "\n")
}

/// Where two long texts part, with a bit of what's around it.
fn first_difference(php: &str, rust: &str) -> String {
    let at = php
        .bytes()
        .zip(rust.bytes())
        .take_while(|(php, rust)| php == rust)
        .count();
    let around = |text: &str| -> String {
        let from = (0..=at.saturating_sub(80))
            .rev()
            .find(|from| text.is_char_boundary(*from));

        text[from.unwrap_or_default()..].chars().take(240).collect()
    };

    format!("at byte {at}\n        {:?}\n     vs {:?}", around(php), around(rust))
}

/// Whether two scalars are the same value: `54` and `"54"`, or `true` and `"1"`. A text is the
/// same only as itself, so `"10.00"` isn't `"10"`.
fn same(php: &Value, rust: &Value) -> bool {
    if php == rust || *php == "<masked>" {
        return true;
    }
    if let (Value::String(php), Value::String(rust)) = (php, rust) {
        return same_text(php, rust);
    }
    let number = |value: &Value| match value {
        Value::Bool(value) => Some(f64::from(u8::from(*value))),
        Value::Number(number) => number.as_f64(),
        Value::String(text) => text.parse().ok(),
        _ => None,
    };

    number(php).is_some_and(|php| number(rust) == Some(php))
}

/// Whether two texts are the same, apart from generated ids.
fn same_text(php: &str, rust: &str) -> bool {
    if is_html(php) && php.contains("\r\n") {
        return same_text(&unix_lines(php), rust);
    }
    if php.len() != rust.len() {
        return false;
    }
    if php == rust || generated(php) {
        return true;
    }

    // An id inside a longer text, such as a file's path.
    let mut rust = rust.to_owned();
    for (at, _) in php.match_indices(UUID) {
        let id = at..at + 36;
        if rust.get(id.clone()).is_some_and(is_uuid) {
            rust.replace_range(id.clone(), &php[id]);
        }
    }

    php == rust
}

fn is_uuid(text: &str) -> bool {
    text.bytes()
        .zip(UUID.bytes().chain([b'0'; 12]))
        .all(|(byte, expected)| match expected {
            b'-' => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

/// How PHP's runner starts the ids that it numbers.
const UUID: &str = "00000000-0000-4000-8000-";

/// PHP's runner numbers its random ids and strings. Rust's stay random, so only their length counts.
fn generated(text: &str) -> bool {
    text.starts_with(UUID)
        || text.starts_with("01J00000000")
        || (text.len() >= 16
            && text.starts_with("0000")
            && text.as_bytes().chunks(8).all(|part| text.as_bytes().starts_with(part)))
}
