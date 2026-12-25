//! `App\Services\CashMovementService`: the cash that goes in and out of a till's drawer.
//!
//! Every movement is a row of its own. The drawer's balance always comes from those rows and the
//! opening balance, and is never kept in a column.

use laravel::db::{self, col};
use laravel::model::create;
use laravel::numeric::Decimal;
use serde_json::json;

use crate::models::lookups::CashMovementReason;
use crate::models::returns::ReturnDoc;
use crate::models::sales::{CashMovement, Invoice, PosSession, SalesOrder};
use crate::stock_columns::price;
use crate::support::{clock, exceptions, lazy, php, shared};
use crate::tenancy::{Scoped, context};
use crate::{audit_log, pos_session_service, till_cash};

/// Takes cash out of the drawer by hand. It never takes more than the drawer should hold.
pub async fn withdraw(
    session: &PosSession,
    amount: f64,
    reason_id: u64,
    note: Option<&str>,
) -> laravel::Result<CashMovement> {
    if !session.is_open().await? {
        return refuse("Cannot withdraw cash: the till session is not open.");
    }
    if amount <= 0.0 {
        return refuse("Withdrawal amount must be greater than zero.");
    }
    assert_covered(session, amount).await?;

    shared::transaction(async |_| {
        let session = pos_session_service::lock_cashier_open(session.id).await?;
        assert_covered(&session, amount).await?;

        let movement = create!(CashMovement {
            pos_session_id: session.id,
            r#type: CashMovement::OUT,
            source: CashMovement::SOURCE_MANUAL,
            amount: price(amount)?,
            reason_id,
            note: note.map(str::to_owned),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
        log(&movement, "cash_movement.withdrawn", amount).await?;

        Ok(movement)
    })
    .await
}

/// Puts cash in the drawer by hand. It needs no reason, unlike cash that leaves.
pub async fn cash_in(
    session: &PosSession,
    amount: f64,
    note: Option<&str>,
    reason_id: Option<u64>,
) -> laravel::Result<CashMovement> {
    if !session.is_open().await? {
        return refuse("Cannot add cash: the till session is not open.");
    }
    if amount <= 0.0 {
        return refuse("Cash-in amount must be greater than zero.");
    }

    shared::transaction(async |_| {
        pos_session_service::lock_cashier_open(session.id).await?;
        let movement = create!(CashMovement {
            pos_session_id: session.id,
            r#type: CashMovement::IN,
            source: CashMovement::SOURCE_MANUAL,
            amount: price(amount)?,
            reason_id,
            note: note.map(str::to_owned),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
        log(&movement, "cash_movement.cash_in", amount).await?;

        Ok(movement)
    })
    .await
}

/// Records the part of a sale that was paid in cash. Other tenders never enter the drawer.
pub async fn record_sale_cash(invoice: &Invoice, cash_amount: f64) -> laravel::Result<()> {
    let Some(pos_session_id) = invoice.pos_session_id.filter(|_| cash_amount > 0.001) else {
        return Ok(());
    };

    create!(CashMovement {
        pos_session_id,
        r#type: CashMovement::IN,
        source: CashMovement::SOURCE_SALE,
        invoice_id: invoice.id,
        amount: money(cash_amount)?,
        note: format!("Sale {}", invoice.invoice_number),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await?;

    Ok(())
}

/// Removes the cash of an invoice that is being reversed.
pub async fn remove_reversed_invoice_cash(invoice: &Invoice) -> laravel::Result<()> {
    // Old rows don't name their invoice, only its number in the note.
    let is_old = CashMovement::invoice_id.is_null()
        & CashMovement::pos_session_id.eq(invoice.pos_session_id.unwrap_or_default())
        & CashMovement::note.eq(format!("Sale {}", invoice.invoice_number));

    CashMovement::scoped()
        .await?
        .filter(CashMovement::source.eq(CashMovement::SOURCE_SALE))
        .filter(CashMovement::invoice_id.eq(invoice.id) | is_old)
        .delete()
        .await?;

    Ok(())
}

/// Records the cash of an advance on an order at the moment it's taken, because that's when it goes
/// in the drawer. The order's invoice must not record it again. It counts as a sale's cash.
pub async fn record_order_cash(
    order: &SalesOrder,
    session: &PosSession,
    cash_amount: f64,
    note: Option<&str>,
) -> laravel::Result<CashMovement> {
    if !session.is_open().await? {
        return refuse("Cannot bank cash: the till session is not open.");
    }
    if cash_amount <= 0.001 {
        return refuse("Cash amount must be greater than zero.");
    }

    create!(CashMovement {
        pos_session_id: session.id,
        r#type: CashMovement::IN,
        source: CashMovement::SOURCE_SALE,
        amount: money(cash_amount)?,
        note: note.map_or_else(|| format!("Order {} advance", order.order_number), str::to_owned),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await
}

/// Records the cash of an advance that is given back after the shift that took it has closed. It
/// leaves the drawer of the shift that is open now.
pub async fn record_order_cash_reversal(
    order: &SalesOrder,
    session: &PosSession,
    cash_amount: f64,
) -> laravel::Result<CashMovement> {
    if !session.is_open().await? {
        return refuse("Cannot return cash: the till session is not open.");
    }

    create!(CashMovement {
        pos_session_id: session.id,
        r#type: CashMovement::CASH_REFUND,
        source: CashMovement::SOURCE_REFUND,
        amount: money(cash_amount)?,
        note: format!("Order {} advance returned", order.order_number),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await
}

/// Records the cash of a refund. A return has no till session of its own, so its caller finds the
/// open one, and refuses the refund when there is none.
pub async fn record_refund_cash(return_doc: &ReturnDoc, session: &PosSession, cash_amount: f64) -> laravel::Result<()> {
    if cash_amount <= 0.001 {
        return Ok(());
    }

    create!(CashMovement {
        pos_session_id: session.id,
        r#type: CashMovement::CASH_REFUND,
        source: CashMovement::SOURCE_REFUND,
        return_id: return_doc.id,
        amount: money(cash_amount)?,
        note: format!("Return {}", return_doc.return_number),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await?;

    Ok(())
}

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

async fn assert_covered(session: &PosSession, amount: f64) -> laravel::Result<()> {
    let available = expected_balance(session).await?;
    if amount <= available {
        return Ok(());
    }
    if till_cash::visible_to(None).await? {
        return refuse(format!(
            "Cannot withdraw more than the available till balance of {}.",
            php::number_format(available, 2)
        ));
    }

    refuse("That is more than the till holds. Check the amount.")
}

async fn log(movement: &CashMovement, action: &str, amount: f64) -> laravel::Result<()> {
    let reason: Option<CashMovementReason> = lazy::one(None, movement.reason_id).await?;
    audit_log::record(
        action,
        movement,
        json!({
            "till_session_id": movement.pos_session_id,
            "amount": php::float_to_string(amount),
            "reason": reason.map(|reason| reason.name),
        }),
    )
    .await?;

    Ok(())
}

fn money(amount: f64) -> laravel::Result<Decimal> {
    price(php::round(amount, 2))
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
