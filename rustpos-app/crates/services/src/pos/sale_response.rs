//! `App\Services\Pos\PosSaleResponse`: what the terminal is told the moment a sale is booked: the
//! invoice number, the rendered receipt, the loyalty points and the drawer's figures.
//!
//! The page that answers a waiting cashier and the endpoint that takes a sale from the background
//! both use it, so they never tell the terminal different things about one invoice.

use laravel::numeric::Decimal;
use serde::Serialize;

use crate::documents::invoice_print::InvoicePrint;
use crate::models::loyalty::{CustomerLoyaltyBalance, LoyaltyPointTransaction};
use crate::models::sales::{Invoice, PosSession};
use crate::pos_session_service::Reconciliation;
use crate::support::php;
use crate::tenancy::{Scoped, context};
use crate::{loyalty_service, pos_settings, till_cash};

const THERMAL: &str = "thermal80";

#[derive(Debug, Serialize)]
pub struct SaleResponse {
    pub ok: bool,
    pub invoice_id: u64,
    pub invoice_number: String,
    pub message: String,
    pub receipt: Receipt,
    pub loyalty: Option<LoyaltySummary>,
    pub reconciliation: Option<Reconciliation>,
}

#[derive(Debug, Serialize)]
pub struct Receipt {
    pub invoice_id: u64,
    pub invoice_number: String,
    pub can_print: bool,
    pub paper: &'static str,
    /// Empty without the permission to print.
    pub html: String,
}

/// What the customer's display says when the sale closes: "You earned 124 points, balance 1,364".
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct LoyaltySummary {
    pub earned: f64,
    pub balance: f64,
}

/// Everything that the terminal needs after a sale, in the request that made it.
pub async fn of(invoice: &Invoice, session: Option<&PosSession>) -> laravel::Result<SaleResponse> {
    let can_print = can_print_at_till().await?;
    let html = if can_print {
        receipt_html(invoice.id, THERMAL).await?
    } else {
        String::new()
    };
    // Read again: the sale just wrote its cash movement.
    let reconciliation = match session {
        Some(session) if till_cash::visible_to(None).await? => {
            let mut session = session.clone();
            session.refresh().await?;
            till_cash::reconciliation_for(&session, None, false).await?
        }
        _ => None,
    };

    Ok(SaleResponse {
        ok: true,
        invoice_id: invoice.id,
        invoice_number: invoice.invoice_number.clone(),
        message: format!("Sale {} completed.", invoice.invoice_number),
        receipt: Receipt {
            invoice_id: invoice.id,
            invoice_number: invoice.invoice_number.clone(),
            can_print,
            paper: THERMAL,
            html,
        },
        loyalty: loyalty_summary(invoice).await?,
        reconciliation,
    })
}

/// `InvoiceResource::canPrintAtTill()`: whoever works at the till prints the receipt of any sale
/// of its branch.
pub async fn can_print_at_till() -> laravel::Result<bool> {
    match context::current().user() {
        Some(user) => user.has_permission_to("pos.access").await,
        None => Ok(false),
    }
}

/// One sale on one paper size. It checks the permission itself, so no caller can forget to.
pub async fn receipt_html(invoice_id: u64, paper: &str) -> laravel::Result<String> {
    let invoice = Invoice::scoped().await?.find_or_fail(invoice_id).await?;
    if !can_print_at_till().await? {
        return Err(laravel::abort(403));
    }

    Box::pin(InvoicePrint::of(&invoice)).await?.html(paper)
}

/// The points that this sale moved, read from the ledger that it just wrote. `None` for a walk-in,
/// and when loyalty is switched off.
pub async fn loyalty_summary(invoice: &Invoice) -> laravel::Result<Option<LoyaltySummary>> {
    let Some(customer_id) = invoice.customer_id.filter(|id| *id != 0) else {
        return Ok(None);
    };
    if !pos_settings::loyalty_enabled().await? {
        return Ok(None);
    }
    let Some(program) = loyalty_service::active_program().await? else {
        return Ok(None);
    };

    // Earned points are positive in the ledger, redeemed ones negative.
    let earned = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::invoice_id.eq(invoice.id))
        .filter(LoyaltyPointTransaction::points.gt(Decimal::from(0)))
        .sum(LoyaltyPointTransaction::points)
        .await?;
    let balance = CustomerLoyaltyBalance::scoped()
        .await?
        .filter(CustomerLoyaltyBalance::customer_id.eq(customer_id))
        .filter(CustomerLoyaltyBalance::program_id.eq(program.id))
        .first()
        .await?
        .map_or(0.0, |balance| php::float(balance.points_balance));

    Ok(Some(LoyaltySummary {
        earned: php::round(earned.map_or(0.0, php::float), 2),
        balance: php::round(balance, 2),
    }))
}
