//! Laravel's `RateLimiter`: so many attempts in a fixed window. The counters are in PHP's cache, in
//! its format, so an attempt counts on both apps and nobody gets a second set of guesses by
//! changing app. The framework's own `rate_limit` keeps other counters, and lets attempts trickle
//! back in.

use laravel::db::{col, values};

use super::{php_cache, shared};
use crate::config::PhpApp;

/// `RateLimiter::tooManyAttempts($key, $maxAttempts)`.
pub async fn too_many_attempts(key: &str, max_attempts: i64) -> laravel::Result<bool> {
    if attempts(key).await? < max_attempts {
        return Ok(false);
    }
    let key = clean(key);
    if read(&timer(&key)).await?.is_some() {
        return Ok(true);
    }
    php_cache::forget(&key).await?;

    Ok(false)
}

/// `RateLimiter::hit($key, $decaySeconds)`: the attempts so far, this one included.
pub async fn hit(key: &str, decay_seconds: i64) -> laravel::Result<i64> {
    let key = clean(key);
    add(&timer(&key), now() + decay_seconds, decay_seconds).await?;
    let added = add(&key, 0, decay_seconds).await?;
    let hits = increment(&key).await?;
    if !added && hits == 1 {
        put(&key, 1, decay_seconds).await?;
    }

    Ok(hits)
}

/// `RateLimiter::attempts($key)`.
pub async fn attempts(key: &str) -> laravel::Result<i64> {
    Ok(read(&clean(key)).await?.unwrap_or(0))
}

/// `RateLimiter::availableIn($key)`: the seconds until the window ends.
pub async fn available_in(key: &str) -> laravel::Result<i64> {
    let ends = read(&timer(&clean(key))).await?.unwrap_or(0);

    Ok((ends - now()).max(0))
}

/// `RateLimiter::clear($key)`.
pub async fn clear(key: &str) -> laravel::Result<()> {
    let key = clean(key);
    php_cache::forget(&key).await?;

    php_cache::forget(&timer(&key)).await
}

fn timer(key: &str) -> String {
    format!("{key}:timer")
}

/// `RateLimiter::cleanRateLimiterKey($key)`, for a key in ASCII: `htmlentities`, and then the
/// first letter of each named entity.
fn clean(key: &str) -> String {
    key.replace('&', "a")
        .replace('<', "l")
        .replace('>', "g")
        .replace('"', "q")
        .replace('\'', "&#039;")
}

fn now() -> i64 {
    laravel::now().timestamp().as_second()
}

fn prefixed(key: &str) -> String {
    format!("{}{key}", laravel::config().section::<PhpApp>().cache_prefix)
}

/// `Cache::get($key)`, which deletes a value that has expired.
async fn read(key: &str) -> laravel::Result<Option<i64>> {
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

/// `Cache::add($key, $value, $seconds)`.
async fn add(key: &str, value: i64, seconds: i64) -> laravel::Result<bool> {
    if read(key).await?.is_some() {
        return Ok(false);
    }
    let added = shared::table("cache")
        .insert_or_ignore(values! {
            key: prefixed(key),
            value: serialize(value),
            expiration: now() + seconds,
        })
        .await?;

    Ok(added > 0)
}

/// `Cache::put($key, $value, $seconds)`.
async fn put(key: &str, value: i64, seconds: i64) -> laravel::Result<()> {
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

/// `(int) Cache::increment($key)`, which locks the entry, so no attempt of the other app is lost.
async fn increment(key: &str) -> laravel::Result<i64> {
    let key = prefixed(key);

    shared::transaction(async |_| {
        let entry = shared::table("cache").filter(col("key").eq(key));
        let value: Option<String> = entry.clone().lock_for_update().value("value").await?;
        let Some(count) = value.as_deref().and_then(unserialize) else {
            return Ok(0);
        };
        entry.update(values! { value: serialize(count + 1) }).await?;

        Ok(count + 1)
    })
    .await
}

/// PHP's `serialize($value)` of an integer.
fn serialize(value: i64) -> String {
    format!("i:{value};")
}

/// PHP's `unserialize($text)`, for an integer.
fn unserialize(text: &str) -> Option<i64> {
    text.strip_prefix("i:")?.strip_suffix(';')?.parse().ok()
}
