//! `App\Http\Controllers\ImpersonationController`: the tenant's side of a support sign-in, which
//! Master Control starts.
//!
//! `POST tenants/{tenant}/impersonate`, the other way to start one, isn't here. PHP has the route,
//! but with the tenant in the path `IdentifyTenant` takes "tenants" for a workspace and answers
//! 404, as the router does here; nothing calls it.

use std::sync::Arc;

use laravel::auth::Auth;
use laravel::prelude::*;
use laravel::session::Session;
use serde_json::json;

use crate::models::User;
use crate::services::audit_log;
use crate::services::tenants::impersonation;
use crate::tenancy::{Scoped, context};

/// Signs in as the user that the link's token stands for.
pub async fn consume(auth: Auth<User>, session: Session, request: Request) -> laravel::Result<Response> {
    let context = context::current();
    let tenant = context.tenant().await?.or_abort(404)?;
    let token = request.route("token").unwrap_or_default();
    // The route's `where('token', '[A-Za-z0-9]+')`.
    if !token.bytes().all(|byte| byte.is_ascii_alphanumeric()) {
        laravel::abort!(404);
    }

    let Some(handoff) = impersonation::take(token, tenant.id).await? else {
        laravel::abort!(403, "This impersonation link is invalid or has expired.");
    };
    let user = User::scoped().await?.find(handoff.user_id).await?.or_abort(404)?;

    // Support leaves the user's own last sign-in alone, and the panel shows whose session it is.
    let by_email = handoff.by_email.as_deref().unwrap_or("platform admin");
    session.put("impersonator", json!({ "by_email": by_email }));
    auth.login(&user).await?;
    session.regenerate()?;

    context.set_user(Arc::new(user.clone()));
    audit_log::record_with(
        "user.impersonated",
        &user,
        json!({ "central_admin": handoff.by_email }),
        Some(user.id),
        None,
    )
    .await?;

    Ok(Redirect::to(tenant.url("/app"))
        .with("warning", format!("You are now impersonating {}.", user.name))
        .into_response())
}

/// "End impersonation": signs out, and leaves nothing of the session behind.
pub async fn stop(auth: Auth<User>, session: Session) -> laravel::Result<Response> {
    let tenant = context::current().tenant().await?.or_abort(404)?;
    session.forget("impersonator");
    auth.logout().await?;
    session.invalidate()?;

    Ok(Redirect::to(tenant.url("/app/login"))
        .with("success", "Impersonation ended.")
        .into_response())
}
