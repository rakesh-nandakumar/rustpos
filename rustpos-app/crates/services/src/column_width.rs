//! Port of `App\Support\ColumnWidth`: how many characters a column will accept.
//!
//! PHP remembers each answer for one request; here the database is asked each time, so a
//! migration run by PHP shows at once.

use laravel::db::{self, Driver};

use crate::support::shared;

/// The column's width, or `intended` when the database doesn't say.
pub async fn of(table: &str, column: &str, intended: i64) -> laravel::Result<i64> {
    Ok(read(table, column).await.unwrap_or_default().unwrap_or(intended))
}

async fn read(table: &str, column: &str) -> laravel::Result<Option<i64>> {
    let connection = shared::connection()?;
    let sql = match connection.driver() {
        Driver::Postgres => {
            "SELECT format_type(a.atttypid, a.atttypmod) FROM pg_attribute a \
             JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace \
             WHERE n.nspname = current_schema() AND c.relname = $1 AND a.attname = $2 AND a.attnum > 0 \
             AND NOT a.attisdropped"
        }
        _ => {
            "SELECT CAST(column_type AS CHAR) FROM information_schema.columns \
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?"
        }
    };
    let found: Option<Option<String>> = connection
        .query(db::AssertSqlSafe(sql.to_owned()))
        .bind(table.to_owned())
        .bind(column.to_owned())
        .scalar::<Option<String>>()
        .await?;

    Ok(found.flatten().and_then(|kind| width(&kind)))
}

/// The number of the first `(digits)` in a type such as `varchar(20)`.
fn width(kind: &str) -> Option<i64> {
    kind.split('(').skip(1).find_map(|rest| {
        let (digits, _) = rest.split_once(')')?;

        (!digits.is_empty() && digits.bytes().all(|byte| byte.is_ascii_digit()))
            .then(|| digits.parse().ok())
            .flatten()
    })
}
