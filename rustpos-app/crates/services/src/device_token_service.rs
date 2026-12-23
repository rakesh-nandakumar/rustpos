//! `App\Services\DeviceTokenService`: issues and resolves the "trusted device" token behind Quick
//! PIN login.
//!
//! The raw token is a 64-character random string, shown to the client exactly once. Only its
//! SHA-256 digest is stored: unlike bcrypt, it can be looked up.

use laravel::model::create;
use laravel::str;
use laravel::time::ToSpan;

use crate::models::{DeviceToken, User};
use crate::support::{clock, digest, lazy};
use crate::tenancy::Scoped;

pub const EXPIRY_DAYS: i64 = 60;

pub async fn issue(user: &User) -> laravel::Result<String> {
    let raw = str::random(64);
    create!(DeviceToken {
        user_id: user.id,
        token_hash: digest::sha256(&raw),
        expires_at: clock::now().saturating_add(EXPIRY_DAYS.days()),
    })
    .await?;

    Ok(raw)
}

pub async fn resolve(raw_token: &str) -> laravel::Result<Option<User>> {
    let token = DeviceToken::scoped()
        .await?
        .filter(DeviceToken::token_hash.eq(digest::sha256(raw_token)))
        .first()
        .await?;

    match token {
        Some(token) if !clock::is_past(token.expires_at) => lazy::one(None, token.user_id).await,
        _ => Ok(None),
    }
}
