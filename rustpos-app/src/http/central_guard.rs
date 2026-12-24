//! PHP's `central` guard: who is signed in to Master Control. The framework has one session guard,
//! for the tenants' users, so this one is by hand. Both live in the same session, as in PHP, and
//! neither opens the other's panel.

use laravel::cookie::Cookie;
use laravel::db::{col, values};
use laravel::prelude::*;
use laravel::session::Session;
use laravel::str;
use serde::{Deserialize, Serialize};

use crate::models::central::CentralAdmin;
use crate::services::device_sessions::CENTRAL_LOGIN;
use crate::support::{digest, shared};
use crate::tenancy::Scoped;

/// The cookie of "Remember me".
const REMEMBER: &str = "remember_central";

/// What the session holds. The fingerprint is of the password: a new password ends the session.
#[derive(Serialize, Deserialize)]
struct Login {
    id: u64,
    fingerprint: String,
}

#[derive(Serialize, Deserialize)]
struct Remembered {
    id: u64,
    token: String,
    fingerprint: String,
}

fn fingerprint(admin: &CentralAdmin) -> String {
    digest::keyed(admin.password.as_str())
}

/// The session's operator, active or not. Without one, the remember cookie signs its own in.
pub async fn admin(session: &Session, request: &Request) -> laravel::Result<Option<CentralAdmin>> {
    if let Some(login) = session.get::<Login>(CENTRAL_LOGIN)
        && let Some(admin) = find(login.id).await?
    {
        if fingerprint(&admin) == login.fingerprint {
            return Ok(Some(admin));
        }
        session.invalidate()?;

        return Ok(None);
    }

    let cookie = request
        .cookie(REMEMBER)
        .and_then(|cookie| serde_json::from_str::<Remembered>(&cookie).ok());
    let Some(remembered) = cookie else { return Ok(None) };
    let admin = find(remembered.id).await?.filter(|admin| {
        let token = admin
            .remember_token
            .as_ref()
            .map(|token| token.0.as_str())
            .filter(|token| !token.is_empty());

        token == Some(&remembered.token) && fingerprint(admin) == remembered.fingerprint
    });
    if let Some(admin) = &admin {
        start(session, admin)?;
    }

    Ok(admin)
}

async fn find(id: u64) -> laravel::Result<Option<CentralAdmin>> {
    CentralAdmin::scoped().await?.find(id).await
}

fn start(session: &Session, admin: &CentralAdmin) -> laravel::Result<()> {
    session.regenerate()?;
    session.put(
        CENTRAL_LOGIN,
        Login {
            id: admin.id,
            fingerprint: fingerprint(admin),
        },
    );

    Ok(())
}

/// `Auth::guard('central')->login($admin, $remember)`: the cookie to send, when it's to remember.
pub async fn sign_in(session: &Session, admin: &CentralAdmin, remember: bool) -> laravel::Result<Option<Cookie>> {
    start(session, admin)?;
    if !remember {
        return Ok(None);
    }

    let token = match admin.remember_token.as_ref().filter(|token| !token.0.is_empty()) {
        Some(token) => token.0.clone(),
        None => new_token(admin).await?,
    };
    let remembered = Remembered {
        id: admin.id,
        token,
        fingerprint: fingerprint(admin),
    };

    Ok(Some(
        Cookie::new(REMEMBER, serde_json::to_string(&remembered)?).forever(),
    ))
}

/// Signs the operator out here, and on every device that remembers them.
pub async fn sign_out(session: &Session, admin: &CentralAdmin, response: Response) -> laravel::Result<Response> {
    if admin.remember_token.as_ref().is_some_and(|token| !token.0.is_empty()) {
        new_token(admin).await?;
    }
    session.invalidate()?;

    Ok(response.without_cookie(REMEMBER))
}

/// Leaves `updated_at` alone, as Laravel does.
async fn new_token(admin: &CentralAdmin) -> laravel::Result<String> {
    let token = str::random(60);
    shared::table("central_admins")
        .filter(col("id").eq(admin.id))
        .update(values! { remember_token: token.clone() })
        .await?;

    Ok(token)
}
