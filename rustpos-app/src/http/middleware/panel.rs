//! The middleware of point-filament's two panels, in their order: `app/Http/Middleware`.

use std::sync::Arc;

use laravel::auth::Auth;
use laravel::http::{Method, Next, middleware};
use laravel::prelude::*;
use laravel::session::Session;
use laravel::time::tz::TimeZone;
use laravel::validation::InvalidInput;

use services::pos_session_service::DEVICE_TILL_SESSION_KEY;

use crate::http::central_guard;
use crate::models::User;
use crate::models::central::Tenant;
use crate::support::php_cache;
use crate::tenancy::context::Principal;
use crate::tenancy::{CurrentContext, Scoped, context};

/// Gives the request its `CurrentContext`, which everything after it uses.
#[middleware]
pub async fn enter_context(request: Request, next: Next) -> Response {
    let context = CurrentContext::web();
    context.set_ip(Some(request.ip().to_string()));

    context.scope(next.run(request)).await
}

fn login_url(tenant: &Tenant) -> String {
    format!("/{}/app/login", tenant.slug)
}

/// `IdentifyTenant`: binds the workspace that the address names, and ends a session that belongs
/// to another one.
#[middleware]
pub async fn identify_tenant(auth: Auth<User>, request: Request, next: Next) -> laravel::Result<Response> {
    let slug = request.route("tenant").unwrap_or_default();
    let tenant = Tenant::scoped().await?.filter(Tenant::slug.eq(slug)).first().await?;
    let tenant = Arc::new(tenant.ok_or_else(|| laravel::abort_with(404, "Unknown workspace."))?);
    if php_cache::has(&format!("tenant-database-maintenance:{}", tenant.id)).await? {
        laravel::abort!(
            503,
            "This workspace is undergoing a database transfer. Please try again shortly."
        );
    }
    if !tenant.is_active() {
        laravel::abort!(403, "This workspace is currently unavailable. Please contact support.");
    }

    let context = context::current();
    context.set_tenant(tenant.clone());
    if let Ok(timezone) = TimeZone::get(&context.timezone().await?) {
        context.set_app_timezone(timezone);
    }
    if let Some(user) = auth.user().await? {
        if user.tenant_id != tenant.id {
            auth.logout_current_device().await?;
            return Ok(Redirect::to(login_url(&tenant)).into_response());
        }
        // The guard finds deleted users too; PHP's doesn't.
        if user.deleted_at.is_none() {
            context.set_user(Arc::new(user));
        }
    }

    Ok(next.run(request).await)
}

/// `ResolveBranchContext`: the branch that the user chose, their only one, or all of them.
#[middleware]
pub async fn resolve_branch(session: Session, request: Request, next: Next) -> laravel::Result<Response> {
    let context = context::current();
    context.set_pos_branch_id(session.get::<u64>("pos_branch_id"));
    context.set_pos_till_id(session.get::<u64>(DEVICE_TILL_SESSION_KEY));
    if context.check() {
        let branches: Vec<u64> = context.branches().await?.iter().map(|branch| branch.id).collect();
        let query = request.query::<BranchQuery>().await?;
        let requested = query.branch_id.filter(|branch| branches.contains(branch));
        if let Some(branch) = requested {
            session.put("selected_branch_id", branch);
        }
        let selected = requested.or_else(|| session.get::<u64>("selected_branch_id"));

        match (selected.filter(|branch| branches.contains(branch)), &branches[..]) {
            (Some(branch), _) | (None, &[branch]) => context.set_branch(branch),
            _ => context.set_all_branches(),
        }
    }

    Ok(next.run(request).await)
}

#[laravel::query]
struct BranchQuery {
    branch_id: Option<u64>,
}

/// `RedirectToAccessibleHome`: who can't see the dashboard lands on the POS.
#[middleware]
pub async fn redirect_to_accessible_home(request: Request, next: Next) -> laravel::Result<Response> {
    if request.path().trim_end_matches('/').ends_with("/app")
        && let Some(user) = context::current().user()
        && !user.is_full_admin().await?
        && !user.has_permission_to("dashboard.access").await?
    {
        return Ok(Redirect::to(admin::panel::page_url("pos").await?).into_response());
    }

    Ok(next.run(request).await)
}

/// `CheckActiveUser`: ends the session of a user who was suspended.
#[middleware]
pub async fn check_active_user(auth: Auth<User>, request: Request, next: Next) -> laravel::Result<Response> {
    let context = context::current();
    if let (Some(user), Some(tenant)) = (context.user(), context.tenant().await?)
        && !user.is_active()
    {
        auth.logout_current_device().await?;
        let error = InvalidInput::new().with("email", "Your account is no longer active.");
        return Ok(Redirect::to(login_url(&tenant)).with_errors(error).into_response());
    }

    Ok(next.run(request).await)
}

/// Filament's `Authenticate`: a guest signs in first. An operator who was deactivated stays signed
/// in and is refused, so `EnsureCentralAdmin`, which would end the session, has nothing to do.
#[middleware]
pub async fn authenticate_panel(session: Session, request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(principal) = context::current().principal() {
        if let Principal::Central(admin) = principal
            && !admin.can_access_panel()
        {
            laravel::abort!(403);
        }
        return Ok(next.run(request).await);
    }
    if request.expects_json() {
        laravel::abort!(401, "Unauthenticated.");
    }
    let intended = if *request.method() == Method::GET {
        Some(request.full_url())
    } else {
        session.previous_url()
    };
    if let Some(url) = intended {
        session.put("url.intended", url);
    }

    let login = format!("{}/login", admin::panel::current()?.url().await?);
    Ok(Redirect::to(login).into_response())
}

/// `IdentifyTenant` of Master Control, and its guard.
#[middleware]
pub async fn enter_master_control(
    auth: Auth<User>,
    session: Session,
    request: Request,
    next: Next,
) -> laravel::Result<Response> {
    let context = context::current();
    context.mark_central(true);
    let web_user = auth.user().await?.filter(|user| user.deleted_at.is_none());
    context.set_web_user(web_user.map(Arc::new));
    if let Some(admin) = central_guard::admin(&session, &request).await? {
        context.set_central_admin(Arc::new(admin));
    }
    context.set_session_id(session.id());

    Ok(next.run(request).await)
}
