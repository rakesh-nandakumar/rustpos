//! Opening and closing a till's shift.

use laravel::model::{create, update};
use serde_json::json;

use super::reconciliation::sync_summary;
use crate::models::lookups::Status;
use crate::models::sales::PosSession;
use crate::stock_columns::price;
use crate::support::reason_options::{self, till_variance};
use crate::support::{clock, exceptions, php, shared};
use crate::tenancy::context;
use crate::{audit_log, cash_movement_service, pos_settings, till_cash};

/// The count at the close of a shift, and what the operator said about it. Without a count, the
/// drawer is taken to hold what it should.
#[derive(Clone, Copy, Debug, Default)]
pub struct Count<'a> {
    pub closing_balance: Option<f64>,
    pub note: Option<&'a str>,
    /// A key of [`till_variance`].
    pub reason: Option<&'a str>,
}

/// Opens a shift.
///
/// The cash of a till carries forward from one shift to the next, so the opening balance must be
/// the last closing balance, unless a reason is given. A business on a steady cash float takes its
/// takings out between shifts: there it must be the last *opening* balance.
pub async fn open(
    branch_id: u64,
    till_id: u64,
    opening_balance: f64,
    note: Option<&str>,
    reason: Option<&str>,
) -> laravel::Result<PosSession> {
    shared::transaction(async |_| {
        let open_id = status_id(Status::SESSION_OPEN).await?;
        // In every branch, as for `open_session_for_till`.
        let is_open = PosSession::everywhere()
            .await?
            .filter(PosSession::till_id.eq(till_id))
            .filter(PosSession::status_id.eq(open_id))
            .exists()
            .await?;
        if is_open {
            return Err(exceptions::runtime("This till already has an open session."));
        }

        let previous = previous_closed_session(till_id).await?;
        let previous_closing = previous.as_ref().and_then(closing_balance);
        let is_steady = pos_settings::steady_cash_float().await?;
        let suggested = if is_steady {
            previous.as_ref().map(steady_opening_balance)
        } else {
            previous_closing
        };

        let (reason, note) = (tidy(reason), tidy(note));
        if let Some(suggested) = suggested.filter(|suggested| php::round(opening_balance - suggested, 2) != 0.0) {
            if reason.is_none() && note.is_none() {
                return Err(exceptions::runtime(different_opening(
                    suggested,
                    is_steady,
                    till_cash::normal_only(None).await?,
                )));
            }
            if reason_options::is_other(reason) && note.is_none() {
                return Err(exceptions::runtime(
                    "Please describe the reason for the different opening balance.",
                ));
            }
        }
        let note = reason_options::combine(reason, note, till_variance());

        let session = create!(PosSession {
            branch_id,
            till_id,
            status_id: open_id,
            opening_balance: price(opening_balance)?,
            // A steady float is counted in afresh.
            normal_cash_carry_forward: is_steady.then_some(false),
            opening_note: note.clone(),
            opened_at: clock::now(),
            opened_by: context::current().user_id(),
        })
        .await?;

        let mut details = json!({
            "opening_balance": php::float_to_string(opening_balance),
            "previous_closing_balance": previous_closing.map(php::float_to_string),
        });
        if is_steady {
            details["suggested_opening_balance"] = json!(suggested.map(php::float_to_string));
        }
        details["opening_note"] = json!(note);
        audit_log::record("pos_session.opened", &session, details).await?;

        Ok(session)
    })
    .await
}

/// What was counted when the till's last shift closed.
pub async fn previous_closing_balance(till_id: u64) -> laravel::Result<Option<f64>> {
    Ok(previous_closed_session(till_id)
        .await?
        .as_ref()
        .and_then(closing_balance))
}

/// What the "Open till" dialog suggests on a steady cash float: the amount that the till's last
/// closed shift was opened with.
pub async fn suggested_opening_balance(till_id: u64) -> laravel::Result<Option<f64>> {
    Ok(previous_closed_session(till_id)
        .await?
        .as_ref()
        .map(steady_opening_balance))
}

/// The amount that a shift was opened with.
pub fn steady_opening_balance(session: &PosSession) -> f64 {
    php::float(session.opening_balance.clone())
}

/// The till's last shift that was closed with a count.
pub async fn previous_closed_session(till_id: u64) -> laravel::Result<Option<PosSession>> {
    PosSession::everywhere()
        .await?
        .filter(PosSession::till_id.eq(till_id))
        .filter(PosSession::in_status(Status::SESSION_CLOSED, false).await?)
        .filter(PosSession::closing_balance.is_not_null())
        .order_by(PosSession::closed_at.desc())
        .order_by(PosSession::id.desc())
        .first()
        .await
}

