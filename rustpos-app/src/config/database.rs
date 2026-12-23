use laravel::config::database::{ConnectionConfig, Database};
use laravel::config::{self, Env};

use crate::support::shared::SHARED;

/// Two connections:
///
/// - The default (`DB_CONNECTION`, normally `runtime`) holds only Rust's own
///   tables: migrations, sessions, cache, jobs. `migrate` targets it.
/// - `shared` is the PHP app's database, which both apps read and write at once.
///   Rust never migrates it, and stores whole-second timestamps there because
///   PHP's `timestamp` columns have no fractional part.
#[config::section]
fn database(env: &Env) -> Database {
    let mut database = Database::from_env(env);

    assert_ne!(
        database.default, SHARED,
        "DB_CONNECTION must not be `{SHARED}`: the default connection is the one `migrate` changes"
    );

    let url = env.get::<String>("SHARED_DATABASE_URL").unwrap_or_default();
    let mut shared = ConnectionConfig::new(url.as_str()).time_precision(0);
    if url.starts_with("mysql") || url.starts_with("mariadb") {
        // The session PHP opens (config/database.php, `strict => true`). The time zone matters
        // most: PHP leaves it at the server's, and the driver's UTC default would shift every
        // `timestamp` column. See `support::clock`.
        shared = shared
            .initialize("SET time_zone = 'SYSTEM'")
            .initialize("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'")
            .initialize(if url.starts_with("mariadb") {
                // Local XAMPP only: MariaDB 10.4 rejects valid MySQL 8 `GROUP BY` queries.
                "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,\
                 ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'"
            } else {
                "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,\
                 ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'"
            });
    }
    database.add_connection(SHARED, shared);

    database
}
