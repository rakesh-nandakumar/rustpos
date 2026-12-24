//! The branding half of `App\Providers\Filament\TenantPanelProvider` that the manifest reads:
//! `currentTheme()`, `brandName()` and `brandLogo()`.
//!
//! PHP caches the tenant's settings until Master Control saves them. They're read from the
//! database here, so a save by either app shows at once.

use serde_json::{Value, json};

use crate::models::central::TenantSetting;
use crate::support::json::get;
use crate::tenancy::Scoped;
use crate::tenancy::context;
use crate::theme::tenant_theme::{self, TenantTheme};

async fn current_tenant_settings() -> laravel::Result<Value> {
    let Some(tenant) = context::current().branding_tenant().await? else {
        return Ok(json!([]));
    };
    let row = TenantSetting::scoped()
        .await?
        .filter(TenantSetting::tenant_id.eq(tenant.id))
        .first()
        .await?;

    Ok(row.map_or_else(|| json!([]), |row| json!(row.to_nested())))
}

pub async fn current_theme() -> laravel::Result<TenantTheme> {
    Ok(tenant_theme::from_settings(&current_tenant_settings().await?))
}

/// The first of two settings that isn't blank.
fn first_filled(first: Option<String>, second: Option<String>) -> Option<String> {
    let filled = |value: &String| !value.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']).is_empty();

    first.filter(filled).or_else(|| second.filter(filled))
}

fn setting(settings: &Value, path: &str) -> Option<String> {
    get(settings, path).and_then(Value::as_str).map(str::to_owned)
}

/// Branding "App name", then the invoice "Business name", then the platform's name.
pub async fn brand_name() -> laravel::Result<String> {
    let settings = current_tenant_settings().await?;

    Ok(first_filled(
        setting(&settings, "branding.app_name"),
        setting(&settings, "invoice.business_name"),
    )
    .unwrap_or_else(|| laravel::config().app.name.clone()))
}

/// The logo's URL, or `None` for the text fallback.
pub async fn brand_logo() -> laravel::Result<Option<String>> {
    let settings = current_tenant_settings().await?;
    let logo = resolve(setting(&settings, "branding.logo_url")).await?;
    let business = resolve(setting(&settings, "invoice.business_logo")).await?;

    Ok(first_filled(logo, business))
}

async fn resolve(value: Option<String>) -> laravel::Result<Option<String>> {
    crate::storage::tenant_storage::resolve_url(value.as_deref(), None).await
}
