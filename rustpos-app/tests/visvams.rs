#![recursion_limit = "256"]

//! VISVAM TRADERS' data loads against point-filament itself, on scratch copies of the demo business
//! made into VISVAM TRADERS as tenant 13: the same rows afterwards. Needs `php`, the MySQL client
//! of `migration/tools/mysql8.sh` and point-filament's data files.

mod scratch;

use std::fs;
use std::io::Read as _;
use std::path::{Path, PathBuf};
use std::process::Stdio;

use app::services::visvams::{Outcome, catalogue_refresh, inventory_import};
use flate2::read::GzDecoder;
use serde_json::Value;

use scratch::{KEY, SERVER, available, differences, drop_database, load, mysql, php, point_filament};

const RUST: &str = "rustpos_transfer_visvams_rust";
const PHP: &str = "rustpos_transfer_visvams_php";

/// Rows that the loads must treat differently: two item codes of the sheet, so that their
/// categories carry over, an unlisted code to relink, a supplier found by name, one archived, and
/// stock of a tenant-wide unit.
const PREPARE: &str = "
    UPDATE products SET sku = 'CT 023' WHERE id = 1;
    UPDATE products SET sku = 'CT 051' WHERE id = 2;
    UPDATE products SET department_id = 1 WHERE id IN (1, 2);
    INSERT INTO unlisted_item_codes (tenant_id, code, name, product_id, is_active)
        VALUES (13, 'OLD-1', 'Old code', 1, 1), (13, 'OLD-2', 'Another', 3, 1);
    UPDATE suppliers SET name = 'Nabisha  picture' WHERE id = 17;
    UPDATE suppliers SET deleted_at = '2026-01-01 00:00:00' WHERE id = 2;";

/// The demo business as VISVAM TRADERS, tenant 13.
fn prepare(database: &str) {
    load(database);
    let tables = mysql(
        &[
            "-N",
            "-e",
            &format!(
                "SELECT c.TABLE_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME) WHERE c.TABLE_SCHEMA = '{database}' AND c.COLUMN_NAME = 'tenant_id' AND t.TABLE_TYPE = 'BASE TABLE' AND c.EXTRA NOT LIKE '%GENERATED%'"
            ),
        ],
        Stdio::null(),
    );
    let moved: String = tables
        .lines()
        .map(|table| format!("UPDATE `{}` SET tenant_id = 13 WHERE tenant_id = 1;", table.trim()))
        .collect();
    let sql = format!(
        "SET FOREIGN_KEY_CHECKS = 0; UPDATE tenants SET id = 13, name = 'VISVAM TRADERS' WHERE id = 1; {moved} {PREPARE}"
    );
    mysql(&[database, "-e", &sql], Stdio::null());
}

