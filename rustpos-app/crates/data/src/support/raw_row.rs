//! Rows read as PDO gives them to PHP: whole numbers as numbers, everything else as text.

use laravel::db::{self, Driver, FromRow, Row};
use serde_json::{Map, Value};

use super::shared;

/// A row whose columns were all selected with [`text`].
pub struct TextRow(pub Vec<Option<String>>);

impl FromRow for TextRow {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        (0..row.len())
            .map(|index| row.try_get(index))
            .collect::<laravel::Result<_>>()
            .map(Self)
    }
}

/// Selects a column as text. `column` is a name in the code, never input.
pub fn text(column: &str) -> laravel::Result<db::Raw> {
    let kind = if shared::connection()?.driver() == Driver::Postgres {
        "TEXT"
    } else {
        "CHAR"
    };

    Ok(db::raw!(db::AssertSqlSafe(format!("CAST({column} AS {kind})"))))
}

impl TextRow {
    /// The row by name. Each column comes with its name and whether it holds whole numbers.
    pub fn named<'a>(self, columns: impl Iterator<Item = (&'a str, bool)>) -> laravel::Result<Map<String, Value>> {
        let fields = columns.zip(self.0).map(|((name, is_integer), value)| {
            let value = match value {
                None => Value::Null,
                Some(text) if is_integer => serde_json::from_str(&text)?,
                Some(text) => Value::String(text),
            };

            Ok((name.to_owned(), value))
        });

        fields.collect()
    }
}
