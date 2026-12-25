//! `App\Services\Platform\PlatformCopy`: replaces the other instance's database with a copy of this
//! one: tables, rows and views.

use laravel::db::{self, AssertSqlSafe, Connection, Transaction};
use laravel::stream::TryStreamExt;
use laravel::task;
use serde::Serialize;
use serde_json::{Value, json};

use super::platform_link::{self, refused};
use crate::support::{clock, exceptions, php_cache};

/// Copied as empty tables: this instance's sign-ins mustn't work on the other one, and its waiting
/// jobs mustn't run a second time there.
pub const STRUCTURE_ONLY: [&str; 5] = ["sessions", "cache", "cache_locks", "jobs", "job_batches"];

const LAST_RUN: &str = "platform-copy:last";
const LOCK: &str = "platform-copy";
const BATCH_ROWS: usize = 500;
const BATCH_BYTES: usize = 1_048_576;
/// `Cache::forever()` of the database store: ten years.
const FOREVER: i64 = 315_360_000;

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Copied {
    pub tables: u64,
    pub views: u64,
    pub rows: u64,
}

/// How the last copy went: `status`, `at` and, once it's done, the counts.
pub async fn last_run() -> laravel::Result<Option<Value>> {
    php_cache::value(LAST_RUN).await
}

/// Copies everything over. It goes on to the end even when whoever asked stops waiting.
pub async fn run(admin_id: u64) -> laravel::Result<Copied> {
    task::spawn(copy_all(admin_id))
        .await
        .map_err(|_| refused("The copy stopped part-way, so the test instance is incomplete. Run it again."))?
}

async fn copy_all(admin_id: u64) -> laravel::Result<Copied> {
    let peer = platform_link::peer().await?;
    let source = platform_link::source().await?;
    assert_distinct(&source, &peer).await?;

    // A server's lock, on a connection that is kept for it: MySQL lets it go when the connection
    // ends, even if this process is killed.
    let mut held = peer.begin().await?;
    let got: Option<i64> = held
        .query(AssertSqlSafe(format!("SELECT GET_LOCK('{LOCK}', 0)")))
        .scalar()
        .await?;
    if got != Some(1) {
        return Err(refused("A copy to the test instance is already running."));
    }

    let mut started = false;
    remember("running", None).await?;
    tracing::info!(central_admin_id = admin_id, "Platform copy started.");

    let result = async {
        assert_writable(&peer).await?;
        let copied = copy(&source, &peer, &mut started).await?;
        remember("completed", Some(copied)).await?;
        tracing::info!(central_admin_id = admin_id, ?copied, "Platform copy completed.");

        Ok(copied)
    }
    .await;

    // The server drops the lock with the connection anyway.
    let _ = held
        .query(AssertSqlSafe(format!("SELECT RELEASE_LOCK('{LOCK}')")))
        .scalar::<i64>()
        .await;
    let _ = held.rollback().await;

    match result {
        Ok(copied) => Ok(copied),
        Err(error) => {
            remember("failed", None).await?;
            // A driver's message can name accounts, hosts and rows, so it isn't logged.
            tracing::error!(central_admin_id = admin_id, "Platform copy failed.");
            if exceptions::is(&error, platform_link::EXCEPTION) {
                return Err(error);
            }

            Err(refused(if started {
                "The copy stopped part-way, so the test instance is incomplete. Run it again. This database was not changed."
            } else {
                "The copy could not start. Nothing was changed."
            }))
        }
    }
}

