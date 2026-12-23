//! `App\Support\TillCash`: who may see how much cash is in the till drawer at the POS.
//!
//! The drawer's running balance is hidden at the till, unless the user holds
//! `pos.view_till_cash`: the cashier counts the drawer blind, and the customer never sees it on
//! the screen. The permission has to be granted on purpose, to a role or to the user. A full
//! administrator's access to everything doesn't count for it.

use crate::models::User;
use crate::tenancy::context;

pub const PERMISSION: &str = "pos.view_till_cash";

/// Whether the user, or without one the signed-in user, sees the drawer's cash.
pub async fn visible_to(user: Option<&User>) -> laravel::Result<bool> {
    let signed_in = context::current().user();
    let Some(user) = user.or(signed_in.as_deref()) else {
        return Ok(false);
    };

    // `has_permission_to` applies the tenant's ceiling. Looking for the grant itself keeps out a
    // full administrator who wasn't given it.
    Ok(!normal_only(Some(user)).await?
        && user.has_permission_to(PERMISSION).await?
        && user
            .cached_permission_names()
            .await?
            .iter()
            .any(|name| name == PERMISSION))
}

/// Whether the user, or without one the signed-in user, is limited to normal invoices.
pub async fn normal_only(user: Option<&User>) -> laravel::Result<bool> {
    let context = context::current();
    match user {
        Some(user) => context.is_ta_user_for(user).await,
        None => context.is_ta_user().await,
    }
}
