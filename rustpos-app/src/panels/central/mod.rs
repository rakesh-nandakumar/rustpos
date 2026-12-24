//! `CentralPanelProvider`: Master Control, for the landlord's operators.

mod pages;
mod resources;

use std::sync::Arc;

use admin::panel::Panel;
use admin::runtime::{Brand, Look};
use serde_json::{Value, json};

use services::pwa::pwa_manifest;
use services::theme::theme_palette::{self, FilamentColors};

use super::look::{self, Hooks};
use crate::models::central::CentralAdmin;
use crate::tenancy::context::{self, Principal};
use resources::{CentralAdminResource, TenantResource};

pub fn panel() -> Panel {
    Panel {
        id: "admin",
        path: "admin",
        tenant: false,
        resources: vec![&TenantResource, &CentralAdminResource],
        pages: vec![&pages::Dashboard],
        widgets: Vec::new(),
        embedded_widgets: Vec::new(),
        screens: Vec::new(),
        navigation_groups: Vec::new(),
        spa: false,
    }
}

pub async fn look() -> laravel::Result<Look> {
    let context = context::current();
    let mut hooks = Hooks::default();
    hooks.pwa(false).await?;
    hooks.chrome()?;
    let clock = json!({ "locale_tag": context.locale_tag().await?, "timezone": context.timezone().await? });
    hooks.view("globalSearchAfter", "clock", clock)?;
    // The invoice preview on a business's settings.
    hooks.html("head", r#"<link rel="stylesheet" href="/css/app/tenant-preview.css">"#);
    let (hooks, head) = hooks.finish();

    let logo = logo();

    Ok(Look {
        brand: Brand {
            name: laravel::config().app.name.clone(),
            logo: Some(logo.clone()),
            logo_height: None,
            favicon: Some(logo),
        },
        css: css(),
        head,
        hooks,
        scripts: vec!["/js/app/preview-bridge.js".to_owned()],
        user: match context.principal() {
            Some(Principal::Central(admin)) => {
                Some(look::account(&admin.name, &admin.email, &look::ramp("zinc"), "/admin"))
            }
            _ => None,
        },
        notifications_url: None,
        unsaved_changes_alerts: false,
    })
}

/// What the sign-in page shows around its form.
pub async fn sign_in_look() -> laravel::Result<Value> {
    let mut hooks = Hooks::default();
    hooks.pwa(false).await?;
    if pwa_manifest::enabled() {
        hooks.view("loginFormAfter", "pwa-install-button", json!({ "placement": "login" }))?;
    }
    hooks.chrome()?;
    let (hooks, head) = hooks.finish();

    Ok(json!({
        "brand": { "name": laravel::config().app.name, "logo": logo() },
        "css": css(),
        "head": head,
        "hooks": {
            "formAfter": hooks.get("loginFormAfter"),
            "footer": hooks.get("footer"),
            "bodyEnd": hooks.get("bodyEnd"),
        },
    }))
}

fn css() -> String {
    let mut colors = vec![("primary", look::ramp("slate"))];
    colors.extend(theme_palette::filament_status_colors().0);

    look::css(FilamentColors(colors))
}

fn logo() -> String {
    laravel::url::to("/images/vellix-point-logo.png")
}

/// `Auth::guard('central')->user()`.
fn operator() -> Option<Arc<CentralAdmin>> {
    match context::current().principal() {
        Some(Principal::Central(admin)) => Some(admin),
        _ => None,
    }
}
