//! The classes that read and write a tenant's settings.

use app::models::central::{Tenant, TenantSetting};
use app::models::inventory::StockBatch;
use app::services::ai::ai_recommendation_settings as ai;
use app::services::{
    app_settings, cashier_max_discount, cost_tracking, discount_limits, pos_settings, price_settings,
    product_tracking_settings as tracking, tenant_settings_writer, vat_settings,
};
use app::support::{json as php_json, tenant_features};
use app::tenancy::Scoped;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::Args;

pub async fn pos(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    use pos_settings as service;

    match method {
        "forCurrentTenant" => json(service::for_current_tenant().await),
        "forTenant" => json(async { service::for_tenant(&tenant(args).await?).await }.await),
        "walkinOnly" => json(service::walkin_only().await),
        "hasCustomers" => json(service::has_customers().await),
        "creditSalesEnabled" => json(service::credit_sales_enabled().await),
        "amendWindowMinutes" => json(service::amend_window_minutes().await),
        "allowAmend" => json(service::allow_amend().await),
        "loyaltyEnabled" => json(service::loyalty_enabled().await),
        "vouchersEnabled" => json(service::vouchers_enabled().await),
        "employeeCommissionEnabled" => json(service::employee_commission_enabled().await),
        "employeeCommissionGiven" => json(service::employee_commission_given().await),
        "employeeCommissionRate" => json(service::employee_commission_rate().await),
        "showDiscountDetails" => json(service::show_discount_details().await),
        "unlistedItemsEnabled" => json(service::unlisted_items_enabled().await),
        "customerDisplayEnabled" => json(service::customer_display_enabled().await),
        "customerDisplayNumpadEnabled" => json(service::customer_display_numpad_enabled().await),
        "customerDisplayMediaUrl" => json(service::customer_display_media_url().await),
        "freeLotSelection" => json(service::free_lot_selection().await),
        "defaultLayout" => json(service::default_layout().await),
        "defaultLayoutChangedAt" => json(service::default_layout_changed_at().await),
        "checkoutKeypad" => json(service::checkout_keypad().await),
        "requireCashReceivedConfirmation" => json(service::require_cash_received_confirmation().await),
        "approvalPasswordsEnabled" => json(service::approval_passwords_enabled().await),
        "allowNegativeStock" => json(service::allow_negative_stock().await),
        "lineAmountChangesQuantity" => json(service::line_amount_changes_quantity().await),
        "steadyCashFloat" => json(service::steady_cash_float().await),
        "businessName" => json(service::business_name().await),
        "canAmendInvoice" => {
            let completed_at = args.get(0, "completedAt").as_str().map(|_| args.time(0, "completedAt"));

            json(service::can_amend_invoice(completed_at).await)
        }
        _ => None,
    }
}

pub async fn app(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    use app_settings as service;

    match method {
        "all" => json(service::all().await),
        "forTenant" => json(async { service::for_tenant(&tenant(args).await?).await }.await),
        "salesOrderDeadlineWarningDays" => json(service::sales_order_deadline_warning_days().await),
        "salesOrderAutoInvoice" => json(service::sales_order_auto_invoice().await),
        "salesOrderWhatsappTarget" => json(service::sales_order_whatsapp_target().await),
        "salesOrderWhatsappIsGroup" => json(service::sales_order_whatsapp_is_group().await),
        _ => None,
    }
}

pub async fn price(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    use price_settings as service;

    match method {
        "costMode" => json(Ok(service::cost_mode(args.get(0, "mode").as_str()))),
        "costCalculated" => json(service::cost_calculated().await),
        "freeGoodsAllocation" => json(service::free_goods_allocation().await),
        "discountLimitsEnabled" => json(service::discount_limits_enabled().await),
        "lastPrices" => json(service::last_prices().await),
        "cashierDiscountShare" => json(service::cashier_discount_share().await),
        _ => None,
    }
}

pub async fn cost(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "mode" => json(cost_tracking::mode().await),
        "enabled" => json(cost_tracking::enabled().await),
        "validateReceipt" => json(cost_tracking::validate_receipt(args.get(0, "cost")).await),
        _ => None,
    }
}

pub async fn product_tracking(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let flags = || (args.to(0, "batch"), args.to(1, "serial"), args.to(2, "expiry"));
    let options = |options: Vec<(String, String)>| object(options);

    match method {
        "profileLabels" => json(Ok(object(tracking::profile_labels()))),
        "forCurrentTenant" => json(tracking::for_current_tenant().await),
        "forTenant" => json(async { tracking::for_tenant(&tenant(args).await?).await }.await),
        "mode" => json(tracking::mode().await),
        "configuredProfiles" => json(tracking::configured_profiles().await),
        "lockedProfile" => json(tracking::locked_profile().await),
        "allowedProfiles" => json(tracking::allowed_profiles().await),
        "isFlexible" => json(tracking::is_flexible().await),
        "isUnrestricted" => json(tracking::is_unrestricted().await),
        "forcedFlags" => json(tracking::forced_flags().await),
        "defaultProfile" => json(tracking::default_profile().await),
        "description" => json(tracking::description().await),
        "sqlFlag" => json(tracking::sql_flag(&args.text(0, "column"), &args.text(1, "flag")).await),
        "choices" => json(tracking::choices(args.get(0, "current").as_str()).await.map(options)),
        "profileOf" => {
            let (batch, serial, expiry) = flags();

            json(Ok(tracking::profile_of(batch, serial, expiry)))
        }
        "allows" => {
            let (batch, serial, expiry) = flags();

            json(tracking::allows(batch, serial, expiry).await)
        }
        "nearestAllowed" => {
            let (batch, serial, expiry) = flags();

            json(tracking::nearest_allowed(batch, serial, expiry).await)
        }
        "allowsToggling" => {
            let (batch, serial, expiry) = flags();

            json(tracking::allows_toggling(batch, serial, expiry, &args.text(3, "field")).await)
        }
        "afterToggle" => {
            let (batch, serial, expiry) = flags();

            json(Ok(tracking::after_toggle(
                batch,
                serial,
                expiry,
                &args.text(3, "field"),
            )))
        }
        _ => None,
    }
}

