//! `json_encode` with its flags, and Laravel's `Js::from`.

use std::fmt::Write as _;

use data::support::php as numbers;
use minijinja::Value;
use minijinja::value::{Object, ValueKind};

pub const HEX_TAG: i64 = 1;
pub const HEX_AMP: i64 = 2;
pub const HEX_APOS: i64 = 4;
pub const HEX_QUOT: i64 = 8;
pub const UNESCAPED_SLASHES: i64 = 64;
pub const UNESCAPED_UNICODE: i64 = 256;
pub const PRESERVE_ZERO_FRACTION: i64 = 1024;

const FOR_SCRIPTS: i64 = HEX_TAG | HEX_AMP | HEX_APOS | HEX_QUOT;

/// PHP's `(object) []`: the one empty array that is written as `{}`.
#[derive(Debug)]
pub struct EmptyObject;

impl Object for EmptyObject {}

/// `json_encode($value, $flags)`.
pub fn encode(value: &Value, flags: i64) -> String {
    let mut out = String::new();
    write(&mut out, value, flags);

    out
}

/// `Js::from($value)`: a JavaScript expression that's safe in a script and in an attribute.
pub fn script(value: &Value) -> String {
    let json = encode(value, FOR_SCRIPTS);
    if value.kind() == ValueKind::String {
        return format!("'{}'", &json[1..json.len() - 1]);
    }
    if json == "[]" || json == "{}" || !json.starts_with(['{', '[']) {
        return json;
    }
    let text = encode(&Value::from(json), FOR_SCRIPTS);

    format!("JSON.parse('{}')", &text[1..text.len() - 1])
}

fn write(out: &mut String, value: &Value, flags: i64) {
    match value.kind() {
        ValueKind::Undefined | ValueKind::None => out.push_str("null"),
        ValueKind::Bool => out.push_str(if value.is_true() { "true" } else { "false" }),
        ValueKind::Number if value.is_integer() => out.push_str(&value.to_string()),
        ValueKind::Number => write_float(out, f64::try_from(value.clone()).unwrap_or_default(), flags),
        ValueKind::Seq | ValueKind::Iterable => {
            write_all(out, ['[', ']'], value, |out, item| write(out, item, flags));
        }
        ValueKind::Map if value.len() == Some(0) => out.push_str("[]"),
        ValueKind::Map => write_all(out, ['{', '}'], value, |out, key| {
            write_string(out, &super::php::text(key), flags);
            out.push(':');
            write(out, &value.get_item(key).unwrap_or_default(), flags);
        }),
        _ if value.downcast_object_ref::<EmptyObject>().is_some() => out.push_str("{}"),
        _ => write_string(out, &super::php::text(value), flags),
    }
}

fn write_all(out: &mut String, [open, close]: [char; 2], value: &Value, write: impl Fn(&mut String, &Value)) {
    out.push(open);
    for (index, item) in value.try_iter().into_iter().flatten().enumerate() {
        if index > 0 {
            out.push(',');
        }
        write(out, &item);
    }
    out.push(close);
}

fn write_float(out: &mut String, float: f64, flags: i64) {
    let text = numbers::float_repr(float);
    let is_whole = !text.contains(['.', 'e']);
    out.push_str(&text);
    if is_whole && flags & PRESERVE_ZERO_FRACTION != 0 {
        out.push_str(".0");
    }
}

fn write_string(out: &mut String, text: &str, flags: i64) {
    let has = |flag| flags & flag != 0;
    out.push('"');
    for letter in text.chars() {
        match letter {
            '"' if has(HEX_QUOT) => out.push_str("\\u0022"),
            '"' => out.push_str("\\\""),
            '<' if has(HEX_TAG) => out.push_str("\\u003C"),
            '>' if has(HEX_TAG) => out.push_str("\\u003E"),
            '&' if has(HEX_AMP) => out.push_str("\\u0026"),
            '\'' if has(HEX_APOS) => out.push_str("\\u0027"),
            '\\' => out.push_str("\\\\"),
            '/' if !has(UNESCAPED_SLASHES) => out.push_str("\\/"),
            '\u{8}' => out.push_str("\\b"),
            '\u{c}' => out.push_str("\\f"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            ' '..='\u{7f}' => out.push(letter),
            letter if has(UNESCAPED_UNICODE) && letter > '\u{7f}' && !matches!(letter, '\u{2028}' | '\u{2029}') => {
                out.push(letter);
            }
            letter => {
                for unit in letter.encode_utf16(&mut [0; 2]) {
                    write!(out, "\\u{unit:04x}").expect("writing to a string succeeds");
                }
            }
        }
    }
    out.push('"');
}
