//! The tenant panel at `/{tenant}/app` and Master Control at `/admin`.

use admin::panel::Panel;
use laravel::prelude::*;

use crate::http::handlers::{
    auth, barcode, branch_context, central_auth, impersonation, label_sheet, panel, print, pwa,
};
use crate::http::middleware::panel::{
    authenticate_panel, check_active_user, enter_context, enter_master_control, identify_tenant,
    redirect_to_accessible_home, resolve_branch,
};
use crate::panels;

pub fn routes(route: &mut Router) {
    installable(route);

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

    route
        .prefix("/{tenant}")
        .middleware((
            enter_context,
            identify_tenant,
            resolve_branch,
            check_active_user,
            authenticate_panel,
        ))
        .group(documents);

    // Public, unlike the other pictures: a receipt's code can be drawn anywhere.
    route
        .prefix("/{tenant}/barcode")
        .middleware((enter_context, identify_tenant))
        .group(|route| {
            route.get("/generate", barcode::generate);
        });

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

/// Public: browsers fetch the manifest and the icons without cookies.
fn installable(route: &mut Router) {
    route.get("/.well-known/assetlinks.json", pwa::asset_links);
    route
        .prefix("/admin")
        .middleware((enter_context, enter_master_control))
        .group(|route| {
            route.get("/manifest.webmanifest", pwa::manifest);
        });
    route
        .prefix("/{tenant}")
        .middleware((enter_context, identify_tenant))
        .group(|route| {
            route.get("/manifest.webmanifest", pwa::manifest);
            route.get("/app-icon/{icon}", pwa::icon);
        });
}

/// The pages that print, which the screens open in a window of their own.
fn documents(route: &mut Router) {
    route.get("/invoices/{invoice}/print/{paper?}", print::invoice);
    route.get("/repairs/{repair}/print", print::repair);
    route.get("/quotations/{quotation}/print/{paper?}", print::quotation);
    route.get("/returns/{return}/print/{paper?}", print::returns);
    route.get("/cheques/{cheque}/print", print::cheque);
    route.get("/cheque-accounts/{account}/test-print", print::cheque_test);
    route.get("/grns/{grn}/print/{paper?}", print::grn);
    route.get("/till-sessions/{session}/print/{paper?}", print::till_session);
    route.get("/till-sessions/{session}/pdf", print::till_session_pdf);
    route.get("/barcode-labels/print", label_sheet::labels);
    route.get("/products/barcodes/print", label_sheet::products);
    route.get("/grns/{grn}/barcode/print", label_sheet::grn);
    route.get("/products/{product}/barcode.{format}", barcode::product);
    route.get("/barcode-labels/{label}/barcode.{format}", barcode::label);
    route.post("/branch/select", branch_context::select);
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
