//! PHP's cache, in the `cache` table of the shared database. Rust reads only the counters and
//! marks that both apps must agree on. For anything else it asks the database itself. When Rust
//! changes what a key holds, it deletes the key, so that PHP asks too.

use laravel::db::{col, values};
use serde_json::Value;

use super::{serialized, shared};
use crate::config::PhpApp;

/// `Cache::forget($key)`. In a transaction the key goes when the transaction commits, as in PHP.
pub async fn forget(key: &str) -> laravel::Result<()> {
    shared::table("cache")
        .filter(col("key").eq(prefixed(key)))
        .delete()
        .await?;

    Ok(())
}

/// Deletes every key that contains `text`, whatever comes before it.
pub async fn forget_containing(text: &str) -> laravel::Result<()> {
    shared::table("cache")
        .filter(col("key").contains(text))
        .delete()
        .await?;

    Ok(())
}

/// `Cache::has($key)`, for what only PHP knows, such as a database transfer that it runs.
pub async fn has(key: &str) -> laravel::Result<bool> {
    shared::table("cache")
        .filter(col("key").eq(prefixed(key)))
        .filter(col("expiration").gt(now()))
        .exists()
        .await
}

/// `Cache::get($key)` of an integer, which deletes a value that has expired.
pub async fn integer(key: &str) -> laravel::Result<Option<i64>> {
    let entry = shared::table("cache").filter(col("key").eq(prefixed(key)));
    let Some((value, expiration)) = entry
        .clone()
        .select(["value", "expiration"])
        .first::<(String, i64)>()
        .await?
    else {
        return Ok(None);
    };
    if expiration <= now() {
        entry.filter(col("expiration").le(now())).delete().await?;

        return Ok(None);
    }

    Ok(unserialize(&value))
}

/// `Cache::put($key, $value, $seconds)` of an integer.
pub async fn put_integer(key: &str, value: i64, seconds: i64) -> laravel::Result<()> {
    shared::table("cache")
        .upsert(
            values! {
                key: prefixed(key),
                value: serialize(value),
                expiration: now() + seconds,
            },
            ["key"],
            ["value", "expiration"],
        )
        .await?;

    Ok(())
}

/// `Cache::get($key)` of a text, number, boolean or array.
pub async fn value(key: &str) -> laravel::Result<Option<Value>> {
    let text = shared::table("cache")
        .filter(col("key").eq(prefixed(key)))
        .filter(col("expiration").gt(now()))
        .select(["value"])
        .first::<(String,)>()
        .await?;

    Ok(text.and_then(|(text,)| serialized::parse(&text)))
}

/// `Cache::put($key, $value, $seconds)` of a text, number, boolean or array.
pub async fn put_value(key: &str, value: &Value, seconds: i64) -> laravel::Result<()> {
    shared::table("cache")
        .upsert(
            values! {
                key: prefixed(key),
                value: serialized::write(value),
                expiration: now() + seconds,
            },
            ["key"],
            ["value", "expiration"],
        )
        .await?;

    Ok(())
}

pub(super) fn now() -> i64 {
    laravel::now().timestamp().as_second()
}

pub(super) fn prefixed(key: &str) -> String {
    format!("{}{key}", laravel::config().section::<PhpApp>().cache_prefix)
}

/// PHP's `serialize($value)` of an integer.
pub(super) fn serialize(value: i64) -> String {
    format!("i:{value};")
}

/// PHP's `unserialize($text)`, for an integer.
pub(super) fn unserialize(text: &str) -> Option<i64> {
    text.strip_prefix("i:")?.strip_suffix(';')?.parse().ok()
}