async fn copy(source: &Connection, peer: &Connection, started: &mut bool) -> laravel::Result<Copied> {
    // One snapshot of every table, read without locking anyone's writes.
    let mut from = source.begin().await?;
    let schema: String = from.query("SELECT DATABASE()").scalar().await?.unwrap_or_default();

    let (mut tables, mut views) = (Vec::new(), Vec::new());
    for (name, kind) in pairs(&mut from, "SHOW FULL TABLES".to_owned()).await? {
        match kind.as_str() {
            "VIEW" => views.push(name),
            "BASE TABLE" => tables.push(name),
            _ => {}
        }
    }
    if tables.is_empty() {
        return Err(refused("This database has no tables to copy. Nothing was changed."));
    }

    // Every definition is read before the first statement that destroys something.
    let mut table_sql = Vec::new();
    for table in &tables {
        let sql = format!("SHOW CREATE TABLE {}", quote(table));
        table_sql.extend(pairs(&mut from, sql).await?.into_iter().map(|(_, sql)| sql));
    }
    let mut view_sql = Vec::new();
    for view in &views {
        let sql = format!("SHOW CREATE VIEW {}", quote(view));
        for (_, sql) in pairs(&mut from, sql).await? {
            view_sql.push(without_definer(&sql).replace(&format!("{}.", quote(&schema)), ""));
        }
    }

    *started = true;
    let mut to = peer.begin().await?;
    let present = pairs(&mut to, "SHOW FULL TABLES".to_owned()).await?;
    to.rollback().await?;
    for (name, kind) in present {
        let kind = if kind == "VIEW" { "VIEW" } else { "TABLE" };
        statement(peer, format!("DROP {kind} IF EXISTS {}", quote(&name))).await?;
    }
    for sql in table_sql {
        statement(peer, sql).await?;
    }

    let mut rows = 0;
    for table in &tables {
        if !STRUCTURE_ONLY.contains(&table.as_str()) {
            rows += copy_rows(&mut from, peer, table).await?;
        }
    }

    create_views(peer, view_sql).await?;
    from.commit().await?;

    Ok(Copied {
        tables: tables.len() as u64,
        views: views.len() as u64,
        rows,
    })
}

/// How a column's bytes are written back.
#[derive(Clone, Copy)]
enum Kind {
    Bytes,
    Float,
    Text,
}

/// Rows travel as the hexadecimal text of their bytes, so nothing is read into a type on the way.
async fn copy_rows(from: &mut Transaction<'_>, peer: &Connection, table: &str) -> laravel::Result<u64> {
    let mut columns = Vec::new();
    let described = from
        .query(AssertSqlSafe(format!("SHOW COLUMNS FROM {}", quote(table))))
        .select()
        .await?;
    for column in &described {
        let name = text(column, 0)?;
        let kind = text(column, 1)?.to_ascii_lowercase();
        let extra = text(column, 5)?.to_ascii_uppercase();
        // A generated column is worked out again there, and takes no value.
        if extra
            .split(|c: char| !(c.is_ascii_alphanumeric() || c == '_'))
            .any(|word| matches!(word, "VIRTUAL" | "STORED" | "PERSISTENT"))
        {
            continue;
        }
        let kind = if ["blob", "binary", "bit", "geometry", "point", "polygon", "linestring"]
            .iter()
            .any(|binary| kind.contains(binary))
        {
            Kind::Bytes
        } else if kind.starts_with("float") || kind.starts_with("double") {
            Kind::Float
        } else {
            Kind::Text
        };
        columns.push((name, kind));
    }

    let selected: Vec<String> = columns
        .iter()
        .map(|(name, kind)| {
            let column = quote(name);
            match kind {
                Kind::Float => format!("HEX(CAST({column} + 0e0 AS BINARY))"),
                _ => format!("HEX(CAST({column} AS BINARY))"),
            }
        })
        .collect();
    let names: Vec<String> = columns.iter().map(|(name, _)| quote(name)).collect();
    let insert = format!("INSERT INTO {} ({}) VALUES ", quote(table), names.join(", "));
    let select = format!("SELECT {} FROM {}", selected.join(", "), quote(table));

    let mut to = peer.begin().await?;
    let (mut batch, mut batched, mut bytes, mut total) = (String::new(), 0, 0, 0u64);
    {
        let mut cursor = from.query(AssertSqlSafe(select)).cursor();
        while let Some(row) = cursor.try_next().await? {
            batch.push_str(if batched == 0 { "(" } else { ",(" });
            for (index, (_, kind)) in columns.iter().enumerate() {
                if index > 0 {
                    batch.push(',');
                }
                match row.try_get::<Option<String>>(index)? {
                    None => batch.push_str("NULL"),
                    Some(hex) => {
                        bytes += hex.len() / 2;
                        match kind {
                            Kind::Bytes => {
                                batch.push_str("X'");
                                batch.push_str(&hex);
                                batch.push('\'');
                            }
                            _ => {
                                batch.push_str("CAST(X'");
                                batch.push_str(&hex);
                                batch.push_str("' AS CHAR)");
                            }
                        }
                    }
                }
            }
            batch.push(')');
            batched += 1;
            total += 1;
            if batched >= BATCH_ROWS || bytes >= BATCH_BYTES {
                to.query(AssertSqlSafe(format!("{insert}{batch}"))).unprepared().await?;
                batch.clear();
                (batched, bytes) = (0, 0);
            }
        }
    }
    if batched > 0 {
        to.query(AssertSqlSafe(format!("{insert}{batch}"))).unprepared().await?;
    }
    to.commit().await?;

    Ok(total)
}

