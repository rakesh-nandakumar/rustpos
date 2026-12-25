//! `App\Services\AppSettings`: the tenant's sales order configuration, which the landlord sets. A
//! tenant with no settings row gets [`TenantSetting::SALES_ORDER_DEFAULTS`].

use crate::models::central::{Tenant, TenantSetting};
use crate::support::settings::SalesOrderSection;
use crate::support::whats_app;
use crate::tenancy::context;

pub async fn all() -> laravel::Result<SalesOrderSection> {
    match context::current().tenant().await? {
        Some(tenant) => for_tenant(&tenant).await,
        None => Ok(TenantSetting::SALES_ORDER_DEFAULTS),
    }
}

pub async fn for_tenant(tenant: &Tenant) -> laravel::Result<SalesOrderSection> {
    let settings = tenant.settings().await?;

    Ok(settings.map_or(TenantSetting::SALES_ORDER_DEFAULTS, |settings| {
        settings.sales_order_section()
    }))
}

/// How many days before its delivery deadline a sales order reads as urgent in the list. 0 turns
/// the warning off, though an overdue order is still flagged.
pub async fn sales_order_deadline_warning_days() -> laravel::Result<i64> {
    Ok(all().await?.deadline_warning_days.max(0))
}

/// Whether a new sales order becomes an invoice at once, in the same write.
pub async fn sales_order_auto_invoice() -> laravel::Result<bool> {
    Ok(all().await?.auto_invoice)
}

/// Where the list's WhatsApp button sends an order: a phone number, a wa.me link or a group's
/// invite link. `None` hides the button.
pub async fn sales_order_whatsapp_target() -> laravel::Result<Option<String>> {
    Ok(all().await?.whatsapp_target)
}

/// Whether the target is a group. A group's link can't carry a message, so the order is copied
/// to the clipboard instead.
pub async fn sales_order_whatsapp_is_group() -> laravel::Result<bool> {
    let target = sales_order_whatsapp_target().await?;

    Ok(target.is_some_and(|target| whats_app::is_group_invite(&target)))
}
