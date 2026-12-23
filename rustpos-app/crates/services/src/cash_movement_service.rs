//! `App\Services\CashMovementService`: the cash that goes in and out of a till's drawer.

use laravel::db::{self, col};
use laravel::numeric::Decimal;

use crate::models::sales::PosSession;
use crate::support::{php, shared};

/// The cash that should be in the drawer right now: the opening balance, and every cash movement
/// recorded in the session since.
pub async fn expected_balance(session: &PosSession) -> laravel::Result<f64> {
    let sums: Option<(Option<Decimal>, Option<Decimal>, Option<Decimal>)> = shared::table("cash_movements")
        .filter(col("pos_session_id").eq(session.id))
        .select([
            db::raw!("SUM(CASE WHEN type = 'in' THEN amount ELSE 0 END)"),
            db::raw!("SUM(CASE WHEN type = 'out' THEN amount ELSE 0 END)"),
            db::raw!("SUM(CASE WHEN type = 'cash_refund' THEN amount ELSE 0 END)"),
        ])
        .first()
        .await?;
    let float = |sum: Option<Decimal>| sum.map_or(0.0, php::float);
    let (cash_in, cash_out, refunds) = sums.unwrap_or_default();

    Ok(php::round(
        php::float(session.opening_balance.clone()) + float(cash_in) - float(cash_out) - float(refunds),
        2,
    ))
}
