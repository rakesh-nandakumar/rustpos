//! `App\Filament\Central\Pages\Auth\Login` and Filament's sign-out, for Master Control.
//!
//! An operator with an authenticator app proves it on every sign-in: the page sends the password
//! again with the code, and nothing but both signs them in.

use admin::notification::Notification;
use laravel::inertia::{self, props};
use laravel::model::update;
use laravel::prelude::*;
use laravel::session::Session;
use laravel::validation::{InvalidInput, ValidRequest};

use crate::http::central_guard;
use crate::models::central::CentralAdmin;
use crate::panels;
use crate::services::app_authentication;
use crate::support::{clock, digest, php, rate_limiter};
use crate::tenancy::Scoped;
use crate::tenancy::context::{self, Principal};

const HOME: &str = "/admin";
const LOGIN: &str = "/admin/login";

#[laravel::input]
#[validate(anyone)]
pub struct Credentials {
    #[validate(required, email, label = "email address")]
    pub email: String,
    #[validate(required)]
    pub password: String,
    #[serde(default)]
    pub remember: bool,
    /// The page shows the second step.
    #[serde(default)]
    pub challenge: bool,
    pub code: Option<String>,
    #[serde(default)]
    pub use_recovery_code: bool,
    pub recovery_code: Option<String>,
}

pub async fn show(session: Session) -> laravel::Result<Response> {
    if context::current().check() {
        let intended = session.pull::<String>("url.intended");
        return Ok(Redirect::to(intended.as_deref().unwrap_or(HOME)).into_response());
    }

    let look = panels::central::sign_in_look().await?;
    Ok(inertia::render("auth/CentralLogin", props! { action => LOGIN, look => look }).into_response())
}

pub async fn store(session: Session, input: ValidRequest<Credentials>) -> laravel::Result<Response> {
    let (form, _) = input.into_parts();
    let email = php::trim(&form.email).to_lowercase();
    let found = CentralAdmin::scoped()
        .await?
        .filter(CentralAdmin::email.eq(email))
        .first()
        .await?;
    let Some(mut admin) = found.filter(|admin| admin.is_active) else {
        return Ok(no_match());
    };
    if !digest::password_matches(&form.password, Some(admin.password.as_str())).await? {
        return Ok(no_match());
    }

    let secret = admin.get_app_authentication_secret()?;
    if let Some(secret) = secret.filter(|secret| php::filled(Some(secret))) {
        if !form.challenge {
            inertia::flash("challenge", true)?;
            return Ok(Redirect::to(LOGIN).into_response());
        }
        if let Some(refusal) = refuse_challenge(&form, &admin, &secret).await? {
            return Ok(refusal);
        }
    }

    let cookie = central_guard::sign_in(&session, &admin, form.remember).await?;
    update!(admin {
        last_login_at: Some(clock::now())
    })
    .await?;

    let response = Redirect::to(HOME).into_response();
    Ok(match cookie {
        Some(cookie) => response.with_cookie(cookie),
        None => response,
    })
}

fn no_match() -> Response {
    let error = InvalidInput::new().with("email", "These credentials do not match our records.");

    Redirect::to(LOGIN).with_errors(error).into_response()
}

/// What stops the second step, if anything does. Both fields are checked when both are filled, so
/// a good recovery code beside a wrong code is spent, as in PHP.
async fn refuse_challenge(form: &Credentials, admin: &CentralAdmin, secret: &str) -> laravel::Result<Option<Response>> {
    let attempts = format!("filament-multi-factor-challenge:{}", admin.id);
    if rate_limiter::too_many_attempts(&attempts, 5).await? {
        let seconds = rate_limiter::available_in(&attempts).await?;
        let notification = Notification::make()
            .title("Too many login attempts")
            .body(format!("Please try again in {seconds} seconds."))
            .danger();
        inertia::flash("notification", notification)?;

        return Ok(Some(Redirect::to(LOGIN).into_response()));
    }
    rate_limiter::hit(&attempts, 60).await?;

    let filled = |text: &Option<String>| text.clone().filter(|text| php::filled(Some(text)));
    let recovery_code = filled(&form.recovery_code).filter(|_| form.use_recovery_code);
    let mut errors = InvalidInput::new();
    let message = match filled(&form.code) {
        None if recovery_code.is_some() => None,
        None => Some("The code field is required."),
        Some(code) if !php::is_numeric(&code) => Some("The code field must be a number."),
        Some(code) if code.len() != 6 || !code.bytes().all(|byte| byte.is_ascii_digit()) => {
            Some("The code field must be 6 digits.")
        }
        Some(code) if app_authentication::verify_code(&code, secret).await? => None,
        Some(_) => Some("The code you entered is invalid."),
    };
    if let Some(message) = message {
        errors.add("code", message);
    }
    if let Some(code) = recovery_code
        && !app_authentication::verify_recovery_code(&code, admin).await?
    {
        errors.add("recovery_code", "The recovery code you entered is invalid.");
    }

    Ok((!errors.is_empty()).then(|| Redirect::to(LOGIN).with_errors(errors).into_response()))
}

pub async fn destroy(session: Session) -> laravel::Result<Response> {
    let Some(Principal::Central(admin)) = context::current().principal() else {
        return Err(laravel::abort(403));
    };

    central_guard::sign_out(&session, &admin, Redirect::to(LOGIN).into_response()).await
}
