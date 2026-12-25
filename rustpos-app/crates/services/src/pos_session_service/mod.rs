//! `App\Services\PosSessionService`: a till's shifts, from the opening balance to the closing
//! count.
//!
//! PHP keeps the till that a device works on in the web session, under [`DEVICE_TILL_SESSION_KEY`].
//! The functions here that need it take its id as `device_till`.

mod reconciliation;
mod shifts;

use serde::Serialize;

pub use self::reconciliation::{
    AppliedVoucher, CashLine, EncashedVoucher, MethodTotal, Reconciliation, SyncIssue, SyncSummary, VoucherSummary,
    reconciliation, sync_summary, voucher_summary,
};
pub use self::shifts::{
    Count, close, close_cashier, open, previous_closed_session, previous_closing_balance, steady_opening_balance,
    suggested_opening_balance,
};

use crate::cash_movement_service;
use crate::models::lookups::Status;
use crate::models::sales::{PosSession, Till};
use crate::models::{Branch, User};
use crate::support::{exceptions, lazy};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;

/// The POS terminal sets it when a till is chosen, and clears it when the shift closes.
pub const DEVICE_TILL_SESSION_KEY: &str = "pos_till_id";

const CASHIER_CLOSED: &str = "The cashier shift is closed. Wait for the manager to close the till.";

/// What the order desk shows about this device's till before anyone types a payment.
#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct DeviceTillStatus {
    /// Whether a payment would be accepted right now.
    pub ready: bool,
    pub till: Option<String>,
    pub branch: Option<String>,
    pub shift_open: bool,
    pub opened_by: Option<String>,
    pub expected_cash: Option<f64>,
    pub message: String,
}

/// The open session of a till. It looks in every branch, because the session decides the branch:
/// the till was checked when it was chosen.
pub async fn open_session_for_till(till_id: u64) -> laravel::Result<Option<PosSession>> {
    PosSession::everywhere()
        .await?
        .filter(PosSession::till_id.eq(till_id))
        .filter(PosSession::in_status(Status::SESSION_OPEN, false).await?)
        .order_by(PosSession::created_at.desc())
        .first()
        .await
}

/// The open session of the till that this device works on.
pub async fn active_session_for_device(device_till: Option<u64>) -> laravel::Result<Option<PosSession>> {
    match device_till {
        Some(till_id) => open_session_for_till(till_id).await,
        None => Ok(None),
    }
}

/// The till that this device works on, with or without an open shift. `None` when no till was
/// chosen, or the chosen one was deleted.
pub async fn connected_till_for_device(device_till: Option<u64>) -> laravel::Result<Option<Till>> {
    let Some(till_id) = device_till else {
        return Ok(None);
    };

    Till::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .find(till_id)
    .await
}

/// What [`require_device_session`] would refuse, as a line to show. `branch_id` is the order's, when
/// it's known.
pub async fn device_till_status(device_till: Option<u64>, branch_id: Option<u64>) -> laravel::Result<DeviceTillStatus> {
    let Some(till) = connected_till_for_device(device_till).await? else {
        return Ok(DeviceTillStatus {
            message: "No till connected on this device — payments on orders need a connected till with an open \
                      shift. Choose a till on the POS terminal first."
                .into(),
            ..DeviceTillStatus::default()
        });
    };
    let branch = branch_name(&till).await?;
    let mut status = DeviceTillStatus {
        till: Some(till.name.clone()),
        branch: branch.clone(),
        ..DeviceTillStatus::default()
    };

    let Some(session) = open_session_for_till(till.id).await? else {
        status.message = format!(
            "Till {} is connected but its shift is not open — open it on the POS terminal before recording a payment.",
            till.name
        );
        return Ok(status);
    };
    let opened_by: Option<User> = lazy::one(None, session.opened_by).await?;
    status.shift_open = true;
    status.opened_by = opened_by.map(|user| user.name);
    status.expected_cash = Some(cash_movement_service::expected_balance(&session).await?);

    if !session.is_cashier_open().await? {
        status.message = format!(
            "The cashier shift on {} is closed. Wait for the manager to close the till.",
            till.name
        );
    } else if branch_id.is_some_and(|branch_id| till.branch_id.unwrap_or_default() != branch_id) {
        status.message = format!(
            "Till {} belongs to {}, not this order's branch — connect a till at the order's branch to record a \
             payment.",
            till.name,
            branch.unwrap_or_default()
        );
    } else {
        let place = branch.map(|branch| format!(" ({branch})")).unwrap_or_default();
        status.ready = true;
        status.message = format!(
            "Connected to till {}{place} — cash payments go into this drawer.",
            till.name
        );
    }

    Ok(status)
}

/// The session that a payment taken on this device is recorded in.
///
/// It never falls back to another open shift of the branch. The cash goes into the drawer in front
/// of the cashier, and recording it for another till would leave one drawer over and the other
/// short.
pub async fn require_device_session(device_till: Option<u64>, branch_id: u64) -> laravel::Result<PosSession> {
    let Some(till) = connected_till_for_device(device_till).await? else {
        return Err(exceptions::runtime(
            "No till is connected on this device. Open the POS terminal, choose the till you are working on and open \
             its shift, then come back and record the payment.",
        ));
    };
    if till.branch_id.unwrap_or_default() != branch_id {
        return Err(exceptions::runtime(format!(
            "The till connected on this device ({}) belongs to {}, not the branch this order was taken in. Connect a \
             till at the order's branch first.",
            till.name,
            branch_name(&till).await?.unwrap_or_default()
        )));
    }

    let Some(session) = open_session_for_till(till.id).await? else {
        return Err(exceptions::runtime(format!(
            "Till {} is connected but has no shift open. Open its shift on the POS terminal before recording a \
             payment.",
            till.name
        )));
    };
    if !session.is_cashier_open().await? {
        return Err(exceptions::runtime(CASHIER_CLOSED));
    }

    Ok(session)
}

/// Locks a till session, whatever its branch, and checks that its cashier shift is still open.
pub async fn lock_cashier_open(session_id: u64) -> laravel::Result<PosSession> {
    let session = PosSession::everywhere()
        .await?
        .lock_for_update()
        .find_or_fail(session_id)
        .await?;
    if !session.is_cashier_open().await? {
        return Err(exceptions::runtime(CASHIER_CLOSED));
    }

    Ok(session)
}

async fn branch_name(till: &Till) -> laravel::Result<Option<String>> {
    let branch: Option<Branch> = lazy::one_with_trashed(None, till.branch_id).await?;

    Ok(branch.map(|branch| branch.name))
}
