//! Scratch copies of the demo business on the test server, and point-filament run on one of them.
//! Needs `php` and the MySQL client of `migration/tools/mysql8.sh`.

use std::fs;
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};

use laravel::config::database::ConnectionConfig;
use laravel::db::{AssertSqlSafe, Connection, DatabaseManager};
use serde_json::Value;

pub const SERVER: &str = "mysql://root@127.0.0.1:3307";
pub const KEY: &str = "base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=";

pub fn migration_dir() -> PathBuf {
    let root = Path::new(env!("CARGO_MANIFEST_DIR"));
    let main = root
        .parent()
        .filter(|parent| parent.ends_with(".work"))
        .and_then(Path::parent);

    main.unwrap_or(root).join("migration")
}

pub fn point_filament() -> PathBuf {
    migration_dir().join("../../point-filament")
}

fn client() -> PathBuf {
    migration_dir().join("tools/.bin/mysql8/mysql-8.0.46-winx64/bin/mysql.exe")
}

/// Whether the test server and its client are there to be used.
pub fn available() -> bool {
    let elsewhere = std::env::var("PARITY_SERVER").is_ok_and(|server| server != SERVER);

    !elsewhere && client().exists()
}

/// Runs the MySQL client with `input` as what it reads, and returns what it prints.
pub fn mysql(arguments: &[&str], input: Stdio) -> String {
    let output = Command::new(client())
        .args(["-uroot", "-h127.0.0.1", "-P3307"])
        .args(arguments)
        .stdin(input)
        .output()
        .expect("the MySQL client runs");
    assert!(
        output.status.success(),
        "mysql {arguments:?}: {}",
        String::from_utf8_lossy(&output.stderr)
    );

    String::from_utf8_lossy(&output.stdout).into_owned()
}

/// A fresh copy of the demo fixture.
pub fn load(database: &str) {
    let create = format!(
        "DROP DATABASE IF EXISTS {database}; CREATE DATABASE {database} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
    mysql(&["-e", &create], Stdio::null());
    for file in ["schema.sql", "data.sql"] {
        let file = fs::File::open(migration_dir().join("parity/fixtures/demo").join(file)).expect("the fixture");
        mysql(&[database], file.into());
    }
}

pub fn drop_database(database: &str) {
    mysql(&["-e", &format!("DROP DATABASE IF EXISTS {database}")], Stdio::null());
}

/// Runs point-filament on `database`, with `private` as its private disk; `Err` holds what it
/// refused with.
pub fn php(database: &str, private: &Path, arguments: &[&str]) -> Result<Value, String> {
    let output = Command::new("php")
        .arg(migration_dir().join("tools/transfer/php-transfer.php"))
        .arg(point_filament())
        .args([database])
        .arg(private)
        .args(arguments)
        .env("APP_KEY", KEY)
        .output()
        .expect("php runs");
    if !output.status.success() {
        return Err(String::from_utf8_lossy(&output.stderr).into_owned());
    }
    let printed = String::from_utf8_lossy(&output.stdout);
    let line = printed
        .lines()
        .rev()
        .find(|line| !line.trim().is_empty())
        .unwrap_or_default();

    Ok(serde_json::from_str(line).expect("php prints JSON"))
}

pub async fn open(database: &str) -> laravel::Result<Connection> {
    let manager = laravel::container::resolve::<DatabaseManager>().await?;

    manager.connect(ConnectionConfig::new(format!("{SERVER}/{database}").as_str()).max_connections(1))
}

pub async fn strings(connection: &Connection, sql: String) -> laravel::Result<Vec<Vec<String>>> {
    let rows = connection.query(AssertSqlSafe(sql)).select().await?;

    rows.iter()
        .map(|row| {
            (0..row.len())
                .map(|index| match row.try_get::<Option<String>>(index) {
                    Ok(value) => Ok(value.unwrap_or_else(|| "NULL".into())),
                    Err(_) => Ok(String::from_utf8_lossy(&row.try_get::<Vec<u8>>(index)?).into_owned()),
                })
                .collect()
        })
        .collect()
}

/// Every table's rows, sorted, without the `skipped` tables. `column` gives what to compare of a
/// table's column, or `None` to leave it out.
pub async fn contents(
    database: &str,
    skipped: &[&str],
    column: impl Fn(&str, &str) -> Option<String>,
) -> laravel::Result<Vec<String>> {
    let connection = open(database).await?;
    let mut contents = Vec::new();
    for table in strings(&connection, "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'".into()).await? {
        let name = &table[0];
        if skipped.contains(&name.as_str()) {
            continue;
        }
        let columns: Vec<String> = strings(&connection, format!("SHOW COLUMNS FROM `{name}`"))
            .await?
            .iter()
            .filter_map(|found| column(name, &found[0]))
            .collect();
        let mut lines: Vec<String> = strings(&connection, format!("SELECT {} FROM `{name}`", columns.join(", ")))
            .await?
            .iter()
            .map(|row| format!("{name} {}", row.join("|")))
            .collect();
        lines.sort();
        contents.extend(lines);
    }

    Ok(contents)
}

/// A column's bytes, readable in a difference.
pub fn bytes(column: &str) -> String {
    format!("HEX(CAST(`{column}` AS BINARY))")
}

/// The first few lines that only one side has.
pub fn differences(rust: &[String], php: &[String]) -> Vec<String> {
    let only = |a: &[String], b: &[String], who: &str| {
        let other: std::collections::HashSet<&String> = b.iter().collect();

        a.iter()
            .filter(|line| !other.contains(line))
            .take(8)
            .map(|line| format!("only {who}: {line}"))
            .collect::<Vec<_>>()
    };

    [only(rust, php, "Rust"), only(php, rust, "PHP")].concat()
}
