//! `App\Services\Tenancy\DatabaseTransfer\SqlArchive`: a deliberately small SQL grammar. An
//! uploaded file is read line by line and its SQL is never sent to the database.

use std::fmt::Write;

use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use indexmap::IndexMap;
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::rows::{self, Row, hex};
use super::transfer_schema::{TransferSchema, external_name};
use super::{max_bytes, max_rows, refused};
use crate::support::json::encode as json_encode;

pub const BODY_HEADER: &str = "-- Business database. Strings are UTF-8 hex literals for lossless SQL portability.\n";
const HEADER: &str = "-- BUSINESS-DATABASE ";

/// The rows of a file, by table, shared tables first.
pub type Tables = IndexMap<String, Vec<Row>>;

#[derive(Debug)]
pub struct Archive {
    pub business: String,
    pub created_at: String,
    pub rows: Tables,
}

pub fn table_definition(schema: &TransferSchema, table: &str) -> laravel::Result<String> {
    let definition = schema.definition(table)?;
    let columns: Vec<String> = schema
        .columns(table)?
        .iter()
        .map(|name| {
            let column = &definition.columns[name];
            let required = if column.nullable { "" } else { " NOT NULL" };

            format!("`{name}` {}{required}", column.kind)
        })
        .collect();
    let keys = definition.unique.iter().map(|index| {
        let kind = if index.primary { "PRIMARY KEY" } else { "UNIQUE" };
        let columns: Vec<&str> = index
            .columns
            .iter()
            .map(|column| column.as_deref().unwrap_or(""))
            .collect();

        format!("{kind} (`{}`)", columns.join("`, `"))
    });
    let parts: Vec<String> = columns.into_iter().chain(keys).collect();

    Ok(format!(
        "CREATE TABLE `{}` ({});",
        external_name(table),
        parts.join(", ")
    ))
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Kind {
    Number,
    Binary,
    Text,
}

/// Writes one table's rows. The types are read once, not for every value.
pub struct RowEncoder {
    prefix: String,
    columns: Vec<(String, Kind)>,
}

impl RowEncoder {
    pub fn new(schema: &TransferSchema, table: &str) -> laravel::Result<Self> {
        let definition = schema.definition(table)?;
        let columns: Vec<(String, Kind)> = schema
            .columns(table)?
            .into_iter()
            .map(|name| {
                let kind = definition.columns[&name].kind.to_lowercase();
                let has = |words: &[&str]| words.iter().any(|word| kind.contains(word));
                let kind = if has(&["int", "decimal", "numeric", "real", "double", "float"]) {
                    Kind::Number
                } else if has(&["blob", "binary"]) {
                    Kind::Binary
                } else {
                    Kind::Text
                };

                (name, kind)
            })
            .collect();

        Ok(Self {
            prefix: prefix(table, columns.iter().map(|(name, _)| name)),
            columns,
        })
    }

    pub fn encode(&self, row: &Row) -> String {
        let mut line = self.prefix.clone();
        for (index, (name, kind)) in self.columns.iter().enumerate() {
            if index > 0 {
                line.push_str(", ");
            }
            match row.get(name).and_then(Option::as_deref) {
                None => line.push_str("NULL"),
                Some(value) if *kind == Kind::Number && is_numeric(value) => {
                    line.push_str(&String::from_utf8_lossy(value));
                }
                Some(value) if *kind == Kind::Binary => {
                    write!(line, "X'{}'", hex(value)).expect("writing to a string succeeds");
                }
                Some(value) => {
                    write!(line, "CAST(X'{}' AS CHAR)", hex(value)).expect("writing to a string succeeds");
                }
            }
        }
        line.push_str(");\n");

        line
    }
}

fn prefix<'a>(table: &str, columns: impl Iterator<Item = &'a String>) -> String {
    let columns: Vec<&str> = columns.map(String::as_str).collect();

    format!(
        "INSERT INTO `{}` (`{}`) VALUES (",
        external_name(table),
        columns.join("`, `")
    )
}

/// `is_numeric()`.
pub fn is_numeric(value: &[u8]) -> bool {
    let Ok(text) = std::str::from_utf8(value) else {
        return false;
    };
    let trimmed = text.trim_matches([' ', '\t', '\n', '\r', '\u{b}', '\u{c}']);

    trimmed
        .bytes()
        .all(|byte| byte.is_ascii_digit() || b"+-.eE".contains(&byte))
        && trimmed.parse::<f64>().is_ok()
}

