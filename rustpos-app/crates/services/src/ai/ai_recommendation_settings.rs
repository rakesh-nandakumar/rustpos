//! `App\Services\Ai\AiRecommendationSettings`: what the order recommendations calculate with,
//! which the landlord sets. A tenant with no settings row gets [`TenantSetting::AI_DEFAULTS`].

use data::models::central::{Tenant, TenantSetting};
use data::support::settings::AiSection;
use data::tenancy::context;

pub async fn for_current_tenant() -> laravel::Result<AiSection> {
    match context::current().tenant().await? {
        Some(tenant) => for_tenant(&tenant).await,
        None => Ok(TenantSetting::AI_DEFAULTS),
    }
}

pub async fn for_tenant(tenant: &Tenant) -> laravel::Result<AiSection> {
    let settings = tenant.settings().await?;

    Ok(settings.map_or(TenantSetting::AI_DEFAULTS, |settings| settings.ai_section()))
}

pub async fn enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.recommendations_enabled)
}

pub async fn default_lead_time_days() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.default_lead_time_days)
}

pub async fn safety_stock_days() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.safety_stock_days)
}

pub async fn order_cover_days() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.order_cover_days)
}

pub async fn velocity_window_days() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.velocity_window_days)
}

pub async fn slow_moving_days() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.slow_moving_days)
}
