#![recursion_limit = "256"]

//! The database transfer against point-filament itself, on scratch copies of the demo business on
//! the test server (`PARITY_SERVER`): the same files, the same rows after an import and after a
//! move to a test server. Needs `php` and the MySQL client of `migration/tools/mysql8.sh`.

mod scratch;

use std::fs;
use std::process::Stdio;

use app::models::central::{CentralAdmin, Tenant, TenantDatabaseBackup};
use app::services::tenants::database_transfer::transfer_schema::TransferSchema;
use app::services::tenants::database_transfer::{
    rows, tenant_database_export_service, tenant_database_service, test_server_migration_service,
};
use app::support::cache_lock;

use scratch::{KEY, SERVER, available, differences, drop_database, load, mysql, php};

const RUST: &str = "rustpos_transfer_rust";
const PHP: &str = "rustpos_transfer_php";
const RUST_TEST: &str = "rustpos_transfer_rust_test";
const PHP_TEST: &str = "rustpos_transfer_php_test";

/// PHP refuses the demo business as it is, for two bugs of its own. These changes to every copy
/// let both apps read the same rows; the test below shows that Rust needs neither.
const WORK_AROUND_PHP: &str = "
    ALTER TABLE stock_transfers MODIFY transfer_type varchar(20) NOT NULL DEFAULT 'internal';
    UPDATE product_serials SET current_customer_id = NULL WHERE current_customer_id = 0;
    UPDATE serial_ownership_history SET customer_id = NULL WHERE customer_id = 0";

/// Every table's rows, without what is random or a moment's: tokens, checksums, file names.
async fn contents(database: &str) -> laravel::Result<Vec<String>> {
    let skipped = ["cache", "cache_locks", "sessions", "jobs", "tenant_database_exports"];

    scratch::contents(database, &skipped, |table, column| {
        let volatile: &[&str] = match table {
            "tenant_database_backups" => &["uuid", "path", "sha256", "bytes", "created_at", "updated_at"],
            "device_tokens" => &["token_hash"],
            "users" => &["two_factor_secret", "two_factor_recovery_codes"],
            _ => &[],
        };

        (!volatile.contains(&column)).then(|| scratch::bytes(column))
    })
    .await
}

/// The file without its first line, which holds the moment it was written.
fn body(sql: &[u8]) -> &[u8] {
    let end = sql.iter().position(|byte| *byte == b'\n').expect("a first line");

    &sql[end + 1..]
}

async fn demo() -> laravel::Result<(Tenant, CentralAdmin)> {
    let tenant = Tenant::query()
        .filter(Tenant::id.eq(1))
        .first()
        .await?
        .expect("the demo tenant");
    let admin = CentralAdmin::query()
        .filter(CentralAdmin::id.eq(1))
        .first()
        .await?
        .expect("the demo operator");

    Ok((tenant, admin))
}

/// Exports through the queue, as the page does, and returns the backup.
async fn export(tenant: &Tenant, admin: &CentralAdmin) -> laravel::Result<TenantDatabaseBackup> {
    let operation = tenant_database_export_service::start(tenant, admin).await?;
    assert_eq!(
        (
            operation.status.as_str(),
            operation.stage.as_str(),
            operation.error.as_deref()
        ),
        ("completed", "Backup ready to download", None)
    );
    assert_eq!(operation.processed_rows, operation.total_rows);

    Ok(TenantDatabaseBackup::query()
        .filter(TenantDatabaseBackup::uuid.eq(operation.id.clone()))
        .first()
        .await?
        .expect("the export's backup"))
}