/// The first line: what the file is, from which business, for which schema, and its checksum.
/// `counts` keeps the tables' order.
pub async fn header(
    schema: &TransferSchema,
    counts: &[(String, u64)],
    business: &str,
    hash: &str,
) -> laravel::Result<String> {
    let mut by_table = Map::new();
    for (table, count) in counts {
        by_table.insert(table.clone(), json!(count));
    }
    let mut manifest = Map::new();
    manifest.insert("format".into(), json!("business-database"));
    manifest.insert("version".into(), json!(1));
    manifest.insert("business".into(), json!(business));
    manifest.insert(
        "created_at".into(),
        json!(crate::support::clock::iso8601(crate::support::clock::now())),
    );
    manifest.insert("schema".into(), json!(schema.fingerprint().await?));
    manifest.insert("counts".into(), Value::Object(by_table));
    manifest.insert("sha256".into(), json!(hash));

    Ok(format!(
        "{HEADER}{}\n",
        STANDARD.encode(json_encode(&Value::Object(manifest)))
    ))
}

pub async fn encode(schema: &TransferSchema, rows: &Tables, business: &str) -> laravel::Result<String> {
    let too_large = || refused("The database exceeds the configured export size limit.");
    let limit = max_bytes();
    let mut body = BODY_HEADER.to_owned();
    let mut counts = Vec::new();
    for (table, _) in schema.all() {
        body.push_str(&table_definition(schema, table)?);
        body.push('\n');
        let encoder = RowEncoder::new(schema, table)?;
        let rows = rows.get(table).map(Vec::as_slice).unwrap_or_default();
        for row in rows {
            body.push_str(&encoder.encode(row));
            if body.len() as u64 > limit {
                return Err(too_large());
            }
        }
        counts.push((table.clone(), rows.len() as u64));
    }
    let hash = hex(&Sha256::digest(body.as_bytes()));
    let sql = header(schema, &counts, business, &hash).await? + &body;
    if sql.len() as u64 > limit {
        return Err(too_large());
    }

    Ok(sql)
}

/// Reads a file back, refusing anything that this program would not have written.
pub async fn decode(schema: &TransferSchema, sql: &[u8]) -> laravel::Result<Archive> {
    let unreadable = || refused("Invalid database format. Upload an unchanged SQL export from Master Control.");
    let metadata = || refused("Invalid business metadata in the database archive.");

    if sql.len() as u64 > max_bytes() {
        return Err(refused("The uploaded database exceeds the size limit."));
    }
    let end = sql.iter().position(|byte| *byte == b'\n');
    let (first, body) = match end {
        Some(end) => (&sql[..end], &sql[end + 1..]),
        None => (sql, &sql[sql.len()..]),
    };
    let manifest: Value = first
        .strip_prefix(HEADER.as_bytes())
        .and_then(|encoded| STANDARD.decode(encoded).ok())
        .and_then(|json| serde_json::from_slice(&json).ok())
        .ok_or_else(unreadable)?;

    if manifest["format"].as_str() != Some("business-database") || manifest["version"].as_u64() != Some(1) {
        return Err(refused("Unsupported database export version."));
    }
    let business = manifest["business"]
        .as_str()
        .filter(|business| business.chars().count() <= 255)
        .ok_or_else(metadata)?;
    let counts: Map<String, Value> = match &manifest["counts"] {
        Value::Object(counts) => counts.clone(),
        Value::Array(items) => items
            .iter()
            .cloned()
            .enumerate()
            .map(|(i, v)| (i.to_string(), v))
            .collect(),
        _ => return Err(metadata()),
    };
    let created_at = manifest["created_at"]
        .as_str()
        .filter(|created| created.len() <= 64)
        .filter(|_| counts.keys().all(|table| schema.definition(table).is_ok()))
        .ok_or_else(|| refused("Invalid export metadata."))?;
    if manifest["schema"].as_str() != Some(schema.fingerprint().await?.as_str()) {
        return Err(refused(
            "Database schemas differ. Update both installations to the same schema before transferring data.",
        ));
    }
    if manifest["sha256"].as_str() != Some(hex(&Sha256::digest(body)).as_str()) {
        return Err(refused("The SQL file is incomplete or modified (checksum mismatch)."));
    }

    let mut lines = body.split(|byte| *byte == b'\n');
    if lines.next() != Some(BODY_HEADER.trim_end_matches('\n').as_bytes()) {
        return Err(refused("Invalid SQL archive header."));
    }
    let mut rows = Tables::new();
    let mut total: u64 = 0;
    for (table, _) in schema.all() {
        let name = external_name(table);
        let columns = schema.columns(table)?;
        if lines.next() != Some(table_definition(schema, table)?.as_bytes()) {
            return Err(refused(format!("Missing or invalid table definition: {name}.")));
        }
        let count = counts
            .get(table)
            .and_then(Value::as_u64)
            .filter(|count| {
                total = total.saturating_add(*count);

                total <= max_rows()
            })
            .ok_or_else(|| refused("Invalid or excessive row count in database archive."))?;
        let prefix = prefix(table, columns.iter());
        let mut read = Vec::new();
        for _ in 0..count {
            let line = lines.next().unwrap_or_default();
            if !line.starts_with(prefix.as_bytes()) || !line.ends_with(b");") {
                return Err(refused(format!("Invalid data statement in {name}.")));
            }
            let values = line.get(prefix.len()..line.len() - 2).unwrap_or_default();
            let tokens = tokens(values);
            if tokens.len() != columns.len() {
                return Err(refused(format!("Incorrect column count in {name}.")));
            }
            let row = columns
                .iter()
                .zip(tokens)
                .map(|(column, token)| {
                    let value =
                        value(token).ok_or_else(|| refused(format!("Unsafe or invalid SQL value in {name}.")))?;

                    Ok((column.clone(), value))
                })
                .collect::<laravel::Result<Row>>()?;
            read.push(row);
        }
        rows.insert(table.clone(), read);
    }
    if lines.next() != Some(&b""[..]) || lines.next().is_some() {
        return Err(refused("Unexpected SQL statements or trailing content."));
    }

    Ok(Archive {
        business: business.to_owned(),
        created_at: created_at.to_owned(),
        rows,
    })
}

