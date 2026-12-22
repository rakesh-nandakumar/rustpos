use laravel::db;
use laravel::testing::prelude::*;

#[laravel::test]
async fn the_shared_session_matches_phps(app: Application) -> laravel::Result<()> {
    let _ = &app;
    let mode = db::query!("SELECT @@SESSION.sql_mode")
        .scalar::<String>()
        .await?
        .unwrap_or_default();
    let zone = db::query!("SELECT @@SESSION.time_zone").scalar::<String>().await?;
    let collation = db::query!("SELECT @@SESSION.collation_connection")
        .scalar::<String>()
        .await?;

    assert_eq!(db::default_connection()?.name(), app::config::database::SHARED);
    assert_eq!(
        mode,
        "ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION"
    );
    assert_eq!(zone.as_deref(), Some("SYSTEM"));
    assert_eq!(collation.as_deref(), Some("utf8mb4_unicode_ci"));

    Ok(())
}

#[laravel::test]
async fn tests_run_on_the_schema_php_owns(app: Application) {
    app.assert_database_empty("invoices").await;
    app.assert_database_empty("pos_sessions").await;
}

#[laravel::test]
async fn shared_times_keep_whole_seconds(app: Application) {
    let connection = &app.config().database.connections[app::config::database::SHARED];

    assert_eq!(connection.time_precision, 0);
}
