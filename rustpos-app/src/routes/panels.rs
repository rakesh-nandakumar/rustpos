//! The tenant panel at `/{tenant}/app` and Master Control at `/admin`.

use admin::panel::Panel;
use laravel::prelude::*;

use crate::http::handlers::{auth, central_auth, impersonation, panel};
use crate::http::middleware::panel::{
    authenticate_panel, check_active_user, enter_context, enter_master_control, identify_tenant,
    redirect_to_accessible_home, resolve_branch,
};
use crate::panels;

pub fn routes(route: &mut Router) {
    // Outside `authenticate_panel`: these are how one gets past it.
    route
        .prefix("/{tenant}/app")
        .middleware((enter_context, identify_tenant))
        .group(|route| {
            route.get("/login", auth::show);
            route.post("/login", auth::store);
            route.post("/logout", auth::destroy);
        });

    route
        .prefix("/{tenant}/app")
        .middleware((
            enter_context,
            identify_tenant,
            resolve_branch,
            redirect_to_accessible_home,
            check_active_user,
            authenticate_panel,
        ))
        .group(|route| screens(route, &panels::app::panel()));

    // The links in the bell's messages: `filament.exports.download`.
    route.get("/filament/exports/{export}/download", panel::download_export);

    // Public: a token of Master Control is what lets one in.
    route
        .prefix("/{tenant}/impersonate")
        .middleware((enter_context, identify_tenant, resolve_branch))
        .group(|route| {
            route.get("/{token}", impersonation::consume);
            route
                .post("/stop", impersonation::stop)
                .middleware((authenticate_panel, check_active_user));
        });

    route
        .prefix("/admin")
        .middleware((enter_context, enter_master_control))
        .group(|route| {
            route.get("/login", central_auth::show);
            route.post("/login", central_auth::store);
        });

    route
        .prefix("/admin")
        .middleware((enter_context, enter_master_control, authenticate_panel))
        .group(|route| {
            route.post("/logout", central_auth::destroy);
            screens(route, &panels::central::panel());
        });
}

fn screens(route: &mut Router, panel: &Panel) {
    for (path, _) in panel.routes() {
        route.get(&format!("/{path}"), panel::show);
    }
    route.post("/_screen", panel::update);
    route.post("/_upload", panel::upload);
    route.get("/_upload/{upload}", panel::preview);
    route.get("/_download/{download}", panel::download);
}
