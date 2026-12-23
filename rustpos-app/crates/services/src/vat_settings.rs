//! `App\Services\VatSettings`: the landlord's VAT switch, off by default. Every place that shows
//! or charges VAT asks here, so a tenant without it never sees VAT and is never charged it.

use data::models::central::Tenant;
use data::tenancy::context;

pub async fn enabled() -> laravel::Result<bool> {
    match context::current().tenant().await? {
        Some(tenant) => enabled_for_tenant(&tenant).await,
        None => Ok(false),
    }
}

pub async fn enabled_for_tenant(tenant: &Tenant) -> laravel::Result<bool> {
    let settings = tenant.settings().await?;

    Ok(settings.is_some_and(|settings| settings.invoice_vat_enabled))
}
