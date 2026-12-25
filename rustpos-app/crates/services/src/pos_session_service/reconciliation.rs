//! What a till's drawer should hold against what was counted: the figures of the close dialog, the
//! till history and the end-of-shift report.

use laravel::db::{self, col};
use laravel::model::Relation;
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;
use serde::Serialize;

use crate::card_machine_service::{self, SessionMachine};
use crate::cash_movement_service;
use crate::models::lookups::{CashMovementReason, PaymentMethod};
use crate::models::sales::{CashMovement, Invoice, InvoiceSettlement, PosSession, QueuedSale};
use crate::models::{CancelledCart, User};
use crate::support::{clock, lazy, php, shared};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;

/// The figures of a shift. Those that tell how much cash the drawer holds are `None` for someone
/// who may not see it (see [`crate::till_cash::redact`]).
#[derive(Clone, Debug, Serialize)]
pub struct Reconciliation {
    pub opening_balance: f64,
    pub sales_cash: Option<f64>,
    pub cash_in: Option<f64>,
    pub cash_out: Option<f64>,
    /// Paid to people who cashed in a voucher.
    pub voucher_payouts: Option<f64>,
    pub refunds: Option<f64>,
    pub expected_balance: Option<f64>,
    pub counted_balance: Option<f64>,
    pub variance: Option<f64>,
    pub movement_count: i64,
    pub cash_in_lines: Vec<CashLine>,
    pub cash_out_lines: Vec<CashLine>,
    pub total_sales: f64,
    pub total_paid: f64,
    pub total_balance: f64,
    /// Every tender but cash, the largest first.
    pub payment_methods: Vec<MethodTotal>,
    pub card_machines: Vec<SessionMachine>,
    #[serde(flatten)]
    pub vouchers: VoucherSummary,
    #[serde(flatten)]
    pub sync: SyncSummary,
    pub gross_sales: f64,
    pub item_discount: f64,
    pub overall_discount: f64,
    pub loyalty_points: f64,
    pub advance_sales: f64,
    pub cancelled_bills_count: i64,
    pub cancelled_bills_amount: f64,
    pub returned_bills_count: i64,
    pub returned_bills_amount: f64,
    /// Every sale on hold in the till's branch, not only those of this shift.
    pub onhold_bills_count: i64,
    pub onhold_bills_amount: f64,
    pub cash_bill_count: u64,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub cash_hidden: bool,
}

