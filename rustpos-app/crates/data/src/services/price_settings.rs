//! `App\Services\PriceSettings`: how the workspace arrives at its prices, which purchase costs,
//! GRNs and the till all read. A tenant with no settings row gets the defaults.

use std::sync::Arc;

use super::grn_discount_calculator::{self, FREE_GOODS_ITEM};
use super::pos_settings;
use crate::models::central::TenantSetting;
use crate::support::php;
use crate::tenancy::context;

/// The Cost Price is worked out from the supplier's bill. Supplier price lists, the cost
/// breakdown, the free goods choice, the price levels and the till's limits come with it.
pub const COST_CALCULATED: &str = "calculated";

/// The cost is entered on the GRN, with none of the above.
pub const COST_ENTERED: &str = "entered";

/// Turns any stored value into one of the two modes.
pub fn cost_mode(mode: Option<&str>) -> &'static str {
    if mode == Some(COST_CALCULATED) {
        COST_CALCULATED
    } else {
        COST_ENTERED
    }
}

/// Whether this workspace works with calculated costs.
pub async fn cost_calculated() -> laravel::Result<bool> {
    let row = row().await?;
    let mode = row
        .as_ref()
        .map_or(TenantSetting::INVENTORY_DEFAULTS.cost_price_mode, |row| {
            row.inventory_cost_price_mode.as_str()
        });

    Ok(cost_mode(Some(mode)) == COST_CALCULATED)
}

/// How a new GRN spreads the saving from free goods, until it says otherwise.
pub async fn free_goods_allocation() -> laravel::Result<&'static str> {
    // Entered costs keep each item's free goods on that item.
    if !cost_calculated().await? {
        return Ok(FREE_GOODS_ITEM);
    }
    let row = row().await?;
    let method = row
        .as_ref()
        .map_or(TenantSetting::INVENTORY_DEFAULTS.free_goods_allocation, |row| {
            row.inventory_free_goods_allocation.as_str()
        });

    Ok(grn_discount_calculator::free_goods_method(Some(method)))
}

/// Whether the till holds manual discounts and price changes to the Cashier Discount Limit and,
/// with calculated costs, to the Minimum Selling Price.
///
/// With entered costs that needs approval passwords too, since a password is what approves a
/// price below the limit.
pub async fn discount_limits_enabled() -> laravel::Result<bool> {
    let enabled = row()
        .await?
        .map_or(TenantSetting::POS_DEFAULTS.discount_limits_enabled, |row| {
            row.pos_discount_limits_enabled
        });

    Ok(enabled && (cost_calculated().await? || pos_settings::approval_passwords_enabled().await?))
}

/// Whether goods carry a Last Price: entered costs that are held to discount limits.
///
/// The Last Price is the Cashier Discount Limit (`stock_batches.discount_limit_price`) by the name
/// the business uses. It's the Selling Price when none was entered, and there is no Minimum
/// Selling Price.
pub async fn last_prices() -> laravel::Result<bool> {
    Ok(!cost_calculated().await? && discount_limits_enabled().await?)
}

/// How much of the room between the Selling Price and the Minimum Selling Price a cashier may
/// give, in percent, where the goods have no Cashier Discount Limit of their own.
pub async fn cashier_discount_share() -> laravel::Result<f64> {
    let share = row()
        .await?
        .map(|row| php::float(row.pos_cashier_discount_share.clone()));

    Ok(TenantSetting::cashier_share(share))
}

async fn row() -> laravel::Result<Option<Arc<TenantSetting>>> {
    context::current().settings().await
}