/// Closes a shift. The expected balance is written down as it is now: a report that worked it out
/// again could drift.
pub async fn close(session: &mut PosSession, count: Count<'_>) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *session = lock(session.id).await?;
        if !session.is_open().await? {
            return Err(exceptions::runtime("Session is not open."));
        }

        let expected = cash_movement_service::expected_balance(session).await?;
        let counted = count.closing_balance.unwrap_or(expected);
        let variance = php::round(counted - expected, 2);
        let note = closing_note(counted, expected, count, till_cash::visible_to(None).await?)?;

        update!(session {
            status_id: status_id(Status::SESSION_CLOSED).await?,
            closing_balance: price(counted)?,
            expected_balance: price(expected)?,
            variance: price(variance)?,
            close_note: note.clone(),
            closed_at: clock::now(),
            closed_by: context::current().user_id(),
        })
        .await?;
        audit_log::record(
            "pos_session.closed",
            &*session,
            json!({
                "closing_balance": php::float_to_string(counted),
                "expected_balance": php::float_to_string(expected),
                "variance": php::float_to_string(variance),
                "note": note,
            }),
        )
        .await?;

        Ok(())
    })
    .await
}

/// Closes the cashier's shift with their count, and then the till with it.
pub async fn close_cashier(session: &mut PosSession, count: Count<'_>) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *session = lock(session.id).await?;
        if !session.is_cashier_open().await? {
            return Err(exceptions::runtime("The cashier shift is already closed."));
        }
        let pending = sync_summary(session).await?.sync_pending;
        if pending > 0 {
            return Err(exceptions::runtime(format!(
                "{pending} sale(s) from this shift are still being posted to the server. Wait a moment, then close \
                 the till again."
            )));
        }

        let expected = cash_movement_service::expected_balance(session).await?;
        let counted = count.closing_balance.unwrap_or(expected);
        let note = closing_note(counted, expected, count, till_cash::visible_to(None).await?)?;

        update!(session {
            cashier_closed_at: clock::now(),
            cashier_closed_by: context::current().user_id(),
            cashier_counted_balance: price(counted)?,
            cashier_expected_balance: price(expected)?,
            cashier_close_note: note.clone(),
        })
        .await?;
        audit_log::record(
            "pos_session.cashier_closed",
            &*session,
            json!({
                "counted_balance": php::float_to_string(counted),
                "expected_balance": php::float_to_string(expected),
                "note": note,
            }),
        )
        .await?;

        // PHP passes the combined note on with the reason, so the till's note names the reason twice.
        close(
            session,
            Count {
                closing_balance: Some(counted),
                note: note.as_deref(),
                reason: count.reason,
            },
        )
        .await
    })
    .await
}

/// `$session->refresh()` under a lock, whatever the session's branch.
async fn lock(session_id: u64) -> laravel::Result<PosSession> {
    PosSession::everywhere()
        .await?
        .lock_for_update()
        .find_or_fail(session_id)
        .await
}

/// The note to store for a count, or a refusal when the count differs and nobody said why.
fn closing_note(
    counted: f64,
    expected: f64,
    count: Count<'_>,
    shows_expected: bool,
) -> laravel::Result<Option<String>> {
    let (reason, note) = (tidy(count.reason), tidy(count.note));
    let variance = php::round(counted - expected, 2);

    if variance != 0.0 && reason.is_none() && note.is_none() {
        return Err(exceptions::runtime(if shows_expected {
            format!(
                "Counted cash ({}) does not match the expected balance ({}). Enter a reason for the {} before closing.",
                php::number_format(counted, 2),
                php::number_format(expected, 2),
                if variance > 0.0 { "overage" } else { "shortage" }
            )
        } else {
            "The counted cash does not match what the till expects. Choose a reason for the difference, then close the \
             till."
                .to_owned()
        }));
    }
    if variance != 0.0 && reason_options::is_other(reason) && note.is_none() {
        return Err(exceptions::runtime("Please describe the reason for the cash variance."));
    }

    Ok(reason_options::combine(reason, note, till_variance()))
}

/// Why an opening balance without a reason is refused. Someone who may not see the till's cash is
/// not told the amount.
fn different_opening(suggested: f64, is_steady: bool, hides_cash: bool) -> String {
    let suggested = php::number_format(suggested, 2);
    if hides_cash {
        return "Provide a reason for the different opening balance.".to_owned();
    }
    if is_steady {
        return format!(
            "This till was last opened with {suggested}. Give a reason for opening it with a different amount."
        );
    }

    format!(
        "The opening balance must match the previous closing balance ({suggested}) unless you provide a reason for the \
         difference."
    )
}

fn closing_balance(session: &PosSession) -> Option<f64> {
    session.closing_balance.clone().map(php::float)
}

fn tidy(text: Option<&str>) -> Option<&str> {
    text.map(php::trim).filter(|text| !text.is_empty())
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_POS_SESSION, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no {} status \"{code}\".", Status::CTX_POS_SESSION)))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_blank_reason_is_no_reason() {
        assert_eq!(tidy(Some("  ")), None);
        assert_eq!(tidy(Some(" short ")), Some("short"));
    }
}