/// Cash put in or taken out by hand.
#[derive(Clone, Debug, Serialize)]
pub struct CashLine {
    pub amount: f64,
    pub reason: Option<String>,
    pub note: Option<String>,
    pub at: Option<String>,
    pub time: Option<String>,
    pub by: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct MethodTotal {
    pub name: String,
    pub amount: f64,
}

/// The vouchers used on a shift.
#[derive(Clone, Debug, Default, Serialize)]
pub struct VoucherSummary {
    /// Taken off one of the shift's sales, the oldest first.
    pub vouchers_applied: Vec<AppliedVoucher>,
    pub vouchers_applied_total: f64,
    /// Cashed out at the till.
    pub voucher_encashments: Vec<EncashedVoucher>,
    pub voucher_encashed_value: f64,
    pub voucher_commission: f64,
}

#[derive(Clone, Debug, Serialize)]
pub struct AppliedVoucher {
    pub code: String,
    pub r#type: Option<String>,
    pub invoice: String,
    pub amount: f64,
    pub balance_after: Option<f64>,
    pub time: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct EncashedVoucher {
    pub code: String,
    pub r#type: Option<String>,
    pub face_value: f64,
    pub commission: f64,
    /// The cash that left the drawer. `None` for someone who may not see the till's cash.
    pub payout: Option<f64>,
    pub holder: Option<String>,
    pub time: Option<String>,
}

/// The shift's sales that the server holds and has not turned into invoices.
#[derive(Clone, Debug, Default, Serialize)]
pub struct SyncSummary {
    /// Still being posted. The till can't close before they are.
    pub sync_pending: usize,
    /// Waiting for a manager. The goods are gone and their cash is in the drawer without an
    /// invoice, so the count won't match until they are resolved.
    pub sync_issues: Vec<SyncIssue>,
}

#[derive(Clone, Debug, Serialize)]
pub struct SyncIssue {
    pub id: u64,
    pub reference: String,
    pub total: f64,
    pub reason: Option<String>,
    pub message: Option<String>,
    pub time: Option<String>,
}

/// The full picture of a shift. `sync` is what the caller has just read with [`sync_summary`], if
/// it has.
pub async fn reconciliation(session: &PosSession, sync: Option<SyncSummary>) -> laravel::Result<Reconciliation> {
    let cash = cash_totals(session).await?;
    let (cash_in_lines, cash_out_lines) = manual_lines(session).await?;

    let expected = match session.expected_balance.clone() {
        Some(expected) => php::float(expected),
        None => cash_movement_service::expected_balance(session).await?,
    };
    let counted = session.closing_balance.clone().map(php::float);

    let invoices = invoice_totals(session).await?;
    let items = item_totals(session).await?;
    let (cancelled_count, cancelled_amount) = cancelled_bills(session).await?;
    let (returned_count, returned_amount) = returned_bills(session).await?;
    let (onhold_count, onhold_amount) = bills_on_hold(session).await?;

    Ok(Reconciliation {
        opening_balance: php::float(session.opening_balance.clone()),
        sales_cash: Some(money(cash.sum(CashMovement::SOURCE_SALE, None))),
        cash_in: Some(money(cash.sum(CashMovement::SOURCE_MANUAL, Some(CashMovement::IN)))),
        cash_out: Some(money(cash.sum(CashMovement::SOURCE_MANUAL, Some(CashMovement::OUT)))),
        voucher_payouts: Some(money(cash.sum(CashMovement::SOURCE_VOUCHER, Some(CashMovement::OUT)))),
        refunds: Some(money(cash.sum(CashMovement::SOURCE_REFUND, None))),
        expected_balance: Some(money(expected)),
        counted_balance: counted.map(money),
        variance: counted.map(|counted| money(counted - expected)),
        movement_count: cash.count(),
        cash_in_lines,
        cash_out_lines,
        total_sales: money(invoices.sales),
        total_paid: money(invoices.paid),
        total_balance: money(invoices.balance),
        payment_methods: other_tenders(session).await?,
        card_machines: card_machine_service::session_breakdown(session).await?,
        vouchers: voucher_summary(session).await?,
        sync: match sync {
            Some(sync) => sync,
            None => sync_summary(session).await?,
        },
        gross_sales: money(items.gross),
        item_discount: money(items.discount),
        overall_discount: money(invoices.cart_discount),
        loyalty_points: money(items.loyalty_points),
        advance_sales: money(advances(session).await?),
        cancelled_bills_count: cancelled_count,
        cancelled_bills_amount: money(cancelled_amount),
        returned_bills_count: returned_count,
        returned_bills_amount: money(returned_amount),
        onhold_bills_count: onhold_count,
        onhold_bills_amount: money(onhold_amount),
        cash_bill_count: cash_bills(session).await?,
        cash_hidden: false,
    })
}

/// Every voucher used on the shift: those taken off its sales, and those cashed out at the till.
pub async fn voucher_summary(session: &PosSession) -> laravel::Result<VoucherSummary> {
    type Applied = (
        String,
        Option<String>,
        String,
        Decimal,
        Option<Decimal>,
        Option<DateTime>,
    );
    let applied: Vec<Applied> = shared::table("voucher_redemptions as r")
        .join("invoices as i", col("i.id").eq(col("r.invoice_id")))
        .join("vouchers as v", col("v.id").eq(col("r.voucher_id")))
        .left_join("voucher_types as t", col("t.id").eq(col("v.voucher_type_id")))
        .filter(col("i.pos_session_id").eq(session.id))
        .filter(col("i.deleted_at").is_null())
        .filter(col("r.is_reversed").eq(false))
        .order_by(col("r.redeemed_at").asc())
        .order_by(col("r.id").asc())
        .select([
            db::raw!("v.code"),
            db::raw!("t.name"),
            db::raw!("i.invoice_number"),
            db::raw!("r.redeemed_amount"),
            db::raw!("r.balance_after"),
            db::raw!("r.redeemed_at"),
        ])
        .get()
        .await?;
    let vouchers_applied: Vec<AppliedVoucher> = applied
        .into_iter()
        .map(|(code, r#type, invoice, amount, balance_after, at)| AppliedVoucher {
            code,
            r#type,
            invoice,
            amount: money(php::float(amount)),
            balance_after: balance_after.map(|balance| money(php::float(balance))),
            time: at.map(time_of_day),
        })
        .collect();

    type Encashed = (
        String,
        Option<String>,
        Decimal,
        Decimal,
        Decimal,
        Option<String>,
        Option<DateTime>,
    );
    let encashed: Vec<Encashed> = shared::table("voucher_encashments as e")
        .join("vouchers as v", col("v.id").eq(col("e.voucher_id")))
        .left_join("voucher_types as t", col("t.id").eq(col("v.voucher_type_id")))
        .filter(col("e.pos_session_id").eq(session.id))
        .order_by(col("e.encashed_at").asc())
        .order_by(col("e.id").asc())
        .select([
            db::raw!("v.code"),
            db::raw!("t.name"),
            db::raw!("e.face_value"),
            db::raw!("e.commission_amount"),
            db::raw!("e.payout_amount"),
            db::raw!("e.holder_name"),
            db::raw!("e.encashed_at"),
        ])
        .get()
        .await?;
    let voucher_encashments: Vec<EncashedVoucher> = encashed
        .into_iter()
        .map(
            |(code, r#type, value, commission, payout, holder, at)| EncashedVoucher {
                code,
                r#type,
                face_value: money(php::float(value)),
                commission: money(php::float(commission)),
                payout: Some(money(php::float(payout))),
                holder,
                time: at.map(time_of_day),
            },
        )
        .collect();

    Ok(VoucherSummary {
        vouchers_applied_total: money(vouchers_applied.iter().map(|voucher| voucher.amount).sum()),
        voucher_encashed_value: money(voucher_encashments.iter().map(|voucher| voucher.face_value).sum()),
        voucher_commission: money(voucher_encashments.iter().map(|voucher| voucher.commission).sum()),
        vouchers_applied,
        voucher_encashments,
    })
}

/// The shift's sales that are not invoices yet.
pub async fn sync_summary(session: &PosSession) -> laravel::Result<SyncSummary> {
    let sales: Vec<QueuedSale> = QueuedSale::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(QueuedSale::pos_session_id.eq(session.id))
    .filter(QueuedSale::status.is_in([QueuedSale::RECEIVED, QueuedSale::PROCESSING, QueuedSale::NEEDS_REVIEW]))
    .order_by(QueuedSale::sold_at.asc())
    .get()
    .await?;
    let (issues, pending): (Vec<_>, Vec<_>) = sales
        .into_iter()
        .partition(|sale| sale.status == QueuedSale::NEEDS_REVIEW);

    Ok(SyncSummary {
        sync_pending: pending.len(),
        sync_issues: issues
            .into_iter()
            .map(|sale| SyncIssue {
                id: sale.id,
                reference: sale
                    .reference
                    .filter(|reference| !php::empty(Some(reference)))
                    .unwrap_or_else(|| last(&sale.uuid, 8).to_owned()),
                total: sale.expected_total.map_or(0.0, php::float),
                reason: sale.reason_code,
                message: sale.error,
                time: Some(time_of_day(sale.sold_at)),
            })
            .collect(),
    })
}

/// The drawer's movements, summed by the database: a busy shift has thousands.
struct CashTotals(Vec<(String, String, i64, Decimal)>);

impl CashTotals {
    fn sum(&self, source: &str, r#type: Option<&str>) -> f64 {
        self.0
            .iter()
            .filter(|(from, kind, ..)| from == source && r#type.is_none_or(|r#type| kind == r#type))
            .map(|(.., total)| php::float(total.clone()))
            .sum()
    }

    fn count(&self) -> i64 {
        self.0.iter().map(|(_, _, count, _)| count).sum()
    }
}

async fn cash_totals(session: &PosSession) -> laravel::Result<CashTotals> {
    let rows = shared::table("cash_movements")
        .filter(col("pos_session_id").eq(session.id))
        .group_by(["source", "type"])
        .select([
            db::raw!("source"),
            db::raw!("type"),
            db::raw!("COUNT(*)"),
            db::raw!("SUM(amount)"),
        ])
        .get()
        .await?;

    Ok(CashTotals(rows))
}

/// The cash put in by hand, and the cash taken out, one line each.
async fn manual_lines(session: &PosSession) -> laravel::Result<(Vec<CashLine>, Vec<CashLine>)> {
    let movements: Vec<CashMovement> = CashMovement::scoped()
        .await?
        .filter(CashMovement::pos_session_id.eq(session.id))
        .filter(CashMovement::source.eq(CashMovement::SOURCE_MANUAL))
        .filter(CashMovement::r#type.is_in([CashMovement::IN, CashMovement::OUT]))
        .order_by(CashMovement::created_at.asc())
        .get()
        .await?;

    let (mut ins, mut outs) = (Vec::new(), Vec::new());
    for movement in movements {
        let reason: Option<CashMovementReason> = lazy::one(None, movement.reason_id).await?;
        let creator: Option<User> = lazy::one(None, movement.created_by).await?;
        let line = CashLine {
            amount: money(php::float(movement.amount.clone())),
            reason: reason.map(|reason| reason.name),
            note: movement.note.clone(),
            at: Some(clock::iso8601(movement.created_at)),
            time: Some(time_of_day(movement.created_at)),
            by: creator.map(|user| user.name),
        };
        if movement.r#type == CashMovement::IN {
            ins.push(line);
        } else {
            outs.push(line);
        }
    }

    Ok((ins, outs))
}

#[derive(Default)]
struct InvoiceTotals {
    sales: f64,
    paid: f64,
    balance: f64,
    cart_discount: f64,
}

async fn invoice_totals(session: &PosSession) -> laravel::Result<InvoiceTotals> {
    let totals: Option<(Decimal, Decimal, Decimal, Decimal)> = Invoice::scoped()
        .await?
        .filter(Invoice::pos_session_id.eq(session.id))
        .select_column(db::raw!("COALESCE(SUM(net_total), 0)"))
        .add_select([
            db::raw!("COALESCE(SUM(paid_amount), 0)"),
            db::raw!("COALESCE(SUM(balance), 0)"),
            db::raw!("COALESCE(SUM(cart_discount_amount), 0)"),
        ])
        .first()
        .await?;

    Ok(
        totals.map_or_else(InvoiceTotals::default, |(sales, paid, balance, cart_discount)| {
            InvoiceTotals {
                sales: php::float(sales),
                paid: php::float(paid),
                balance: php::float(balance),
                cart_discount: php::float(cart_discount),
            }
        }),
    )
}

#[derive(Default)]
struct ItemTotals {
    gross: f64,
    discount: f64,
    loyalty_points: f64,
}

async fn item_totals(session: &PosSession) -> laravel::Result<ItemTotals> {
    let totals: Option<(Decimal, Decimal, Decimal)> = shared::table("invoice_items as ii")
        .join("invoices as i", col("i.id").eq(col("ii.invoice_id")))
        .filter(col("i.pos_session_id").eq(session.id))
        .filter(col("i.deleted_at").is_null())
        .select([
            db::raw!("COALESCE(SUM(ii.gross_total), 0)"),
            db::raw!("COALESCE(SUM(ii.discount_amount), 0)"),
            db::raw!("COALESCE(SUM(ii.loyalty_points), 0)"),
        ])
        .first()
        .await?;

    Ok(
        totals.map_or_else(ItemTotals::default, |(gross, discount, points)| ItemTotals {
            gross: php::float(gross),
            discount: php::float(discount),
            loyalty_points: php::float(points),
        }),
    )
}

/// The advances on orders whose cash went into this drawer.
async fn advances(session: &PosSession) -> laravel::Result<f64> {
    let in_this_drawer = shared::table("cash_movements as cm")
        .select([db::raw!("1")])
        .filter(col("cm.id").eq(col("sop.cash_movement_id")))
        .filter(col("cm.pos_session_id").eq(session.id));
    let total: Option<Decimal> = shared::table("sales_order_payments as sop")
        .join("sales_orders as so", col("so.id").eq(col("sop.sales_order_id")))
        .filter(col("sop.cash_movement_id").is_not_null())
        .filter(db::exists(in_this_drawer))
        .sum(col("sop.amount"))
        .await?;

    Ok(total.map_or(0.0, php::float))
}

/// The carts that were cancelled at the till.
async fn cancelled_bills(session: &PosSession) -> laravel::Result<(i64, f64)> {
    let totals: Option<(i64, Decimal)> = CancelledCart::scoped()
        .await?
        .filter(CancelledCart::pos_session_id.eq(session.id))
        .select_column(db::raw!("COUNT(*)"))
        .add_select([db::raw!("COALESCE(SUM(total_amount), 0)")])
        .first()
        .await?;

    Ok(counted(totals))
}

/// The returns that were settled on one of the shift's sales.
async fn returned_bills(session: &PosSession) -> laravel::Result<(i64, f64)> {
    let totals: Option<(i64, Decimal)> = shared::table("returns as r")
        .join("invoices as i", col("i.id").eq(col("r.exchange_invoice_id")))
        .filter(col("i.pos_session_id").eq(session.id))
        .filter(col("i.deleted_at").is_null())
        .select([db::raw!("COUNT(*)"), db::raw!("COALESCE(SUM(r.total), 0)")])
        .first()
        .await?;

    Ok(counted(totals))
}

async fn bills_on_hold(session: &PosSession) -> laravel::Result<(i64, f64)> {
    let branch = match session.till_of().await?.and_then(|till| till.branch_id) {
        Some(branch_id) => col("hs.branch_id").eq(branch_id),
        None => col("hs.branch_id").is_null(),
    };
    let totals: Option<(i64, Decimal)> = shared::table("held_sales as hs")
        .filter(branch)
        .filter(col("hs.status").eq("held"))
        .select([
            db::raw!("COUNT(*)"),
            db::raw!(
                "COALESCE(SUM((SELECT COALESCE(SUM(hsi.quantity * hsi.unit_price), 0) FROM held_sale_items hsi WHERE \
                 hsi.held_sale_id = hs.id)), 0)"
            ),
        ])
        .first()
        .await?;

    Ok(counted(totals))
}

/// The number of the shift's invoices that were paid with cash, if only in part.
async fn cash_bills(session: &PosSession) -> laravel::Result<u64> {
    let paid_in_cash = InvoiceSettlement::visible().await?
        & InvoiceSettlement::payment_method
            .exists_where(PaymentMethod::visible().await? & PaymentMethod::code.eq(PaymentMethod::CASH));

    Invoice::scoped()
        .await?
        .filter(Invoice::pos_session_id.eq(session.id))
        .filter(Invoice::settlements.exists_where(paid_in_cash))
        .count()
        .await
}

/// The shift's takings in every tender but cash, which the drawer's movements tell.
async fn other_tenders(session: &PosSession) -> laravel::Result<Vec<MethodTotal>> {
    let not_cash = PaymentMethod::visible().await? & PaymentMethod::code.ne(PaymentMethod::CASH);
    let totals: Vec<(u64, Decimal)> = InvoiceSettlement::scoped()
        .await?
        .filter(InvoiceSettlement::pos_session_id.eq(session.id))
        .filter(InvoiceSettlement::payment_method.exists_where(not_cash))
        .group_by(["payment_method_id"])
        .select_column(InvoiceSettlement::payment_method_id)
        .add_select([db::raw!("SUM(amount)")])
        .get()
        .await?;
    let methods: Vec<PaymentMethod> = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::id.is_in(totals.iter().map(|(id, _)| *id)))
        .get()
        .await?;

    let mut tenders: Vec<MethodTotal> = totals
        .into_iter()
        .map(|(id, total)| MethodTotal {
            name: methods
                .iter()
                .find(|method| method.id == id)
                .map_or_else(|| "Unknown".to_owned(), |method| method.name.clone()),
            amount: php::float(total),
        })
        .collect();
    tenders.sort_by(|a, b| b.amount.total_cmp(&a.amount));

    Ok(tenders)
}

fn counted(totals: Option<(i64, Decimal)>) -> (i64, f64) {
    totals.map_or((0, 0.0), |(count, amount)| (count, php::float(amount)))
}

fn money(amount: f64) -> f64 {
    php::round(amount, 2)
}

fn time_of_day(at: DateTime) -> String {
    at.strftime("%H:%M").to_string()
}

/// `substr($text, -$length)`.
fn last(text: &str, length: usize) -> &str {
    let from = text
        .char_indices()
        .rev()
        .nth(length.saturating_sub(1))
        .map_or(0, |(at, _)| at);

    &text[from..]
}
