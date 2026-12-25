//! `App\Services\Pos\QueuedSaleAutoResolver`: posts the sales that the server refused only because
//! its books were behind what happened at the till, without asking a manager.
//!
//! The customer left with the goods and a receipt, so there is nothing to decide when:
//!
//! - stock is short, or the branch has no lot: the missing quantity is added as an audited stock
//!   adjustment, and the sale posts
//! - the lot is gone: the sale takes from the next one
//! - a price moved since the till loaded: the invoice comes to what the customer paid, within
//!   [`PRICE_GAP_LIMIT`]
//!
//! Whatever is a decision about money or trust waits for a manager: a discount beyond the
//! cashier's limit, a voucher, points or credit that no longer hold, a credit limit, a serial that
//! is gone, a product, cashier or payment method that is switched off, a closed shift.
//!
//! The server pricing a sale again is the one check that keeps a till, or someone with a browser's
//! developer tools, from posting any total they like. So a receipt that is far below the system's
//! total goes to a manager. One above it costs the business nothing and always stands.

use laravel::config::Section;
use serde_json::{Map, Value, json};

use super::diagnoser::{self, Diagnosis, Kind};
use super::resolver;
use crate::models::sales::QueuedSale;
use crate::pos::CheckoutRejected;
use crate::tenancy::context;

/// `config/pos.php`.
#[derive(Clone, Debug, Section)]
pub struct PosConfig {
    /// `false` sends every refused sale to the managers.
    #[env("POS_AUTO_RESOLVE_SYNC_ISSUES", default = true)]
    pub auto_resolve_sync_issues: bool,
}

/// How far a receipt may be below the system's total and still stand, as a part of it.
pub const PRICE_GAP_LIMIT: f64 = 0.10;

/// The refusals that may be fixed here.
const FIXABLE_REASONS: [&str; 3] = [
    CheckoutRejected::STOCK,
    CheckoutRejected::LOT,
    CheckoutRejected::PRICE_CHANGED,
];

/// Tries every sale of a till shift that waits for a manager. Returns how many were posted.
pub async fn settle_session(session_id: u64) -> laravel::Result<usize> {
    let waiting = QueuedSale::everywhere()
        .await?
        .filter(QueuedSale::pos_session_id.eq(session_id))
        .filter(QueuedSale::status.eq(QueuedSale::NEEDS_REVIEW))
        .order_by(QueuedSale::sold_at)
        .get()
        .await?;

    let mut posted = 0;
    for mut sale in waiting {
        posted += usize::from(attempt(&mut sale).await);
    }

    Ok(posted)
}

/// Posts one waiting sale, if its trouble is of the kind that is fixed here. Returns whether it
/// did. It never fails: a sale that can't be posted stays as it was, for a manager.
pub async fn attempt(sale: &mut QueuedSale) -> bool {
    let is_fixable = laravel::config().section::<PosConfig>().auto_resolve_sync_issues
        && sale.status == QueuedSale::NEEDS_REVIEW
        && sale
            .reason_code
            .as_deref()
            .is_some_and(|reason| FIXABLE_REASONS.contains(&reason));
    if !is_fixable {
        return false;
    }

    let branch_id = sale.branch_id.unwrap_or_default();
    let posted = context::current()
        .run_for_branch(branch_id, async {
            let diagnosis = diagnoser::diagnose(sale).await?;
            if !can_fix(&diagnosis) {
                return Ok(false);
            }
            resolver::resolve_automatically(sale, &choices(&diagnosis)).await?;

            Ok::<_, laravel::Error>(true)
        })
        .await;

    posted.unwrap_or_else(|error| {
        // A refusal means that it still can't be posted, for example because the price gap is too
        // big. The resolver put the sale back with the reason.
        if error.downcast_ref::<CheckoutRejected>().is_none() {
            laravel::report(error);
        }

        false
    })
}

fn can_fix(diagnosis: &Diagnosis) -> bool {
    diagnosis.sale_issues.is_empty()
        && diagnosis.lines.iter().all(|line| {
            let fixable: &[&str] = match line.kind {
                // The stock of a bundle's parts can't be topped up from here.
                Kind::Bundle => &["price_changed"],
                _ => &["stock_short", "lot_short", "lot_gone", "price_changed"],
            };

            line.issues.iter().all(|issue| fixable.contains(&issue.code))
        })
}

fn choices(diagnosis: &Diagnosis) -> Value {
    let mut lots = Map::new();
    for line in &diagnosis.lines {
        // Without any lot left, `fix_stock` opens or tops up one.
        if line.kind == Kind::Product
            && line.issues.iter().any(|issue| issue.code == "lot_gone")
            && let Some(lot_id) = line.front_lot_id
        {
            lots.insert(line.index.to_string(), json!(lot_id));
        }
    }

    json!({
        "lots": lots,
        "fix_stock": !diagnosis.shortfalls.is_empty(),
        "honour_receipt_total": true,
        "honour_gap_limit": PRICE_GAP_LIMIT,
        "note": format!(
            "Posted automatically: the server could not post this sale as the till rang it up ({}). The customer had already left with the goods, so the books were put right to match the till.",
            causes(diagnosis)
        ),
    })
}

fn causes(diagnosis: &Diagnosis) -> String {
    let label = |code: &'static str| match code {
        "stock_short" => "not enough stock on the books",
        "lot_short" => "not enough stock in the lot",
        "lot_gone" => "the lot it was sold from was no longer available",
        "price_changed" => "the price had moved since the till loaded",
        code => code,
    };
    let codes = super::unique(diagnosis.line_codes());
    if codes.is_empty() {
        return "the total the till quoted differed from the system's".into();
    }

    codes.into_iter().map(label).collect::<Vec<_>>().join(", ")
}
