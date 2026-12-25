//! What reading either of VISVAM's two data sets shares. Nothing here touches the database. A
//! data file is pinned by its hash: a changed file is a new data set, which needs its own
//! reviewed load.

use std::path::Path;

use serde_json::Value;
use sha2::{Digest, Sha256};

use crate::support::{exceptions, json, php};

/// The folder of `database/data/` that holds VISVAM's files.
pub const FOLDER: &str = "visvam-traders";

/// What the legacy system prints in a city or contact field left empty.
pub const PLACEHOLDERS: [&str; 3] = ["DEF", "MR", "MR."];

/// The most a stock quantity column holds (decimal 12,4).
pub const MAX_QUANTITY: f64 = 99_999_999.999_9;

const MAX_MONEY: f64 = 9_999_999_999.99;

/// A data file, with the hash and the number of rows of the data set that was reviewed.
#[derive(Clone, Copy, Debug)]
pub struct Pinned {
    pub file: &'static str,
    pub sha256: &'static str,
    pub rows: usize,
}

pub const SUPPLIER_MASTER: Pinned = Pinned {
    file: "visvam_traders_supplier_master.json",
    sha256: "435c4c6699b8ad6991121a8a24ed6815d992a8a74ea7f7311258e111270b7c7c",
    rows: 547,
};

#[derive(Clone, Debug)]
pub struct Supplier {
    pub code: String,
    pub name: String,
    pub category: Option<String>,
    pub city: Option<String>,
    pub contact_person: Option<String>,
    pub phone: Option<String>,
    pub fax: Option<String>,
    pub credit_days: Option<i64>,
}

/// One row of a data set, checked and ready to become a product.
#[derive(Clone, Debug)]
pub struct Item {
    pub row: usize,
    pub sku: String,
    pub barcode: Option<String>,
    pub name: String,
    pub selling_price: f64,
    pub cost: Option<f64>,
    pub max_discount: f64,
    /// `fixed` or `percentage`.
    pub max_discount_type: &'static str,
    pub quantity: f64,
    pub opening_quantity: f64,
    pub fractional: bool,
    pub supplier_code: String,
    pub flags: Vec<&'static str>,
    /// The row as delivered.
    pub original: Value,
}

/// The decoded file, once it is known to be the reviewed one. `kind` ends the message for a file
/// that holds neither a list nor an object.
pub fn read(directory: &Path, pinned: &Pinned, kind: &str) -> laravel::Result<Value> {
    let file = pinned.file;
    let contents = std::fs::read(directory.join(file))
        .map_err(|_| exceptions::runtime(format!("VISVAM source {file} is missing or unreadable.")))?;
    if hash(&contents) != pinned.sha256 {
        return Err(exceptions::runtime(format!(
            "VISVAM source {file} differs from the reviewed file. A changed data set needs a new import."
        )));
    }

    let data: Value = serde_json::from_slice(&contents)?;
    if !data.is_array() && !data.is_object() {
        return Err(exceptions::runtime(format!("VISVAM source {file} is not {kind}.")));
    }

    Ok(data)
}

/// A checkout may turn LF into CRLF; the data is the same.
fn hash(mut contents: &[u8]) -> String {
    let mut hasher = Sha256::new();
    while let Some(at) = contents.windows(2).position(|pair| pair == b"\r\n") {
        hasher.update(&contents[..at]);
        contents = &contents[at + 1..];
    }
    hasher.update(contents);

    hasher.finalize().iter().map(|byte| format!("{byte:02x}")).collect()
}

/// The values of a list or an object under `key`; none when there is neither.
pub fn children<'a>(value: &'a Value, key: &str) -> Vec<&'a Value> {
    json::values(&value[key]).unwrap_or_default()
}

/// A scalar as trimmed text. Empty text is no text.
pub fn text(value: &Value) -> Option<String> {
    let text = match value {
        Value::String(text) => text.clone(),
        Value::Number(number) if number.is_f64() => php::float_to_string(number.as_f64()?),
        Value::Number(number) => number.to_string(),
        Value::Bool(true) => "1".to_owned(),
        _ => return None,
    };
    let text = php::trim(&text);

    (!text.is_empty()).then(|| text.to_owned())
}

/// A value that the legacy system filled in to mean "nothing entered" is no value.
pub fn meaningful(value: &Value) -> Option<String> {
    text(value).filter(|text| !PLACEHOLDERS.contains(&text.to_uppercase().as_str()))
}

/// Upper case and single spaces: how item codes and names are compared.
pub fn key(value: &str) -> String {
    let mut collapsed = String::with_capacity(value.len());
    let mut in_space = false;
    for c in php::trim(value).chars() {
        if c.is_whitespace() || c == '\u{180e}' {
            if !in_space {
                collapsed.push(' ');
            }
            in_space = true;
        } else {
            collapsed.push(c);
            in_space = false;
        }
    }

    collapsed.to_uppercase()
}

/// An amount the database can hold. Text is not a number here.
pub fn money(value: &Value) -> Option<f64> {
    value
        .as_f64()
        .filter(|amount| amount.is_finite() && (0.0..=MAX_MONEY).contains(amount))
}

/// A quantity with no more decimals than a stock column keeps.
pub fn quantity(value: &Value) -> Option<f64> {
    value
        .as_f64()
        .filter(|quantity| quantity.is_finite() && (quantity - php::round(*quantity, 4)).abs() <= 0.000_001)
}

/// `SUP0001`.
pub fn is_supplier_code(code: &str) -> bool {
    code.strip_prefix("SUP")
        .is_some_and(|digits| digits.len() == 4 && digits.bytes().all(|byte| byte.is_ascii_digit()))
}

/// The first `{code}-{n}` that no row has and no row will have, for a repeated item code.
pub fn suffixed(
    code: &str,
    given: &std::collections::HashSet<String>,
    taken: &std::collections::HashSet<String>,
) -> String {
    let mut n = 2;
    loop {
        let candidate = format!("{code}-{n}");
        let wanted = key(&candidate);
        if !given.contains(&wanted) && !taken.contains(&wanted) {
            return candidate;
        }
        n += 1;
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    #[test]
    fn a_checkout_with_windows_line_ends_is_the_same_data() {
        assert_eq!(hash(b"[\r\n1\r\n]\r"), hash(b"[\n1\n]\r"));
    }

    #[test]
    fn compares_codes_and_names_as_php_does() {
        assert_eq!(key("  ab   12\t\u{a0}c "), "AB 12 C");
        assert_eq!(text(&json!(12.5)).as_deref(), Some("12.5"));
        assert_eq!(text(&json!("  ")), None);
        assert_eq!(meaningful(&json!("mr.")), None);
        assert_eq!(money(&json!("12")), None);
        assert_eq!(quantity(&json!(1.00001)), None);
        assert!(is_supplier_code("SUP0549") && !is_supplier_code("SUP549"));
    }
}