pub async fn vat(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "enabled" => json(vat_settings::enabled().await),
        "enabledForTenant" => json(async { vat_settings::enabled_for_tenant(&tenant(args).await?).await }.await),
        _ => None,
    }
}

pub async fn ai_recommendations(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "forCurrentTenant" => json(ai::for_current_tenant().await),
        "forTenant" => json(async { ai::for_tenant(&tenant(args).await?).await }.await),
        "enabled" => json(ai::enabled().await),
        "defaultLeadTimeDays" => json(ai::default_lead_time_days().await),
        "safetyStockDays" => json(ai::safety_stock_days().await),
        "orderCoverDays" => json(ai::order_cover_days().await),
        "velocityWindowDays" => json(ai::velocity_window_days().await),
        "slowMovingDays" => json(ai::slow_moving_days().await),
        _ => None,
    }
}

pub async fn features(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "all" => json(Ok(object(
            tenant_features::ALL.iter().map(|feature| (feature.key, feature)),
        ))),
        "valuesFor" => json(
            args.optional_model::<TenantSetting>(0, "settings")
                .await
                .map(|settings| object(tenant_features::values_for(settings.as_ref()))),
        ),
        "toSections" => json(Ok(tenant_features::to_sections(&map(args.get(0, "values"))))),
        _ => None,
    }
}

pub async fn writer(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "write" => json(
            async {
                let values = map(args.get(2, "values"));

                tenant_settings_writer::write(&tenant(args).await?, &args.text(1, "section"), &values).await
            }
            .await,
        ),
        "currencySymbolFor" => json(tenant_settings_writer::currency_symbol_for(args.get(0, "code")).await),
        _ => None,
    }
}

pub async fn tenant_setting(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let number = |name| php_json::numeric(args.get(0, name));

    match method {
        "commissionRate" => return json(Ok(TenantSetting::commission_rate(number("rate")))),
        "cashierShare" => return json(Ok(TenantSetting::cashier_share(number("share")))),
        "posLayout" => return json(Ok(TenantSetting::pos_layout(args.get(0, "layout").as_str()))),
        "normalizeBranches" => return json(Ok(TenantSetting::normalize_branches(args.get(0, "branches")))),
        "flatten" => return json(Ok(TenantSetting::flatten(&map(args.get(0, "nested"))))),
        _ => {}
    }

    // The scenario's setup gave PHP's container the tenant's own row.
    let settings = match app::tenancy::context::current().settings().await {
        Ok(settings) => settings.expect("the tenant has a settings row"),
        Err(error) => return Some(Err(error)),
    };
    match method {
        "toNestedArray" => json(Ok(settings.to_nested())),
        "branchList" => json(Ok(settings.branch_list())),
        "posSection" => json(Ok(settings.pos_section())),
        "salesOrderSection" => json(Ok(settings.sales_order_section())),
        "inventorySection" => json(Ok(settings.inventory_section())),
        "aiSection" => json(Ok(settings.ai_section())),
        "customerDisplayMediaUrl" => json(Ok(settings.customer_display_media_url())),
        _ => None,
    }
}

pub async fn limits(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    use discount_limits as service;

    let place = || (args.to(0, "productId"), args.to(1, "branchId"));

    match method {
        "enabled" => json(service::enabled().await),
        "levels" => {
            let price = |index, name| args.optional_float(index, name);

            json(
                service::levels(
                    price(0, "selling"),
                    price(1, "cost"),
                    price(2, "markup"),
                    price(3, "limit"),
                    price(4, "minimum"),
                )
                .await,
            )
        }
        "forLot" => json(async { service::for_lot(&args.model(0, "lot").await?).await }.await),
        "forLots" => json(async { service::for_lots(&lots(args).await?).await }.await),
        "shelfLimit" => {
            let (product_id, branch_id) = place();

            json(service::shelf_limit(product_id, branch_id).await)
        }
        "shelfMinimum" => {
            let (product_id, branch_id) = place();

            json(service::shelf_minimum(product_id, branch_id).await)
        }
        "poolCosts" => {
            let product_ids: Vec<u64> = args.to(0, "productIds");

            json(service::pool_costs(&product_ids, args.to(1, "branchId")).await)
        }
        _ => None,
    }
}

pub async fn max_discount(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "forLots" => json(async { cashier_max_discount::for_lots(&lots(args).await?).await }.await),
        _ => None,
    }
}

async fn tenant(args: &Args) -> laravel::Result<Tenant> {
    args.model(0, "tenant").await
}

async fn lots(args: &Args) -> laravel::Result<Vec<StockBatch>> {
    let mut lots = Vec::new();
    for lot in args.get(0, "lots").as_array().into_iter().flatten() {
        let id = lot["key"].as_u64().expect("a lot has an id");
        lots.push(StockBatch::unscoped().find_or_fail(id).await?);
    }

    Ok(lots)
}

/// A PHP array with these keys.
pub fn object<K: ToString, V: serde::Serialize>(entries: impl IntoIterator<Item = (K, V)>) -> Value {
    entries
        .into_iter()
        .map(|(key, entry)| (key.to_string(), value!(entry)))
        .collect::<Map<_, _>>()
        .into()
}

fn map(value: &Value) -> Map<String, Value> {
    value.as_object().cloned().unwrap_or_default()
}
