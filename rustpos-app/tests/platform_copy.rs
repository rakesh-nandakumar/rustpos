//! Copies one scratch database over another on the test server (`PARITY_SERVER`), and compares
//! every definition and every byte.

use app::services::platform::{platform_copy, platform_link};
use app::support::shared;
use laravel::config::database::ConnectionConfig;
use laravel::db::{AssertSqlSafe, Connection, DatabaseManager};

const SOURCE: &str = "rustpos_platform_source";
const PEER: &str = "rustpos_platform_peer";

/// Sealed by point-filament's `PlatformLink::seal()` (`aes-256-gcm`): the database [`PEER`] on
/// `127.0.0.1:3307`, for the user that this test makes.
const SEALED_BY_PHP: &str = "eyJpdiI6IjhXd0hkTkRWR1RITkdnd2siLCJ2YWx1ZSI6ImZNWUJ4dlFGQXZSL1pEUE5qYWY2d24wSW9ZMGxDU3I2YXY2b2FTaUZPeExDZzFuc1VCN0tHY004SWJudTFSQWNEZkpqWGlidnBtUE9oQnEwRHlzSS9VVW41MFBXUlE4OUV0R3dDQXBNK093YkNOb3FnUmZoMnltTm1YS0JsNW56IiwibWFjIjoiIiwidGFnIjoiZ3o2bkIwVzF2K0EzbmRMQlBHMmJMdz09In0=";

const TABLES: &str = "
    CREATE TABLE parents (
        id bigint unsigned AUTO_INCREMENT PRIMARY KEY, name varchar(100), note longtext, price decimal(12,4),
        ratio float, big double, flags bit(8), raw varbinary(16), data json, at timestamp NULL, made datetime(3),
        day date, clock time, doubled decimal(14,4) AS (price * 2) STORED, kind enum('a','b'), tags set('x','y'));
    CREATE TABLE children (
        id int AUTO_INCREMENT PRIMARY KEY, parent_id bigint unsigned,
        CONSTRAINT children_parent FOREIGN KEY (parent_id) REFERENCES parents (id));
    CREATE TABLE cache (`key` varchar(255) PRIMARY KEY, value mediumtext, expiration int);
    CREATE TABLE sessions (id varchar(40) PRIMARY KEY);
    CREATE TABLE `odd ``name` (`a b` int);
    CREATE VIEW z_inner AS SELECT id, name FROM parents;
    CREATE VIEW a_outer AS SELECT id FROM z_inner";

const ROWS: &str = "
    SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
    INSERT INTO parents (id, name, note, price, ratio, big, flags, raw, data, at, made, day, clock, kind, tags)
    VALUES
        (0, 'zero', '', 0, 0, 0, b'0', x'', '{}', NULL, NULL, NULL, NULL, 'a', ''),
        (7, 'O\\'Brien \\\\ \"quoted\" ?', 'línea ✓ 😀', -12345678.9012, 1.1, 0.1, b'10101010', x'00ff0000',
         '{\"a\": [1, 2.5, null, \"é\"]}', '2026-01-02 03:04:05', '2026-01-02 03:04:05.678', '2026-02-28',
         '-12:30:00', 'b', 'x,y'),
        (8, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL);
    INSERT INTO children (parent_id) VALUES (7), (NULL);
    INSERT INTO sessions VALUES ('signed-in');
    INSERT INTO `odd ``name` VALUES (1)";

async fn open(server: &str, database: &str) -> laravel::Result<Connection> {
    let manager = laravel::container::resolve::<DatabaseManager>().await?;

    Ok(manager.connect(ConnectionConfig::new(format!("{server}/{database}").as_str()).max_connections(1))?)
}

async fn run(connection: &Connection, statements: &str) -> laravel::Result<()> {
    for statement in statements.split(';') {
        connection
            .query(AssertSqlSafe(statement.trim().to_owned()))
            .unprepared()
            .await?;
    }

    Ok(())
}

