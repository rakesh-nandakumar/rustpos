//! `App\Services\PosSettings`: the till's configuration, which the landlord sets. A tenant with
//! no settings row gets [`TenantSetting::POS_DEFAULTS`].

use laravel::time::ToSpan;
use laravel::time::civil::DateTime;

use crate::models::central::{Tenant, TenantSetting};
use crate::support::settings::PosSection;
use crate::support::{clock, php};
use crate::tenancy::context;

pub async fn for_current_tenant() -> laravel::Result<PosSection> {
    match context::current().tenant().await? {
        Some(tenant) => for_tenant(&tenant).await,
        None => Ok(TenantSetting::POS_DEFAULTS),
    }
}

pub async fn for_tenant(tenant: &Tenant) -> laravel::Result<PosSection> {
    let settings = tenant.settings().await?;

    Ok(settings.map_or(TenantSetting::POS_DEFAULTS, |settings| settings.pos_section()))
}

/// Whether the tenant never registers customers. Nobody can be selected anywhere, and there are
/// no credit notes, since only a customer can hold one.
pub async fn walkin_only() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.walkin_only)
}

/// The opposite of [`walkin_only`].
pub async fn has_customers() -> laravel::Result<bool> {
    Ok(!walkin_only().await?)
}

/// Whether the till may complete a sale that leaves something owing. When on, only a registered
/// customer may owe, within their own credit rules.
pub async fn credit_sales_enabled() -> laravel::Result<bool> {
    let pos = for_current_tenant().await?;

    Ok(!pos.walkin_only && pos.credit_sales_enabled)
}

/// For how many minutes after a sale a cashier may amend it without a manager.
pub async fn amend_window_minutes() -> laravel::Result<i64> {
    Ok(for_current_tenant().await?.amend_window_minutes)
}

/// Whether a printed sale may be amended at all.
pub async fn allow_amend() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.allow_amend)
}

/// Whether the loyalty module is on. When off, nothing shows it, and points can't be earned or
/// redeemed.
pub async fn loyalty_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.loyalty_enabled)
}

/// Whether vouchers and promotions are on. When off, every voucher code is refused.
pub async fn vouchers_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.vouchers_enabled)
}

/// Whether sales at the till can earn employees sale points.
pub async fn employee_commission_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.employee_commission_enabled)
}

/// Whether the workspace gives commission. Points are earned either way.
pub async fn employee_commission_given() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.employee_commission_given)
}

/// The percent of each sale that its employees share: 0.05 is 0.05%. It's 0 while commission is
/// off or not given.
pub async fn employee_commission_rate() -> laravel::Result<f64> {
    let pos = for_current_tenant().await?;
    if !pos.employee_commission_enabled || !pos.employee_commission_given {
        return Ok(0.0);
    }

    Ok(TenantSetting::commission_rate(Some(pos.employee_commission_rate)))
}

/// Whether invoices show a section with the discount's details.
pub async fn show_discount_details() -> laravel::Result<bool> {
    let settings = context::current().settings().await?;

    Ok(settings.is_some_and(|settings| settings.pos_show_discount_details))
}

/// Whether the terminals may sell an "unlisted item": a typed line for goods that aren't in the
/// system yet. It has no product and never touches stock.
pub async fn unlisted_items_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.unlisted_items_enabled)
}

/// Whether the tills have a second screen that shows the customer the sale.
pub async fn customer_display_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.customer_display_enabled)
}

/// Whether the customer display has a keypad for the shopper's loyalty phone number. That needs
/// the display, the loyalty module and registered customers.
pub async fn customer_display_numpad_enabled() -> laravel::Result<bool> {
    let pos = for_current_tenant().await?;

    Ok(pos.customer_display_enabled && pos.loyalty_enabled && !pos.walkin_only && pos.customer_display_numpad_enabled)
}

/// The clip that the customer display plays between sales, or `None` for its built-in welcome.
pub async fn customer_display_media_url() -> laravel::Result<Option<String>> {
    Ok(for_current_tenant().await?.customer_display_media_url)
}

/// Whether a cashier may sell a batch-tracked product from any lot with stock. When off, only the
/// next lot to sell can be picked, unless the cashier holds `inventory_batches.override`.
pub async fn free_lot_selection() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.free_lot_selection)
}

/// The layout that every till opens in: `touch` or `keyboard`.
pub async fn default_layout() -> laravel::Result<&'static str> {
    Ok(for_current_tenant().await?.default_layout)
}

/// When the default layout last changed, as a Unix timestamp. Tills compare their own choice of
/// layout with it.
pub async fn default_layout_changed_at() -> laravel::Result<Option<i64>> {
    Ok(for_current_tenant().await?.default_layout_set_at)
}

/// Whether the touchscreen's checkout has a keypad for the amount.
pub async fn checkout_keypad() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.checkout_keypad)
}

/// Whether keyboard billing makes the cashier type the cash received, rather than assume the
/// exact amount.
pub async fn require_cash_received_confirmation() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.require_cash_received_confirmation)
}

/// Whether this business uses approval passwords.
pub async fn approval_passwords_enabled() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.approval_passwords_enabled)
}

/// Whether sales may go beyond the recorded stock, which leaves a visible deficit.
pub async fn allow_negative_stock() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.allow_negative_stock)
}

/// Whether editing a line's amount changes its quantity, rather than its unit price.
pub async fn line_amount_changes_quantity() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.line_amount_changes_quantity)
}

/// Whether the business keeps the same float in its tills. A shift then opens on the amount that
/// the till was last opened with, instead of the one it was closed with, and closing only asks to
/// confirm.
pub async fn steady_cash_float() -> laravel::Result<bool> {
    Ok(for_current_tenant().await?.steady_cash_float)
}

/// The tenant's name on the till and the panel: the invoice's business name, or else the branding
/// name, or else the application's.
pub async fn business_name() -> laravel::Result<String> {
    let settings = context::current().settings().await?;
    let names = settings
        .iter()
        .flat_map(|settings| [&settings.invoice_business_name, &settings.branding_app_name]);

    Ok(names
        .flatten()
        .map(|name| php::trim(name))
        .find(|name| !name.is_empty())
        .map_or_else(|| laravel::config().app.name.clone(), str::to_owned))
}

/// Whether a sale completed at `completed_at` can still be amended.
pub async fn can_amend_invoice(completed_at: Option<DateTime>) -> laravel::Result<bool> {
    let pos = for_current_tenant().await?;
    let Some(completed_at) = completed_at.filter(|_| pos.allow_amend) else {
        return Ok(false);
    };
    let since = laravel::now().timestamp() - pos.amend_window_minutes.minutes();

    Ok(clock::instant(completed_at) >= since)
}
