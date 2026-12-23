//! PHP's cache, in the `cache` table of the shared database. Rust never reads it: it asks the
//! database itself. When Rust changes what a key holds, it deletes the key, so that PHP asks too.

use laravel::db::col;

use super::shared;
use crate::config::PhpApp;

/// `Cache::forget($key)`. In a transaction the key goes when the transaction commits, as in PHP.
pub async fn forget(key: &str) -> laravel::Result<()> {
    let config = laravel::config();
    let prefix = &config.section::<PhpApp>().cache_prefix;

    shared::table("cache")
        .filter(col("key").eq(format!("{prefix}{key}")))
        .delete()
        .await?;

    Ok(())
}
