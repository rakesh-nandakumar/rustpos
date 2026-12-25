//! `App\Support\TillCash`: who may see how much cash is in the till drawer at the POS.
//!
//! The drawer's running balance is hidden at the till, unless the user holds
//! `pos.view_till_cash`: the cashier counts the drawer blind, and the customer never sees it on
//! the screen. The permission has to be granted on purpose, to a role or to the user. A full
//! administrator's access to everything doesn't count for it.

use crate::models::User;
use crate::models::sales::PosSession;
use crate::pos_session_service::{self, Reconciliation, SyncSummary};
use crate::support::php;
use crate::tenancy::context;
use crate::{approval_passwords, cash_movement_service};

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

/// Whether the "Open till" and "Close till" dialogs show the user, or without one the signed-in
/// user, the drawer's cash only once a Till management password is entered there. Until then the
/// server sends neither the balance to carry forward nor the expected one.
pub async fn behind_password(user: Option<&User>) -> laravel::Result<bool> {
    let signed_in = context::current().user();
    let Some(user) = user.or(signed_in.as_deref()) else {
        return Ok(false);
    };

    Ok(!visible_to(Some(user)).await?
        && !normal_only(Some(user)).await?
        && approval_passwords::asks(approval_passwords::POS_TILL_MANAGEMENT, Some(user)).await?)
}

/// The cash that should be in a shift's drawer, if the user may see it.
pub async fn expected_for(session: &PosSession, user: Option<&User>) -> laravel::Result<Option<f64>> {
    if !visible_to(user).await? {
        return Ok(None);
    }

    cash_movement_service::expected_balance(session).await.map(Some)
}

/// The figures of a shift as the signed-in user may see them. `is_revealed` when a Till management
/// password was just entered for them.
///
/// `None` for an account that is limited to normal invoices: the figures count every sale.
pub async fn reconciliation_for(
    session: &PosSession,
    sync: Option<SyncSummary>,
    is_revealed: bool,
) -> laravel::Result<Option<Reconciliation>> {
    if normal_only(None).await? {
        return Ok(None);
    }
    let mut figures = Box::pin(pos_session_service::reconciliation(session, sync)).await?;
    if !is_revealed {
        redact(&mut figures, None).await?;
    }

    Ok(Some(figures))
}

/// [`reconciliation_for`], for the report of the cashier's own close: what they counted against what
/// the drawer should have held at that moment.
pub async fn cashier_reconciliation_for(
    session: &PosSession,
    sync: Option<SyncSummary>,
    is_revealed: bool,
) -> laravel::Result<Option<Reconciliation>> {
    if normal_only(None).await? {
        return Ok(None);
    }
    let mut figures = Box::pin(pos_session_service::reconciliation(session, sync)).await?;
    if !is_revealed && !visible_to(None).await? {
        redact(&mut figures, None).await?;

        return Ok(Some(figures));
    }

    if session.cashier_closed_at.is_some() {
        let expected = session.cashier_expected_balance.clone().map_or(0.0, php::float);
        let counted = session.cashier_counted_balance.clone().map_or(0.0, php::float);
        figures.expected_balance = Some(expected);
        figures.counted_balance = Some(counted);
        figures.variance = Some(php::round(counted - expected, 2));
    } else {
        figures.expected_balance = Some(cash_movement_service::expected_balance(session).await?);
        figures.counted_balance = None;
        figures.variance = None;
    }

    Ok(Some(figures))
}

/// Takes the drawer's cash out of the figures for someone who may not see it. The vouchers stay
/// listed: only the cash that each one took out of the drawer is the manager's.
pub async fn redact(figures: &mut Reconciliation, user: Option<&User>) -> laravel::Result<()> {
    if visible_to(user).await? {
        return Ok(());
    }

    figures.sales_cash = None;
    figures.cash_in = None;
    figures.cash_out = None;
    figures.voucher_payouts = None;
    figures.refunds = None;
    figures.expected_balance = None;
    figures.counted_balance = None;
    figures.variance = None;
    figures.cash_in_lines.clear();
    figures.cash_out_lines.clear();
    for voucher in &mut figures.vouchers.voucher_encashments {
        voucher.payout = None;
    }
    figures.cash_hidden = true;

    Ok(())
}
