//! `App\Services\UserLanding`: where a signed-in tenant user should land.

use crate::models::User;
use crate::support::exceptions;
use crate::tenancy::context;

/// The dashboard, or the POS terminal for someone who may not see it.
pub async fn url_for(user: &User) -> laravel::Result<String> {
    if user.is_full_admin().await? || user.has_permission_to("dashboard.access").await? {
        return panel_url("filament.app.pages.dashboard", "/app").await;
    }

    panel_url("filament.app.pages.pos", "/app/pos").await
}

/// `route($name)` of a page of the tenant's panel. PHP can't name a page without a workspace.
async fn panel_url(route: &str, path: &str) -> laravel::Result<String> {
    match context::current().tenant().await? {
        Some(tenant) => Ok(tenant.url(path)),
        None => Err(exceptions::exception(
            "Illuminate\\Routing\\Exceptions\\UrlGenerationException",
            format!(
                "Missing required parameter for [Route: {route}] [URI: {{workspace}}{path}] [Missing parameter: workspace]."
            ),
        )),
    }
}