/// A view may read another one, so the rest are tried again until a round creates none.
async fn create_views(peer: &Connection, mut views: Vec<String>) -> laravel::Result<()> {
    while !views.is_empty() {
        let before = views.len();
        let mut left = Vec::new();
        let mut failed = None;
        for sql in views {
            if let Err(error) = statement(peer, sql.clone()).await {
                failed = Some(error);
                left.push(sql);
            }
        }
        if let Some(error) = failed
            && left.len() == before
        {
            return Err(error);
        }
        views = left;
    }

    Ok(())
}

/// Both servers are asked which database they are really on.
async fn assert_distinct(source: &Connection, peer: &Connection) -> laravel::Result<()> {
    let name = async |connection: &Connection| {
        Ok::<_, laravel::Error>(
            connection
                .query("SELECT DATABASE()")
                .scalar::<String>()
                .await?
                .unwrap_or_default()
                .to_lowercase(),
        )
    };
    let (here, there) = (name(source).await?, name(peer).await?);
    if here.is_empty() || there.is_empty() || here == there {
        return Err(refused(
            "The live and test databases are the same. Nothing was changed.",
        ));
    }

    Ok(())
}

/// The account can create, write and drop, before anything is removed.
async fn assert_writable(peer: &Connection) -> laravel::Result<()> {
    let probe = async {
        for sql in [
            "DROP TABLE IF EXISTS `__platform_probe`",
            "CREATE TABLE `__platform_probe` (`id` int NOT NULL)",
            "INSERT INTO `__platform_probe` VALUES (1)",
            "DROP TABLE `__platform_probe`",
        ] {
            statement(peer, sql.to_owned()).await?;
        }

        Ok::<_, laravel::Error>(())
    };

    probe
        .await
        .map_err(|_| refused("The test instance database does not allow changes by this account. Nothing was copied."))
}

async fn remember(status: &str, copied: Option<Copied>) -> laravel::Result<()> {
    let mut entry = json!({ "status": status, "at": clock::iso8601(clock::now()) });
    if let Some(copied) = copied {
        entry["tables"] = copied.tables.into();
        entry["views"] = copied.views.into();
        entry["rows"] = copied.rows.into();
    }

    php_cache::put_value(LAST_RUN, &entry, FOREVER).await
}

async fn statement(connection: &Connection, sql: String) -> laravel::Result<()> {
    connection.query(AssertSqlSafe(sql)).unprepared().await?;

    Ok(())
}

/// A text column of a `SHOW` statement, which some servers send as bytes.
fn text(row: &db::Row, index: usize) -> laravel::Result<String> {
    match row.try_get::<Option<String>>(index) {
        Ok(text) => Ok(text.unwrap_or_default()),
        Err(_) => Ok(String::from_utf8_lossy(&row.try_get::<Vec<u8>>(index)?).into_owned()),
    }
}

/// The first two columns of every row.
async fn pairs(from: &mut Transaction<'_>, sql: String) -> laravel::Result<Vec<(String, String)>> {
    let rows = from.query(AssertSqlSafe(sql)).select().await?;

    rows.iter().map(|row| Ok((text(row, 0)?, text(row, 1)?))).collect()
}

fn quote(identifier: &str) -> String {
    format!("`{}`", identifier.replace('`', "``"))
}

/// The view's definition without who defined it, which the other server may not know.
fn without_definer(sql: &str) -> String {
    let Some(start) = sql.find(" DEFINER=") else {
        return sql.to_owned();
    };
    let mut rest = &sql[start + " DEFINER=".len()..];
    for end in ['@', ' '] {
        rest = match rest.strip_prefix('`') {
            Some(quoted) => quoted.split_once('`').map_or("", |(_, after)| after),
            None => rest.find(end).map_or("", |at| &rest[at..]),
        };
        if end == '@' {
            rest = rest.strip_prefix('@').unwrap_or(rest);
        }
    }

    format!("{}{rest}", &sql[..start])
}
