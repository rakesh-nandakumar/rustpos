use laravel::config::database::{ConnectionConfig, Database};
use laravel::config::{self, Env};

/// The database the PHP app owns. PHP alone changes its schema until PHP is switched off.
pub const SHARED: &str = "shared";

/// Rust's own sessions, cache, jobs, and migration records.
pub const RUNTIME: &str = "rustpos_runtime";

const PHP_SQL_MODE: &str = "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";

#[config::section]
fn database(env: &Env) -> Database {
    let mut database = Database {
        default: SHARED.to_owned(),
        ..Database::default()
    };

    // Every session setting matches the one PHP's connection uses, so both apps read and write the same bytes.
    // The framework pins sessions to UTC, but PHP leaves the server's zone, which decides what TIMESTAMP columns hold...
    let shared = ConnectionConfig::new("mysql://root@127.0.0.1/vellix-point")
        .initialize("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci")
        .initialize(PHP_SQL_MODE)
        .initialize("SET SESSION time_zone = 'SYSTEM'");

    database.add_connection(SHARED, shared).apply_env(env);

    if let Some(shared) = database.connections.get_mut(SHARED) {
        shared.time_precision = 0;
    }

    let runtime = env
        .get::<String>("RUNTIME_DATABASE_URL")
        .unwrap_or_else(|| "mysql://root@127.0.0.1/rustpos_runtime".to_owned());

    database.add_connection(RUNTIME, ConnectionConfig::new(runtime));

    database
}
