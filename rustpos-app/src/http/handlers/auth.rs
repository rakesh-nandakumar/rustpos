//! `App\Filament\Pages\Auth\Login`, the `Login` listener of `AuthEventsServiceProvider` and
//! Filament's sign-out, for a tenant's panel.
//!
//! Not ported yet: the PIN pad, password reset and two-step sign-in. An account that has two-step
//! sign-in switched on is turned away, never let in with its password alone.

use std::sync::Arc;

use laravel::auth::Auth;
use laravel::inertia::{self, props};
use laravel::model::update;
use laravel::prelude::*;
use laravel::session::Session;
use laravel::validation::{InvalidInput, ValidRequest};
use serde_json::json;

use crate::models::User;
use crate::panels;
use crate::services::{audit_log, login_throttle, user_landing};
use crate::support::clock;
use crate::tenancy::{Scoped, context};

#[laravel::input]
#[validate(anyone)]
pub struct Credentials {
    #[validate(required, email)]
    pub email: String,
    #[validate(required)]
    pub password: String,
    #[serde(default)]
    pub remember: bool,
}

const NO_MATCH: &str = "These credentials do not match our records.";
const LOCKED: &str = "This account is temporarily locked. Contact an administrator.";
const SUSPENDED: &str = "Your account has been suspended. Contact an administrator.";
const INACTIVE: &str = "Your account is not active. Contact an administrator.";
const TWO_STEP: &str = "This account uses two-step sign-in, which this preview doesn't support yet. \
     Please sign in on the current system.";

/// The workspace of the address: `identify_tenant` has already found it.
async fn workspace_url(path: &str) -> laravel::Result<String> {
    let tenant = context::current().tenant().await?.ok_or_else(|| laravel::abort(404))?;

    Ok(format!("/{}/app{path}", tenant.slug))
}

/// Sends the browser back to the form with a message under the email address.
async fn refuse(message: impl Into<String>) -> laravel::Result<Response> {
    let error = InvalidInput::new().with("email", message.into());

    Ok(Redirect::to(workspace_url("/login").await?)
        .with_errors(error)
        .into_response())
}

pub async fn show() -> laravel::Result<Response> {
    let context = context::current();
    if let Some(user) = context.user() {
        return Ok(Redirect::to(user_landing::url_for(&user).await?).into_response());
    }
    let action = workspace_url("/login").await?;
    let sign_in = panels::app::sign_in_look().await?;

    Ok(inertia::render("auth/Login", props! { action => action, look => sign_in }).into_response())
}

pub async fn store(auth: Auth<User>, input: ValidRequest<Credentials>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let email = form.email.trim().to_lowercase();
    let ip = request.ip().to_string();
    let agent: String = request
        .header("user-agent")
        .unwrap_or_default()
        .chars()
        .take(255)
        .collect();

    let burst = login_throttle::burst_key(&email, &ip);
    let lockout = login_throttle::lockout_key(&email);
    if login_throttle::too_many_attempts(&burst).await? {
        let seconds = login_throttle::available_in_seconds(&burst).await?;
        return refuse(format!(
            "Too many login attempts. Please try again in {seconds} seconds."
        ))
        .await;
    }

    let mut found = User::scoped()
        .await?
        .filter(User::email.eq(email.clone()))
        .first()
        .await?;
    let matches = login_throttle::password_matches(found.as_ref(), &form.password).await?;
    let Some(mut user) = found.take_if(|_| matches) else {
        login_throttle::record_failure(&burst, &lockout, found.as_mut()).await?;
        let details = json!({ "email": email, "ip": ip, "user_agent": agent });
        audit_log::record("user.login_failed", found.as_ref(), details).await?;

        return refuse(NO_MATCH).await;
    };

    let refusal = if user.is_locked() {
        Some((LOCKED, "locked".to_owned()))
    } else if !user.is_active() {
        Some((
            if user.is_suspended() { SUSPENDED } else { INACTIVE },
            user.status.to_string(),
        ))
    } else {
        None
    };
    if let Some((message, reason)) = refusal {
        audit_log::record("user.login_failed", &user, json!({ "reason": reason, "ip": ip })).await?;

        return refuse(message).await;
    }

    login_throttle::clear(&burst, &lockout, &mut user).await?;
    if user.two_factor_secret.is_some() || user.has_email_authentication() {
        return refuse(TWO_STEP).await;
    }

    auth.login(&user).remember(form.remember).await?;

    context::current().set_user(Arc::new(user.clone()));
    update!(user {
        last_login_at: Some(clock::now()),
        last_login_ip: Some(ip.clone())
    })
    .await?;
    audit_log::record("user.login", &user, json!({ "ip": ip, "user_agent": agent })).await?;

    // PHP's `LoginResponse` goes home, whatever address was asked for first.
    Ok(Redirect::to(user_landing::url_for(&user).await?).into_response())
}

pub async fn destroy(auth: Auth<User>, session: Session) -> laravel::Result<Response> {
    auth.logout().await?;
    session.invalidate()?;

    Ok(Redirect::to(workspace_url("/login").await?).into_response())
}
