//! `App\Services\PosSessionService`: a till's shifts, from the opening balance to the closing
//! count.

use crate::models::sales::PosSession;
use crate::support::exceptions;
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;

/// Locks a till session, whatever its branch, and checks that its cashier shift is still open.
pub async fn lock_cashier_open(session_id: u64) -> laravel::Result<PosSession> {
    let session = PosSession::scoped_without(Without {
        branch: true,
        ..Default::default()
    })
    .await?
    .lock_for_update()
    .find_or_fail(session_id)
    .await?;
    if !session.is_cashier_open().await? {
        return Err(exceptions::runtime(
            "The cashier shift is closed. Wait for the manager to close the till.",
        ));
    }

    Ok(session)
}
