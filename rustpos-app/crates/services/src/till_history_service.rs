//! `App\Services\TillHistoryService`: the story of a till shift from opening to closing, as the
//! till history screen and its printouts tell it.
//!
//! The cash figures are those of [`pos_session_service::reconciliation`], so a reprint agrees to the
//! cent with the slip printed at the counter when the till was closed. This adds what only a history
//! needs: what the shift sold across every payment method, and every movement through the drawer with
//! the balance after it.

use laravel::db::{self, col};
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;
use serde::Serialize;

use crate::models::User;
use crate::models::sales::{CashMovement, Invoice, PosSession};
use crate::pos_session_service::{self, MethodTotal, Reconciliation};
use crate::support::{clock, lazy, php, shared};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;
use crate::till_cash;

/// What the detail page and the printouts show of one shift.
#[derive(Clone, Debug, Serialize)]
pub struct Detail {
    pub reconciliation: Reconciliation,
    pub sales: SalesSummary,
    pub activity: Vec<Event>,
    pub is_open: bool,
    pub duration: String,
}

/// What a shift sold, whatever it was paid with. The reconciliation's cash sales only count what went
/// into the drawer.
#[derive(Clone, Debug, Serialize)]
pub struct SalesSummary {
    pub invoice_count: u64,
    pub total: f64,
    pub by_method: Vec<MethodTotal>,
}

/// Something that happened to the drawer.
#[derive(Clone, Debug, Serialize)]
pub struct Event {
    /// `opened`, `closed`, or the source of a cash movement.
    pub kind: String,
    #[serde(serialize_with = "at")]
    pub at: Option<DateTime>,
    pub label: &'static str,
    pub detail: Option<String>,
    pub by: Option<String>,
    pub r#in: Option<f64>,
    pub out: Option<f64>,
    /// The cash in the drawer just after it, to see where a shortage crept in.
    pub balance: Option<f64>,
}

/// Several shifts and their totals.
#[derive(Clone, Debug)]
pub struct Report {
    pub sessions: Vec<(PosSession, Detail)>,
    pub totals: Totals,
}

/// The sums over a report's shifts. The opening, expected and counted cash belong to one drawer, so
/// they aren't added up: only what flowed, and the net difference.
#[derive(Clone, Debug, Default, Serialize)]
pub struct Totals {
    pub sessions: usize,
    pub open: usize,
    pub invoice_count: u64,
    pub sales_total: f64,
    pub sales_cash: f64,
    pub refunds: f64,
    pub cash_in: f64,
    pub cash_out: f64,
    pub voucher_payouts: f64,
    pub vouchers_applied_count: usize,
    pub vouchers_applied_total: f64,
    pub variance: f64,
    pub by_method: Vec<MethodTotal>,
}

/// Everything about one shift. Refused for an account that is limited to normal invoices: the figures
/// count every sale.
pub async fn detail(session: &PosSession) -> laravel::Result<Detail> {
    if till_cash::normal_only(None).await? {
        return Err(laravel::abort(403));
    }

    Ok(Detail {
        reconciliation: Box::pin(pos_session_service::reconciliation(session, None)).await?,
        sales: sales_summary(session).await?,
        activity: activity(session).await?,
        is_open: session.is_open().await?,
        duration: duration(session),
    })
}

/// The date-range report: every shift in the order given, and the totals over them.
pub async fn report(sessions: Vec<PosSession>) -> laravel::Result<Report> {
    let mut rows = Vec::with_capacity(sessions.len());
    let mut totals = Totals::default();
    for session in sessions {
        let detail = Box::pin(detail(&session)).await?;
        totals.add(&detail);
        rows.push((session, detail));
    }
    totals.round();

    Ok(Report { sessions: rows, totals })
}

impl Totals {
    fn add(&mut self, detail: &Detail) {
        let cash = &detail.reconciliation;
        self.sessions += 1;
        self.open += usize::from(detail.is_open);
        self.invoice_count += detail.sales.invoice_count;
        self.sales_total += detail.sales.total;
        self.sales_cash += cash.sales_cash.unwrap_or_default();
        self.refunds += cash.refunds.unwrap_or_default();
        self.cash_in += cash.cash_in.unwrap_or_default();
        self.cash_out += cash.cash_out.unwrap_or_default();
        self.voucher_payouts += cash.voucher_payouts.unwrap_or_default();
        self.vouchers_applied_count += cash.vouchers.vouchers_applied.len();
        self.vouchers_applied_total += cash.vouchers.vouchers_applied_total;
        self.variance += cash.variance.unwrap_or_default();
        for method in &detail.sales.by_method {
            match self.by_method.iter_mut().find(|total| total.name == method.name) {
                Some(total) => total.amount += method.amount,
                None => self.by_method.push(method.clone()),
            }
        }
    }

    fn round(&mut self) {
        let sums = [
            &mut self.sales_total,
            &mut self.sales_cash,
            &mut self.refunds,
            &mut self.cash_in,
            &mut self.cash_out,
            &mut self.voucher_payouts,
            &mut self.vouchers_applied_total,
            &mut self.variance,
        ];
        for sum in sums
            .into_iter()
            .chain(self.by_method.iter_mut().map(|method| &mut method.amount))
        {
            *sum = php::round(*sum, 2);
        }
    }
}

