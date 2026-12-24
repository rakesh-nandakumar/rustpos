//! Laravel's `RateLimiter`: so many attempts in a fixed window. The counters are in PHP's cache, in
//! its format, so an attempt counts on both apps and nobody gets a second set of guesses by
//! changing app. The framework's own `rate_limit` keeps other counters, and lets attempts trickle
//! back in.

use laravel::db::{col, values};

use super::php_cache::{self, now, prefixed, serialize, unserialize};
use super::shared;

/// `RateLimiter::tooManyAttempts($key, $maxAttempts)`.
pub async fn too_many_attempts(key: &str, max_attempts: i64) -> laravel::Result<bool> {
    if attempts(key).await? < max_attempts {
        return Ok(false);
    }
    let key = clean(key);
    if php_cache::integer(&timer(&key)).await?.is_some() {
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
        php_cache::put_integer(&key, 1, decay_seconds).await?;
    }

    Ok(hits)
}

/// `RateLimiter::attempts($key)`.
pub async fn attempts(key: &str) -> laravel::Result<i64> {
    Ok(php_cache::integer(&clean(key)).await?.unwrap_or(0))
}

/// `RateLimiter::availableIn($key)`: the seconds until the window ends.
pub async fn available_in(key: &str) -> laravel::Result<i64> {
    let ends = php_cache::integer(&timer(&clean(key))).await?.unwrap_or(0);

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

/// `Cache::add($key, $value, $seconds)`.
async fn add(key: &str, value: i64, seconds: i64) -> laravel::Result<bool> {
    if php_cache::integer(key).await?.is_some() {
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