/// Every table and view with its definition, and every table's rows as bytes.
async fn contents(connection: &Connection) -> laravel::Result<Vec<String>> {
    let text = async |sql: String| -> laravel::Result<Vec<Vec<String>>> {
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
    };
    let mut contents = Vec::new();
    for table in text("SHOW FULL TABLES".into()).await? {
        let (name, kind) = (format!("`{}`", table[0].replace('`', "``")), &table[1]);
        if kind == "VIEW" {
            let count = connection
                .query(AssertSqlSafe(format!("SELECT COUNT(*) FROM {name}")))
                .scalar::<i64>()
                .await?;
            contents.push(format!("view {name}: {count:?}"));
            continue;
        }
        // MySQL writes out the character set of a column that was created with a collation alone.
        let definition = text(format!("SHOW CREATE TABLE {name}")).await?[0][1].replace(" CHARACTER SET utf8mb4", "");
        contents.push(definition);
        let columns: Vec<String> = text(format!("SHOW COLUMNS FROM {name}"))
            .await?
            .iter()
            .map(|column| format!("HEX(CAST(`{}` AS BINARY))", column[0]))
            .collect();
        for row in text(format!("SELECT {} FROM {name} ORDER BY 1", columns.join(", "))).await? {
            contents.push(format!("{name} row {}", row.join("|")));
        }
    }

    Ok(contents)
}

#[laravel::test]
async fn copies_everything_over_the_peer() -> laravel::Result<()> {
    let server = std::env::var("PARITY_SERVER").unwrap_or_else(|_| "mysql://root@127.0.0.1:3307".into());
    if server != "mysql://root@127.0.0.1:3307" {
        // The sealed description names this server.
        println!("skipped: the test server isn't 127.0.0.1:3307");

        return Ok(());
    }
    let app = app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_ENV", "testing"),
            ("LOG_LEVEL", "error"),
            ("CACHE_STORE", "memory"),
        ])
        .with_env("SHARED_DATABASE_URL", format!("{server}/{SOURCE}"))
        .with_env("PLATFORM_LINK", SEALED_BY_PHP)
        .create();

    app.scope(async || {
        let admin = open(&server, "mysql").await?;
        run(
            &admin,
            &format!(
                "DROP DATABASE IF EXISTS {SOURCE}; DROP DATABASE IF EXISTS {PEER}; \
                 CREATE DATABASE {SOURCE} COLLATE utf8mb4_unicode_ci; CREATE DATABASE {PEER} COLLATE utf8mb4_unicode_ci; \
                 CREATE USER IF NOT EXISTS 'rustpos_peer'@'%' IDENTIFIED BY 'peer-test-only'; \
                 GRANT ALL ON {PEER}.* TO 'rustpos_peer'@'%'"
            ),
        )
        .await?;
        let source = open(&server, SOURCE).await?;
        run(&source, TABLES).await?;
        run(&source, ROWS).await?;
        // As the peer's own account: it can't drop what a server admin defined.
        let peer = open("mysql://rustpos_peer:peer-test-only@127.0.0.1:3307", PEER).await?;
        run(&peer, "CREATE TABLE left_over (id int); CREATE VIEW old_view AS SELECT id FROM left_over").await?;

        assert!(platform_link::can_push().await?, "the description that PHP sealed opens");
        assert!(!platform_link::is_peer().await?);

        // Twice: the second run replaces what the first one made.
        for _ in 0..2 {
            let copied = platform_copy::run(1).await?;
            assert_eq!(copied, platform_copy::Copied { tables: 5, views: 2, rows: 6 });
        }

        let mut expected = contents(&source).await?;
        // Sign-ins and the cache stay behind, as empty tables.
        expected.retain(|line| !line.starts_with("`sessions` row") && !line.starts_with("`cache` row"));
        assert_eq!(contents(&peer).await?, expected);
        let last = platform_copy::last_run().await?.expect("the run is remembered");
        assert_eq!((last["status"].as_str(), last["rows"].as_u64()), (Some("completed"), Some(6)));
        assert_eq!(
            shared::connection()?
                .query("SELECT COUNT(*) FROM cache")
                .scalar::<i64>()
                .await?,
            Some(1)
        );
        run(
            &admin,
            &format!("DROP DATABASE {SOURCE}; DROP DATABASE {PEER}; DROP USER 'rustpos_peer'@'%'"),
        )
        .await
    })
    .await
}