/// The shift's invoices and how they were paid. Deleted invoices and payments don't count, as in the
/// invoice list.
pub async fn sales_summary(session: &PosSession) -> laravel::Result<SalesSummary> {
    // The shift already fixes the branch, which may not be the one the user works in now.
    let invoices = Invoice::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(Invoice::pos_session_id.eq(session.id));
    let total: Option<Decimal> = invoices.clone().sum(Invoice::net_total).await?;

    let by_method: Vec<(Option<String>, Decimal)> = shared::table("transaction_claims as c")
        .join("invoices as i", col("i.id").eq(col("c.invoice_id")))
        .join("transactions as t", col("t.id").eq(col("c.transaction_id")))
        .left_join("payment_methods as m", col("m.id").eq(col("t.payment_method_id")))
        .filter(col("i.pos_session_id").eq(session.id))
        .filter(col("i.deleted_at").is_null())
        .filter(col("t.deleted_at").is_null())
        .group_by(["m.id", "m.name", "m.sort_order"])
        .order_by(col("m.sort_order").asc())
        .select([db::raw!("m.name"), db::raw!("SUM(c.amount)")])
        .get()
        .await?;

    Ok(SalesSummary {
        invoice_count: invoices.count().await?,
        total: php::round(total.map_or(0.0, php::float), 2),
        by_method: by_method
            .into_iter()
            .map(|(name, amount)| MethodTotal {
                name: name.unwrap_or_else(|| "Unknown".to_owned()),
                amount: php::round(php::float(amount), 2),
            })
            .collect(),
    })
}

/// Every event in the drawer, the oldest first: the opening float, each cash movement, and the count
/// at close.
pub async fn activity(session: &PosSession) -> laravel::Result<Vec<Event>> {
    let opened_by: Option<User> = lazy::one(session.opened_by_rel.try_loaded(), session.opened_by).await?;
    let movements: Vec<CashMovement> = CashMovement::scoped()
        .await?
        .filter(CashMovement::pos_session_id.eq(session.id))
        .with((CashMovement::reason, CashMovement::creator))
        .order_by(CashMovement::created_at)
        .order_by(CashMovement::id)
        .get()
        .await?;

    let mut balance = php::float(session.opening_balance.clone());
    let mut events = Vec::with_capacity(movements.len() + 2);
    events.push(Event {
        kind: "opened".to_owned(),
        at: Some(session.opened_at),
        label: "Till opened",
        detail: Some(
            session
                .opening_note
                .clone()
                .filter(|note| !php::empty(Some(note)))
                .unwrap_or_else(|| "Opening float counted into the drawer".to_owned()),
        ),
        by: opened_by.map(|user| user.name),
        r#in: None,
        out: None,
        balance: Some(php::round(balance, 2)),
    });

    for movement in movements {
        let amount = php::float(movement.amount.clone());
        let is_in = movement.r#type == CashMovement::IN;
        balance += if is_in { amount } else { -amount };
        let amount = php::round(amount, 2);
        let reason: Option<_> = lazy::one(movement.reason.try_loaded(), movement.reason_id).await?;
        let creator: Option<User> = lazy::one(movement.creator.try_loaded(), movement.created_by).await?;

        events.push(Event {
            label: label(&movement),
            at: Some(movement.created_at),
            detail: joined([reason.map(|reason| reason.name), movement.note]),
            by: creator.map(|user| user.name),
            r#in: is_in.then_some(amount),
            out: (!is_in).then_some(amount),
            balance: Some(php::round(balance, 2)),
            kind: movement.source,
        });
    }

    if session.closed_at.is_some() && !session.is_open().await? {
        events.push(closing(session).await?);
    }

    Ok(events)
}

async fn closing(session: &PosSession) -> laravel::Result<Event> {
    let closed_by: Option<User> = lazy::one(session.closed_by_rel.try_loaded(), session.closed_by).await?;
    let counted = session.closing_balance.clone().map(php::float);
    let difference = session.variance.clone().map(php::float).map(|variance| {
        if variance.abs() > 0.001 {
            let side = if variance > 0.0 { "over by" } else { "short by" };

            format!("{side} {}", php::number_format(variance.abs(), 2))
        } else {
            "balanced".to_owned()
        }
    });

    Ok(Event {
        kind: "closed".to_owned(),
        at: session.closed_at,
        label: "Till closed",
        detail: joined([
            counted.map(|counted| format!("Counted {}", php::number_format(counted, 2))),
            difference,
            session.close_note.clone(),
        ]),
        by: closed_by.map(|user| user.name),
        r#in: None,
        out: None,
        balance: counted.map(|counted| php::round(counted, 2)),
    })
}

/// How long the till was open, like "8h 12m". One that is still open counts up to now.
pub fn duration(session: &PosSession) -> String {
    let until = session.closed_at.unwrap_or_else(clock::now);
    let minutes = (clock::timestamp(until) - clock::timestamp(session.opened_at)) / 60;

    format!("{}h {}m", minutes / 60, minutes % 60)
}

fn label(movement: &CashMovement) -> &'static str {
    match (movement.source.as_str(), movement.r#type.as_str()) {
        (CashMovement::SOURCE_SALE, _) => "Cash sale",
        (CashMovement::SOURCE_REFUND, _) => "Cash refund",
        (CashMovement::SOURCE_VOUCHER, _) => "Voucher cash-out",
        (_, CashMovement::IN) => "Cash in",
        (_, CashMovement::OUT) => "Cash out",
        _ => "Cash refund",
    }
}

/// The parts that say something, on one line.
fn joined<const N: usize>(parts: [Option<String>; N]) -> Option<String> {
    let parts: Vec<String> = parts
        .into_iter()
        .flatten()
        .filter(|part| !php::empty(Some(part)))
        .collect();

    Some(parts.join(" · ")).filter(|detail| !php::empty(Some(detail)))
}

fn at<S: serde::Serializer>(at: &Option<DateTime>, serializer: S) -> Result<S::Ok, S::Error> {
    at.map(clock::format).serialize(serializer)
}
