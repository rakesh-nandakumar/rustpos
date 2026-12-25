//! Rows of any table, every value as the bytes of its text: what PHP's `(string)` casts, and what a
//! SQL file holds. Nothing is read into a type on the way, so nothing is rounded.

use std::collections::BTreeMap;

use laravel::db::{self, AssertSqlSafe, Builder, Connection};

use crate::support::shared::{SHARED, SNAPSHOT};

/// A row by column. Its columns come in alphabetical order, as a file lists them.
pub type Row = BTreeMap<String, Option<Vec<u8>>>;

/// A database that rows are copied from or to: this installation's, or the test server's.
#[derive(Clone, Debug)]
pub struct Side(String);

impl Side {
    pub fn shared() -> Self {
        Self(SHARED.to_owned())
    }

    /// The shared database again, on sessions that read one moment's view in a transaction.
    pub fn snapshot() -> Self {
        Self(SNAPSHOT.to_owned())
    }

    pub fn named(connection: &str) -> Self {
        Self(connection.to_owned())
    }

    pub fn connection(&self) -> laravel::Result<Connection> {
        db::connection(&self.0)
    }

    /// `DB::table($table)`.
    pub fn table(&self, name: &str) -> Builder {
        db::table(name.to_owned()).connection(self.0.clone())
    }
}

pub fn quoted(column: &str) -> String {
    format!("`{}`", column.replace('`', "``"))
}

/// The rows of `query`, with the columns named. They are names from the database's own catalog.
pub async fn get(query: Builder, columns: &[String]) -> laravel::Result<Vec<Row>> {
    let selected: Vec<db::Raw> = columns
        .iter()
        .map(|column| db::raw!(AssertSqlSafe(format!("HEX(CAST({} AS BINARY))", quoted(column)))))
        .collect();
    let rows = query.select(selected).get::<crate::support::raw_row::TextRow>().await?;

    rows.into_iter()
        .map(|row| {
            columns
                .iter()
                .cloned()
                .zip(row.0)
                .map(|(column, value)| Ok((column, value.map(|hex| unhex(hex.as_bytes())).transpose()?)))
                .collect()
        })
        .collect()
}

/// `bin2hex()`.
pub fn hex(bytes: &[u8]) -> String {
    const DIGITS: &[u8; 16] = b"0123456789abcdef";

    bytes
        .iter()
        .flat_map(|byte| [byte >> 4, byte & 15])
        .map(|digit| char::from(DIGITS[usize::from(digit)]))
        .collect()
}

/// `hex2bin()`.
pub fn unhex(hex: &[u8]) -> laravel::Result<Vec<u8>> {
    let digit = |byte: u8| {
        char::from(byte)
            .to_digit(16)
            .ok_or_else(|| super::refused("Invalid hexadecimal value."))
    };
    if !hex.len().is_multiple_of(2) {
        return Err(super::refused("Invalid hexadecimal value."));
    }

    hex.chunks(2)
        .map(|pair| Ok((digit(pair[0])? * 16 + digit(pair[1])?) as u8))
        .collect()
}

/// A value as text, for comparing and binding. Numbers, ids and JSON are text.
pub fn text<'a>(row: &'a Row, column: &str) -> Option<&'a str> {
    std::str::from_utf8(row.get(column)?.as_deref()?).ok()
}
