//! `Cache::lock($name, $seconds)`, in PHP's `cache_locks` table: a lock that one app holds keeps
//! the other one out too.

use std::time::Duration;

use laravel::db::{col, values};
use laravel::str;

use super::{digest, exceptions, php_cache, shared};

/// `Cache::lock($name, $seconds)->block($wait, $callback)`. A lock whose holder died is free again
/// after `seconds`.
pub async fn block<T>(
    name: &str,
    seconds: i64,
    wait: Duration,
    callback: impl AsyncFnOnce() -> laravel::Result<T>,
) -> laravel::Result<T> {
    const PAUSE: Duration = Duration::from_millis(250);

    let key = php_cache::prefixed(name);
    let owner = str::random(16);
    let started = std::time::Instant::now();
    while !acquire(&key, &owner, seconds).await? {
        if started.elapsed() + PAUSE >= wait {
            return Err(exceptions::exception(
                "Illuminate\\Contracts\\Cache\\LockTimeoutException",
                "",
            ));
        }
        tokio::time::sleep(PAUSE).await;
    }

    run(key, owner, callback).await
}

/// `Cache::lock($name, $seconds)->get()`, which doesn't wait: `None` when somebody else holds the
/// lock. It's released after `callback`.
pub async fn attempt<T>(
    name: &str,
    seconds: i64,
    callback: impl AsyncFnOnce() -> laravel::Result<T>,
) -> laravel::Result<Option<T>> {
    let key = php_cache::prefixed(name);
    let owner = str::random(16);
    if !acquire(&key, &owner, seconds).await? {
        return Ok(None);
    }

    run(key, owner, callback).await.map(Some)
}

async fn run<T>(key: String, owner: String, callback: impl AsyncFnOnce() -> laravel::Result<T>) -> laravel::Result<T> {
    let result = callback().await;
    let released = shared::table("cache_locks")
        .filter(col("key").eq(key))
        .filter(col("owner").eq(owner))
        .delete()
        .await;

    result.and_then(|value| released.map(|_| value))
}

async fn acquire(key: &str, owner: &str, seconds: i64) -> laravel::Result<bool> {
    let now = php_cache::now();
    let row = values! { key: key, owner: owner, expiration: now + seconds };
    let mut acquired = shared::table("cache_locks").insert_or_ignore(row).await? > 0;
    if !acquired {
        let taken = shared::table("cache_locks")
            .filter(col("key").eq(key))
            .filter(col("owner").eq(owner) | col("expiration").le(now))
            .update(values! { owner: owner, expiration: now + seconds })
            .await?;
        acquired = taken > 0;
    }

    // The table's lottery, 2 in 100, clears the locks that nobody released.
    if digest::random_int(1, 100) <= 2 {
        shared::table("cache_locks")
            .filter(col("expiration").le(now))
            .delete()
            .await?;
    }

    Ok(acquired)
}

/// `Cache::lock($name, $seconds, $owner)->get()`: a lock in a name that another process can
/// release. The same owner may take it again.
pub async fn attempt_as<T>(
    name: &str,
    seconds: i64,
    owner: Option<&str>,
    callback: impl AsyncFnOnce() -> laravel::Result<T>,
) -> laravel::Result<Option<T>> {
    let key = php_cache::prefixed(name);
    let owner = owner.map_or_else(|| str::random(16), str::to_owned);
    if !acquire(&key, &owner, seconds).await? {
        return Ok(None);
    }

    run(key, owner, callback).await.map(Some)
}

/// `Cache::restoreLock($name, $owner)->release()`: frees what a dead process of this owner held.
pub async fn release(name: &str, owner: &str) -> laravel::Result<()> {
    shared::table("cache_locks")
        .filter(col("key").eq(php_cache::prefixed(name)))
        .filter(col("owner").eq(owner))
        .delete()
        .await?;

    Ok(())
}
