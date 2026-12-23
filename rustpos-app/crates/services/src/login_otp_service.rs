//! `App\Services\LoginOtpService`: email one-time-password engine for the login second factor.
//!
//! Only a bcrypt hash of the code is stored. Codes expire, are single-use, allow a bounded number
//! of attempts, and re-sending is held behind a cooldown.

use laravel::db::{col, values};
use laravel::model::update;
use laravel::time::ToSpan;
use laravel::{hash, mail};
use serde_json::json;

use crate::audit_log;
use crate::mail::otp_mail::OtpMail;
use crate::models::User;
use crate::support::{clock, digest, shared};
use crate::tenancy::stamps;

pub const EXPIRY_MINUTES: i64 = 10;
pub const MAX_ATTEMPTS: i64 = 5;
pub const RESEND_COOLDOWN_SECONDS: i64 = 60;

/// Generates and stores a fresh code for the user. Returns the plain code (for delivery), or
/// `None` when still inside the resend cooldown.
pub async fn issue(user: &mut User) -> laravel::Result<Option<String>> {
    if seconds_until_resend(user) > 0 {
        return Ok(None);
    }

    let code = format!("{:06}", digest::random_int(0, 999_999));
    let now = clock::now();
    update!(user {
        otp_hash: Some(hash::make(&code).await?.as_str().to_owned()),
        otp_expires_at: Some(now.saturating_add(EXPIRY_MINUTES.minutes())),
        otp_attempts: 0u16,
        last_otp_sent_at: Some(now),
    })
    .await?;

    Ok(Some(code))
}

/// Issues a fresh code and emails it. Returns false when held by the resend cooldown.
///
/// PHP leaves the email to its queue worker. Rust runs none while PHP does, so it sends the email
/// from a task of its own.
pub async fn send(user: &mut User) -> laravel::Result<bool> {
    let Some(code) = issue(user).await? else {
        return Ok(false);
    };

    mail::to(user.email.as_str()).send_background(OtpMail {
        otp: code,
        purpose: "login".to_owned(),
        expires_in_minutes: EXPIRY_MINUTES,
    })?;
    audit_log::record("user.login_otp_sent", &*user, json!({})).await?;

    Ok(true)
}

/// Verifies a submitted code. Codes are single-use: success clears the stored hash; each failure
/// burns one of the bounded attempts.
pub async fn verify(user: &mut User, code: &str) -> laravel::Result<bool> {
    let (Some(hash), Some(expires_at)) = (&user.otp_hash, user.otp_expires_at) else {
        return Ok(false);
    };
    if clock::is_past(expires_at) || attempts_remaining(user) == 0 {
        return Ok(false);
    }

    if !digest::password_matches(code, Some(hash)).await? {
        // `$user->increment()`: the database counts, so no attempt at the same moment is lost.
        shared::table("users")
            .filter(col("id").eq(user.id))
            .update(stamps::touch(values! { otp_attempts: col("otp_attempts") + 1 }))
            .await?;
        user.otp_attempts += 1;

        return Ok(false);
    }

    clear(user).await?;

    Ok(true)
}

pub async fn clear(user: &mut User) -> laravel::Result<()> {
    update!(user {
        otp_hash: None,
        otp_expires_at: None,
        otp_attempts: 0u16,
    })
    .await
}

pub fn seconds_until_resend(user: &User) -> i64 {
    let Some(sent_at) = user.last_otp_sent_at else {
        return 0;
    };
    let available_at = clock::instant(sent_at) + RESEND_COOLDOWN_SECONDS.seconds();
    let wait = available_at.duration_since(laravel::now().timestamp());

    wait.as_secs().max(0)
}

pub fn attempts_remaining(user: &User) -> i64 {
    (MAX_ATTEMPTS - i64::from(user.otp_attempts)).max(0)
}
