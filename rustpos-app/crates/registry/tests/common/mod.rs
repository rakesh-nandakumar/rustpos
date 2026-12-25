//! The demo database that point-filament's fixtures were made on, seen by its administrator.

use std::sync::Arc;

use data::DataServiceProvider;
use data::models::User;
use data::models::central::Tenant;
use data::support::shared::{self, SHARED};
use data::tenancy::{CurrentContext, Scoped, context};
use laravel::Application;
use laravel::config::database::{ConnectionConfig, Database};
use laravel::time::civil::DateTime;
use laravel::time::tz::TimeZone;

/// The time at which PHP's clock stood: `migration/tools/kit/boot.php`.
const NOW: &str = "2026-06-15 10:00:00";

pub fn fixture(text: &str) -> serde_json::Value {
    serde_json::from_str(text).expect("a fixture is JSON")
}

/// Runs a test on the demo data, in a transaction that's rolled back.
pub async fn on_demo_data(test: impl AsyncFnOnce() -> laravel::Result<()>) -> laravel::Result<()> {
    let server = std::env::var("PARITY_SERVER").unwrap_or_else(|_| "mysql://root@127.0.0.1:3307".into());
    let app = Application::configure()
        .with_providers(|providers| {
            providers.add(DataServiceProvider);
        })
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_ENV", "testing"),
            ("CACHE_STORE", "memory"),
            ("LOG_LEVEL", "error"),
        ])
        .with_config(move |config, _| {
            // The session that `src/config/database.rs` opens.
            let connection = ConnectionConfig::new(format!("{server}/vellix_point_scratch").as_str())
                .time_precision(0)
                .initialize("SET time_zone = 'SYSTEM'")
                .initialize("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'")
                .initialize(
                    "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,\
                     ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
                );
            config.section_mut::<Database>().add_connection(SHARED, connection);
        })
        .create();
    let now: DateTime = NOW.parse().expect("a time");
    app.travel_to(now.to_zoned_datetime(TimeZone::UTC).expect("UTC has every time"));
    registry::install();

    app.scope(async || {
        let mut transaction = shared::connection()?.begin().await?;
        let result = transaction
            .scope(async |_| CurrentContext::console().scope(as_admin(test)).await)
            .await;
        transaction.rollback().await?;

        result
    })
    .await
}

async fn as_admin(test: impl AsyncFnOnce() -> laravel::Result<()>) -> laravel::Result<()> {
    let tenant = Tenant::unscoped()
        .filter(Tenant::slug.eq("vellix"))
        .first_or_fail()
        .await?;

    context::current()
        .run_for_tenant(Arc::new(tenant), async {
            let admin = User::unscoped()
                .filter(User::email.eq("admin@vellix.com"))
                .first_or_fail()
                .await?;
            context::current().set_user(Arc::new(admin));

            test().await
        })
        .await
}