/// Every table's rows. What is random or a moment's is left out: ids made of chance, times (whether
/// there is one is kept), the backup files' names and hashes, and the run's counts, which the test
/// reads on their own.
async fn contents(database: &str) -> laravel::Result<Vec<String>> {
    let skipped = ["cache", "cache_locks", "sessions", "jobs"];

    scratch::contents(database, &skipped, |table, column| {
        let left_out: &[&str] = match table {
            "tenant_data_purges" => &["backup_path", "backup_bytes", "backup_sha256"],
            "visvams_imports" => &["counts"],
            _ => &[],
        };
        if column == "uuid" || left_out.contains(&column) {
            None
        } else if (table, column) == ("audit_logs", "context") {
            // The purge's entry names it by its random id.
            Some(r#"REGEXP_REPLACE(CAST(`context` AS CHAR), '"purge": "[0-9a-f-]{36}"', '"purge": ""')"#.to_owned())
        } else if column.ends_with("_at") {
            Some(format!("CAST(ISNULL(`{column}`) AS CHAR)"))
        } else {
            Some(scratch::bytes(column))
        }
    })
    .await
}

/// The run's counts, without the purge's random id and the balances file's name.
fn counts(database: &str) -> Value {
    let printed = mysql(
        &[
            database,
            "-N",
            "-r",
            "-e",
            "SELECT counts FROM visvams_imports ORDER BY id DESC LIMIT 1",
        ],
        Stdio::null(),
    );
    let mut counts: Value = serde_json::from_str(printed.trim()).expect("the run's counts");
    let counts_map = counts.as_object_mut().expect("an object");
    assert!(counts_map.remove("purge").is_some_and(|purge| purge.is_string()));
    assert!(
        counts_map
            .remove("balances_backup")
            .is_some_and(|path| path.is_string())
    );

    counts
}

/// The file of old balances under `disk`, as text, with its moment taken out.
fn balances(disk: &Path) -> String {
    let folder = disk.join("tenant-data-backups/13");
    let file: PathBuf = fs::read_dir(&folder)
        .expect("the backups")
        .map(|entry| entry.expect("an entry").path())
        .find(|path| {
            path.file_name()
                .is_some_and(|name| name.to_string_lossy().starts_with("visvams-balances-"))
        })
        .expect("the balances file");
    let mut text = String::new();
    GzDecoder::new(fs::File::open(file).expect("the file"))
        .read_to_string(&mut text)
        .expect("gzip");
    let start = text.find("\"taken_at\":\"").expect("a moment") + "\"taken_at\":\"".len();
    let end = start + text[start..].find('"').expect("its end");
    text.replace_range(start..end, "");

    text
}

#[laravel::test]
async fn starts_visvam_afresh_as_point_filament_does() -> laravel::Result<()> {
    let data = point_filament().join("database/data/visvam-traders");
    if !available() || !data.join("visvam_traders_items_with_suppliers.json").exists() {
        println!("skipped: needs the MySQL server and client, and point-filament's VISVAM item sheet");

        return Ok(());
    }
    let private = std::env::temp_dir().join(format!("rustpos-visvams-{}", std::process::id()));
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
        ])
        .with_env("SHARED_DATABASE_URL", format!("{SERVER}/{RUST}"))
        .with_env("TENANT_PURGE_BACKUP_ROOT", rust_files.display().to_string())
        .with_env(
            "PHP_DATABASE_PATH",
            point_filament().join("database").display().to_string(),
        )
        .create();

    app.scope(async || {
        prepare(RUST);
        prepare(PHP);

        // The first catalogue's product file was never delivered: both apps say so, and change nothing.
        let before = contents(RUST).await?;
        let missing = "VISVAM source visvam_traders_products_with_suppliers.json is missing or unreadable.";
        let error = inventory_import::run(&[13], false)
            .await
            .expect_err("an import without its file");
        assert_eq!(error.to_string(), missing);
        let refusal = php(PHP, &php_files, &["visvams-import", "13"]).expect_err("PHP's import without its file");
        assert!(refusal.contains(missing), "{refusal}");
        assert_eq!(contents(RUST).await?, before);

        // The fresh start on the item sheet.
        let theirs = php(PHP, &php_files, &["visvams-refresh", "13"]).expect("PHP's refresh");
        assert_eq!(theirs["13"], "imported");
        assert_eq!(
            catalogue_refresh::run(&[14, 13]).await?,
            [(14, Outcome::TenantMissing), (13, Outcome::Imported)]
        );

        let (rust, theirs) = (contents(RUST).await?, contents(PHP).await?);
        assert!(rust == theirs, "after the refresh: {:#?}", differences(&rust, &theirs));
        let counted = counts(RUST);
        assert_eq!(counted, counts(PHP));
        assert_eq!(counted["categories_carried_over"], 2);
        assert_eq!(counted["unlisted_codes_relinked"], "1 of 2");
        println!("same {} rows: {counted}", rust.len());
        let (rust_balances, php_balances) = (balances(&rust_files), balances(&php_files));
        assert!(rust_balances == php_balances, "the files of old balances differ");

        // Once is enough.
        assert_eq!(catalogue_refresh::run(&[13]).await?, [(13, Outcome::AlreadyImported)]);

        for database in [RUST, PHP] {
            drop_database(database);
        }
        fs::remove_dir_all(&private)?;

        Ok(())
    })
    .await
}
