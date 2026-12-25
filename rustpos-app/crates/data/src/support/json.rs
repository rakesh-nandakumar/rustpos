//! JSON columns as PHP writes them.

use std::fmt::Write as _;

use laravel::db::{Decode, Nullable, Row, Value as DbValue};
use serde::{Deserialize, Serialize};
use serde_json::Value;

/// A column with PHP's `array` or `json` cast. It writes the text `json_encode` writes, so a row
/// saved by either app holds the same bytes, and it keeps the order of the keys.
///
/// PHP reads both `{}` and `[]` as an empty array and writes it back as `[]`.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(transparent)]
pub struct PhpJson(pub Value);

impl PhpJson {
    /// `data_get($array, 'a.b')`, without wildcards.
    pub fn get(&self, path: &str) -> Option<&Value> {
        get(&self.0, path)
    }
}

impl From<Value> for PhpJson {
    fn from(value: Value) -> Self {
        Self(value)
    }
}

impl std::ops::Deref for PhpJson {
    type Target = Value;

    fn deref(&self) -> &Value {
        &self.0
    }
}

impl Decode for PhpJson {
    fn decode(row: &Row, index: usize) -> laravel::Result<Self> {
        let text = String::decode(row, index)?;

        // PHP's json_decode returns null for text that isn't JSON.
        Ok(Self(serde_json::from_str(&text).unwrap_or(Value::Null)))
    }
}

impl Nullable for PhpJson {
    fn null() -> DbValue<'static> {
        DbValue::Text(None)
    }
}

impl From<PhpJson> for DbValue<'_> {
    fn from(json: PhpJson) -> Self {
        encode(&json.0).into()
    }
}

impl<'a> From<&'a PhpJson> for DbValue<'a> {
    fn from(json: &'a PhpJson) -> Self {
        encode(&json.0).into()
    }
}

impl<'a> From<&&'a PhpJson> for DbValue<'a> {
    fn from(json: &&'a PhpJson) -> Self {
        encode(&json.0).into()
    }
}

/// `data_get($value, 'a.b')`, without wildcards.
pub fn get<'a>(value: &'a Value, path: &str) -> Option<&'a Value> {
    path.split('.').try_fold(value, |value, key| match value {
        Value::Object(map) => map.get(key),
        Value::Array(items) => items.get(key.parse::<usize>().ok()?),
        _ => None,
    })
}

/// `(bool) $value`.
pub fn truthy(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_f64() != Some(0.0),
        Value::String(text) => !super::php::empty(Some(text)),
        Value::Array(items) => !items.is_empty(),
        Value::Object(map) => !map.is_empty(),
    }
}

/// `is_numeric($value) ? (float) $value : null`.
pub fn numeric(value: &Value) -> Option<f64> {
    match value {
        Value::Number(number) => number.as_f64(),
        Value::String(text) if super::php::is_numeric(text) => Some(super::php::float_from_str(text)),
        _ => None,
    }
}

/// `array_values($value)`, or `None` when the value isn't an array.
pub fn values(value: &Value) -> Option<Vec<&Value>> {
    match value {
        Value::Array(items) => Some(items.iter().collect()),
        Value::Object(map) => Some(map.values().collect()),
        _ => None,
    }
}

/// PHP's `json_encode($value)` with its default flags: `/` and non-ASCII characters are escaped,
/// and a whole float has no fraction.
pub fn encode(value: &Value) -> String {
    let mut out = String::new();
    write(&mut out, value, false);
    out
}

/// `json_encode()` with `JSON_UNESCAPED_UNICODE`, and with `JSON_PRESERVE_ZERO_FRACTION` when
/// `zero_fraction`.
pub fn encode_unicode(value: &Value, zero_fraction: bool) -> String {
    let mut out = String::new();
    if zero_fraction {
        write_keeping(&mut out, value);
    } else {
        write(&mut out, value, true);
    }
    out
}

fn write_keeping(out: &mut String, value: &Value) {
    match value {
        Value::Number(number) if number.is_f64() => {
            let text = super::php::float_repr(number.as_f64().unwrap_or_default());
            out.push_str(&text);
            if !text.contains(['.', 'e']) {
                out.push_str(".0");
            }
        }
        Value::Array(items) => {
            out.push('[');
            for (index, item) in items.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write_keeping(out, item);
            }
            out.push(']');
        }
        Value::Object(map) if !map.is_empty() => {
            out.push('{');
            for (index, (key, item)) in map.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write_string(out, key, true);
                out.push(':');
                write_keeping(out, item);
            }
            out.push('}');
        }
        other => write(out, other, true),
    }
}

fn write(out: &mut String, value: &Value, unicode: bool) {
    match value {
        Value::Null => out.push_str("null"),
        Value::Bool(value) => out.push_str(if *value { "true" } else { "false" }),
        Value::Number(number) => match number.as_f64().filter(|_| number.is_f64()) {
            Some(float) => out.push_str(&super::php::float_repr(float)),
            None => write!(out, "{number}").expect("writing to a string succeeds"),
        },
        Value::String(text) => write_string(out, text, unicode),
        Value::Array(items) => {
            out.push('[');
            for (index, item) in items.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write(out, item, unicode);
            }
            out.push(']');
        }
        Value::Object(map) if map.is_empty() => out.push_str("[]"),
        Value::Object(map) => {
            out.push('{');
            for (index, (key, item)) in map.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write_string(out, key, unicode);
                out.push(':');
                write(out, item, unicode);
            }
            out.push('}');
        }
    }
}

fn write_string(out: &mut String, text: &str, unicode: bool) {
    out.push('"');
    for character in text.chars() {
        match character {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '/' => out.push_str("\\/"),
            '\u{8}' => out.push_str("\\b"),
            '\u{c}' => out.push_str("\\f"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            ' '..='~' => out.push(character),
            // PHP escapes the two line ends of JavaScript even then.
            '\u{7f}'.. if unicode && !matches!(character, '\u{2028}' | '\u{2029}') => out.push(character),
            _ => {
                for unit in character.encode_utf16(&mut [0; 2]) {
                    write!(out, "\\u{unit:04x}").expect("writing to a string succeeds");
                }
            }
        }
    }
    out.push('"');
}