#[laravel::test]
async fn moves_a_business_as_point_filament_does() -> laravel::Result<()> {
    if !available() {
        println!("skipped: needs the MySQL server and client of migration/tools/mysql8.sh");

        return Ok(());
    }
    let private = std::env::temp_dir().join(format!("rustpos-transfer-{}", std::process::id()));
    let (rust_files, php_files) = (private.join("rust"), private.join("php"));
    fs::create_dir_all(&rust_files)?;
    fs::create_dir_all(&php_files)?;

    let app = app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_ENV", "testing"),
            ("LOG_LEVEL", "error"),
            ("CACHE_STORE", "memory"),
            ("QUEUE_CONNECTION", "sync"),
            ("APP_KEY", KEY),
            ("T_DB_PORT", "3307"),
            ("T_DB_DATABASE", RUST_TEST),
            ("T_DB_USERNAME", "root"),
        ])
        .with_env("SHARED_DATABASE_URL", format!("{SERVER}/{RUST}"))
        .with_env("TENANT_PURGE_BACKUP_ROOT", rust_files.display().to_string())
        .create();

    app.scope(async || {
        // The demo business as it is: PHP refuses it, Rust exports it.
        load(RUST);
        let refused = php(PHP, &php_files, &["fingerprint"]);
        assert!(refused.is_err(), "the PHP copy isn't loaded yet");
        load(PHP);
        let refusal = php(PHP, &php_files, &["export", "1", "unused"]).expect_err("PHP's export of the demo business");
        assert!(
            refusal.contains("Missing or foreign business reference: product_serials"),
            "{refusal}"
        );
        let (tenant, admin) = demo().await?;
        export(&tenant, &admin).await?;

        // Fresh copies that both apps can read.
        for database in [RUST, PHP, RUST_TEST, PHP_TEST] {
            load(database);
            mysql(&[database, "-e", WORK_AROUND_PHP], Stdio::null());
        }
        let (tenant, admin) = demo().await?;

        let fingerprint = TransferSchema::load(&rows::Side::shared()).await?.fingerprint().await?;
        assert_eq!(
            php(PHP, &php_files, &["fingerprint"]).expect("PHP's fingerprint")["fingerprint"],
            fingerprint.as_str(),
            "both apps read the same schema"
        );

        // The same file, byte for byte, but for the moment in its first line.
        let backup = export(&tenant, &admin).await?;
        let rust_sql = fs::read(rust_files.join(&backup.path))?;
        let _ = tenant_database_service::download(&backup).await?;
        let php_path = private.join("php.sql");
        let php_path_text = php_path.display().to_string();
        php(PHP, &php_files, &["export", "1", &php_path_text]).expect("PHP's export");
        let php_sql = fs::read(&php_path)?;
        let (rust_body, php_body) = (body(&rust_sql), body(&php_sql));
        if rust_body != php_body {
            let lines = |body: &[u8]| {
                String::from_utf8_lossy(body)
                    .lines()
                    .map(str::to_owned)
                    .collect::<Vec<_>>()
            };
            panic!(
                "the files differ: {:#?}",
                differences(&lines(rust_body), &lines(php_body))
            );
        }
        println!("same file: {} bytes", rust_body.len());

        // Each reads the other's.
        tenant_database_service::inspect(&php_sql).await?;
        let rust_path = private.join("rust.sql");
        fs::write(&rust_path, &rust_sql)?;
        let rust_path_text = rust_path.display().to_string();
        let manifest = php(PHP, &php_files, &["inspect", &rust_path_text]).expect("PHP reads Rust's file");
        assert_eq!(manifest["schema"], fingerprint.as_str());

        // A changed file is refused.
        let mut changed = php_sql.clone();
        *changed.last_mut().expect("a file") = b' ';
        let error = tenant_database_service::inspect(&changed)
            .await
            .expect_err("a changed file");
        assert_eq!(
            error.to_string(),
            "The SQL file is incomplete or modified (checksum mismatch)."
        );

        // One transfer of a business at a time, across both apps.
        let held = cache_lock::attempt("tenant-data-operation:1", 60, async || {
            Ok(tenant_database_service::import(&tenant, &php_sql, &admin, true).await)
        })
        .await?
        .expect("the lock was free");
        assert_eq!(
            held.expect_err("an import while the lock is held").to_string(),
            "Another database operation is running for this tenant. Try again when it finishes."
        );

        // Each imports the other's file, and the two databases end up alike.
        let saved = tenant_database_service::import(&tenant, &php_sql, &admin, true)
            .await?
            .expect("the data it replaced is saved");
        assert_eq!(saved.reason, "before_import");
        php(PHP, &php_files, &["import", "1", &rust_path_text]).expect("PHP imports Rust's file");
        let (rust, theirs) = (contents(RUST).await?, contents(PHP).await?);
        assert!(rust == theirs, "after the import: {:#?}", differences(&rust, &theirs));
        println!("same {} rows after the import", rust.len());

        // And moving the business to a test server.
        let migrated = test_server_migration_service::migrate(&tenant).await?;
        let theirs = php(PHP, &php_files, &["migrate", "1", PHP_TEST]).expect("PHP's move to the test server");
        assert_eq!(
            (theirs["tables"].as_u64(), theirs["rows"].as_u64()),
            (Some(migrated.tables as u64), Some(migrated.rows))
        );
        let (rust, theirs) = (contents(RUST_TEST).await?, contents(PHP_TEST).await?);
        assert!(
            rust == theirs,
            "on the test servers: {:#?}",
            differences(&rust, &theirs)
        );
        println!(
            "same {} rows on the test server, {} of the business",
            rust.len(),
            migrated.rows
        );

        for database in [RUST, PHP, RUST_TEST, PHP_TEST] {
            drop_database(database);
        }
        fs::remove_dir_all(&private)?;

        Ok(())
    })
    .await
}
