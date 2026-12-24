//! `App\Services\LoginThrottle`: the login-security rules (a dummy hash against timing, limits per
//! tenant, and the 20-attempt/24-hour lockout) in one place for every sign-in screen.
//!
//! The counters are in PHP's cache, so an attempt on either app counts on both.

mod transliterate;

use laravel::db::{col, values};
use laravel::model::update;
use laravel::time::ToSpan;
use serde_json::json;

use crate::audit_log;
use crate::models::User;
use crate::support::{clock, digest, rate_limiter, shared};
use crate::tenancy::{context, stamps};
use transliterate::transliterate;

/// A real bcrypt hash checked when the email is unknown, so failed logins take the same time
/// whether or not the account exists.
pub const DUMMY_HASH: &str = "$2y$12$R3wmC/5gROdBN0xdpYKmGuWDGCRAwOJaBqmf5MF/1sgUl7bebAu1O";

pub fn burst_key(email: &str, ip: &str) -> String {
    format!(
        "login:burst:{}{}|{ip}",
        tenant_segment(),
        transliterate(&email.to_lowercase())
    )
}

pub fn lockout_key(email: &str) -> String {
    format!(
        "login:lockout:{}{}",
        tenant_segment(),
        transliterate(&email.to_lowercase())
    )
}

pub async fn too_many_attempts(burst_key: &str) -> laravel::Result<bool> {
    rate_limiter::too_many_attempts(burst_key, 5).await
}

pub async fn available_in_seconds(burst_key: &str) -> laravel::Result<i64> {
    rate_limiter::available_in(burst_key).await
}

/// Timing-safe: always runs a bcrypt comparison, even for an unknown email, against
/// [`DUMMY_HASH`].
pub async fn password_matches(user: Option<&User>, password: &str) -> laravel::Result<bool> {
    let hash = user.map_or(DUMMY_HASH, |user| user.password.as_str());

    digest::password_matches(password, Some(hash)).await
}

pub async fn record_failure(burst_key: &str, lockout_key: &str, user: Option<&mut User>) -> laravel::Result<()> {
    if let Some(user) = user {
        // `$user->increment()`: the database counts, so no attempt at the same moment is lost.
        shared::table("users")
            .filter(col("id").eq(user.id))
            .update(stamps::touch(
                values! { failed_login_count: col("failed_login_count") + 1 },
            ))
            .await?;
        user.failed_login_count += 1;

        if i64::from(user.failed_login_count) >= User::LOCKOUT_THRESHOLD {
            let until = clock::now().saturating_add(User::LOCKOUT_DURATION_HOURS.hours());
            update!(user {
                locked_until: Some(until)
            })
            .await?;

            let details = json!({ "reason": "failed_login_threshold" });
            audit_log::record("user.locked", &*user, details).await?;
        }
    }

    rate_limiter::hit(burst_key, 60).await?;
    rate_limiter::hit(lockout_key, 86400).await?;

    Ok(())
}

pub async fn clear(burst_key: &str, lockout_key: &str, user: &mut User) -> laravel::Result<()> {
    update!(user {
        failed_login_count: 0u32,
        locked_until: None
    })
    .await?;

    rate_limiter::clear(burst_key).await?;
    rate_limiter::clear(lockout_key).await
}

/// Per-tenant prefix so the same email in two tenants throttles independently (emails are unique
/// per tenant, not globally).
fn tenant_segment() -> String {
    match context::current().tenant_id() {
        Some(id) => format!("{id}:"),
        None => "central:".to_owned(),
    }
}