/// `explode(', ', $values)`.
fn tokens(values: &[u8]) -> Vec<&[u8]> {
    let mut tokens = Vec::new();
    let mut start = 0;
    let mut at = 0;
    while at + 1 < values.len() {
        if &values[at..at + 2] == b", " {
            tokens.push(&values[start..at]);
            at += 2;
            start = at;
        } else {
            at += 1;
        }
    }
    tokens.push(&values[start..]);

    tokens
}

/// What a value of the file stands for, or `None` when it is anything else.
fn value(token: &[u8]) -> Option<Option<Vec<u8>>> {
    if token == b"NULL" {
        return Some(None);
    }
    if is_literal_number(token) {
        return Some(Some(token.to_vec()));
    }
    let quoted = token
        .strip_prefix(b"X'")
        .and_then(|rest| rest.strip_suffix(b"'"))
        .or_else(|| {
            token
                .strip_prefix(b"CAST(X'")
                .and_then(|rest| rest.strip_suffix(b"' AS CHAR)"))
        })?;
    if !quoted.iter().all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f')) {
        return None;
    }

    rows::unhex(quoted).ok().map(Some)
}

/// `-?\d+(\.\d+)?([eE][+-]?\d+)?`, and nothing else.
fn is_literal_number(token: &[u8]) -> bool {
    let digits = |from: &[u8]| from.iter().take_while(|byte| byte.is_ascii_digit()).count();
    let mut rest = token.strip_prefix(b"-").unwrap_or(token);
    let whole = digits(rest);
    if whole == 0 {
        return false;
    }
    rest = &rest[whole..];
    if let Some(fraction) = rest.strip_prefix(b".") {
        let count = digits(fraction);
        if count == 0 {
            return false;
        }
        rest = &fraction[count..];
    }
    if let Some(exponent) = rest.strip_prefix(b"e").or_else(|| rest.strip_prefix(b"E")) {
        let exponent = exponent
            .strip_prefix(b"+")
            .or_else(|| exponent.strip_prefix(b"-"))
            .unwrap_or(exponent);
        let count = digits(exponent);
        if count == 0 {
            return false;
        }
        rest = &exponent[count..];
    }

    rest.is_empty()
}

#[cfg(test)]
mod tests {
    use super::{is_literal_number, is_numeric, tokens, value};

    #[test]
    fn only_the_grammar_is_a_value() {
        assert_eq!(value(b"NULL"), Some(None));
        assert_eq!(value(b"-12.50"), Some(Some(b"-12.50".to_vec())));
        assert_eq!(value(b"X'6869'"), Some(Some(b"hi".to_vec())));
        assert_eq!(value(b"CAST(X'6869' AS CHAR)"), Some(Some(b"hi".to_vec())));
        for refused in [
            &b"'hi'"[..],
            b"1;DROP TABLE users",
            b"X'6G'",
            b"X'686'",
            b"X'AB'",
            b"",
            b"+1",
            b".5",
            b"1.",
        ] {
            assert_eq!(value(refused), None, "{}", String::from_utf8_lossy(refused));
        }
    }

    #[test]
    fn numbers_and_tokens_are_read_as_php_reads_them() {
        assert!(is_numeric(b" 1.5e3") && is_numeric(b".5") && !is_numeric(b"inf") && !is_numeric(b"1a"));
        assert!(is_literal_number(b"1E+5") && !is_literal_number(b"1e"));
        assert_eq!(tokens(b""), [b""]);
        assert_eq!(tokens(b"1, NULL, 2"), [&b"1"[..], b"NULL", b"2"]);
    }
}
