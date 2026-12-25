//! `App\Services\Pos\QueuedSaleProcessor`: takes the sales that a terminal rang up earlier and
//! turns them into invoices, in two steps.
//!
//! 1. [`receive`] stores a sale as it was sent. From then on it can't be lost, and the terminal may
//!    forget it.
//! 2. [`process`] posts it through the same checkout that a waiting cashier uses. When the server
//!    refuses, the sale waits as `needs_review` with the reason, and a manager is told. It's never
//!    thrown away, and never retried into a second invoice.
//!
//! Neither step may run inside a transaction: the row has to survive a sale that fails to post.

use std::collections::HashSet;
use std::sync::Arc;

use laravel::db::{self, Builder, col, values};
use laravel::model::{create, update};
use laravel::time::ToSpan;
use laravel::time::civil::DateTime;
use serde_json::Value;

use super::{CheckoutContext, CheckoutRejected, ResolutionOverrides, checkout};
use crate::customer_credit_limit_service::CREDIT_LIMIT_EXCEEDED;
use crate::models::User;
use crate::models::sales::{PosSession, QueuedSale};
use crate::stock_columns::price;
use crate::stock_exceptions::InsufficientStockException;
use crate::support::json::{self as php_json, PhpJson};
use crate::support::{clock, exceptions, mixed, php, shared};
use crate::tenancy::{Scoped, context, stamps};

pub mod alert;
pub mod auto_resolver;
pub mod diagnoser;
pub mod resolver;

/// A sale that is being processed for longer than this was abandoned, and goes back in the queue.
const STALE_AFTER_SECONDS: i64 = 120;

/// After this many attempts that never finished, a sale goes to a manager.
pub const MAX_ATTEMPTS: u32 = 5;

/// A sale as the terminal sends it.
#[derive(Clone, Debug)]
pub struct Received {
    pub uuid: String,
    pub reference: Option<String>,
    pub branch_id: u64,
    pub till_id: Option<u64>,
    pub pos_session_id: Option<u64>,
    pub sold_at: DateTime,
    pub payload: Value,
    /// What the cashier saw: the receipt's totals and names.
    pub snapshot: Option<Value>,
    pub expected_total: Option<f64>,
}

/// Stores a sale. The same `uuid` again returns the row that is there.
pub async fn receive(data: Received, submitter: &User) -> laravel::Result<QueuedSale> {
    let known = async || {
        QueuedSale::scoped()
            .await?
            .filter(QueuedSale::uuid.eq(&data.uuid))
            .first()
            .await
    };
    if let Some(sale) = known().await? {
        return Ok(sale);
    }

    let created = create!(QueuedSale {
        uuid: data.uuid.clone(),
        reference: data.reference.clone(),
        branch_id: data.branch_id,
        till_id: data.till_id,
        pos_session_id: data.pos_session_id,
        user_id: submitter.id,
        sold_at: data.sold_at,
        received_at: clock::now(),
        payload: PhpJson(data.payload.clone()),
        snapshot: data.snapshot.clone().map(PhpJson),
        expected_total: data.expected_total.map(price).transpose()?,
        status: QueuedSale::RECEIVED,
    })
    .await;

    match created {
        // Two requests sent the same sale, and the other one stored it.
        Err(error) if db::is_unique_violation(&error) => known().await?.ok_or(error),
        created => created,
    }
}

/// Tries to post a received sale. It ends up `posted`, or waits for a manager with the reason.
pub async fn process(sale: &mut QueuedSale) -> laravel::Result<()> {
    let is_claimed = claim(sale).await?;
    sale.refresh().await?;
    if !is_claimed {
        return Ok(());
    }

    let cashier = cashier_of(sale).await?.filter(User::is_active);
    let Some(cashier) = cashier else {
        let message = "The cashier who rang up this sale can no longer sign in.";

        return needs_review(sale, CheckoutRejected::PERMISSION, message, None).await;
    };

    acting_as(&cashier, post(sale, &cashier)).await
}

/// Runs `work` as `user`, and then puts back who was signed in.
///
/// A queued sale is posted as the cashier who rang it up, by the scheduler or a manager, so that
/// permissions, stock movements, cash movements and the invoice say what happened at the till.
pub async fn acting_as<T>(user: &User, work: impl Future<Output = T>) -> T {
    let context = context::current();
    let previous = context.web_user();
    context.set_user(Arc::new(user.clone()));

    let result = work.await;

    match previous {
        Some(user) => context.set_user(user),
        None => context.forget_user(),
    }
    result
}

/// Puts a refused sale back in the queue, and tries it again.
pub async fn requeue(sale: &mut QueuedSale) -> laravel::Result<()> {
    update!(sale {
        status: QueuedSale::RECEIVED,
        error: None,
    })
    .await?;
    sale.refresh().await?;

    process(sale).await
}

/// Readies the sales that got stuck, because a request died between "stored" and "posted". Returns
/// how many go back in the queue.
///
/// One whose attempts keep dying goes to a manager after [`MAX_ATTEMPTS`]. `session_id` limits it
/// to one till shift, for closing a till.
pub async fn release_stale(session_id: Option<u64>) -> laravel::Result<u64> {
    let limit = clock::now().saturating_sub(STALE_AFTER_SECONDS.seconds());
    let is_stale = {
        let stale = QueuedSale::status.eq(QueuedSale::PROCESSING) & QueuedSale::updated_at.lt(limit);
        match session_id {
            Some(id) => stale & QueuedSale::pos_session_id.eq(id),
            None => stale,
        }
    };

    let given_up = QueuedSale::everywhere()
        .await?
        .filter(is_stale.clone())
        .filter(QueuedSale::attempts.ge(MAX_ATTEMPTS))
        .get()
        .await?;
    for mut sale in given_up {
        let message = format!(
            "The server failed {} times while posting this sale, so it has stopped trying. The sale is safe; try it again, or post it from here.",
            sale.attempts
        );
        needs_review(&mut sale, CheckoutRejected::OTHER, &message, Some(true)).await?;
    }

    let ids = QueuedSale::everywhere()
        .await?
        .filter(is_stale)
        .filter(QueuedSale::attempts.lt(MAX_ATTEMPTS))
        .pluck(QueuedSale::id)
        .await?;

    in_state(QueuedSale::PROCESSING)
        .filter(col("id").is_in(ids))
        .update(stamps::touch(values! { "status": QueuedSale::RECEIVED }))
        .await
}

/// Takes the sale for this request. `false` when another one has it, or it doesn't wait any more.
async fn claim(sale: &QueuedSale) -> laravel::Result<bool> {
    let taken = in_state(QueuedSale::RECEIVED)
        .filter(col("id").eq(sale.id))
        .update(stamps::touch(values! {
            "status": QueuedSale::PROCESSING,
            "attempts": db::raw!("attempts + 1"),
        }))
        .await?;

    Ok(taken == 1)
}

/// The queue's rows in a state, for a change that must not overwrite another request's. Callers
/// name the sale.
fn in_state(status: &'static str) -> Builder {
    shared::table("queued_sales").filter(col("status").eq(status))
}

async fn cashier_of(sale: &QueuedSale) -> laravel::Result<Option<User>> {
    match sale.user_id {
        Some(id) => User::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

/// The sale's till shift, at whatever branch it is.
async fn session_of(sale: &QueuedSale) -> laravel::Result<Option<PosSession>> {
    match sale.pos_session_id.filter(|id| *id != 0) {
        Some(id) => PosSession::everywhere().await?.find(id).await,
        None => Ok(None),
    }
}

async fn post(sale: &mut QueuedSale, cashier: &User) -> laravel::Result<()> {
    let context = context::current();
    let branch_id = sale.branch_id.unwrap_or_default();
    if !context.can_access_branch(branch_id).await? {
        let message = "The cashier no longer has access to the branch this sale was made at.";

        return needs_review(sale, CheckoutRejected::PERMISSION, message, None).await;
    }
    context.set_branch(branch_id);

    let session = session_of(sale).await?.filter(|session| session.branch_id == branch_id);
    let Some(session) = session else {
        let message = "The till shift this sale belongs to could not be found.";

        return needs_review(sale, CheckoutRejected::SESSION, message, None).await;
    };
    if !session.is_cashier_open().await? {
        let message =
            "The till shift was closed before this sale reached the server, so its cash is outside the counted drawer.";

        return needs_review(sale, CheckoutRejected::SESSION, message, None).await;
    }

    // The terminal only offers a cashier their own tills. A sale that names another shift is wrong,
    // since its cash would land in a drawer that isn't theirs.
    let usable = PosSession::everywhere().await?.filter(PosSession::id.eq(session.id));
    let usable = context
        .restrict_to_accessible_tills(usable, "pos_sessions.till_id")
        .await?;
    if !usable.exists().await? {
        let message = "The cashier does not have access to the till this sale was rung up on.";

        return needs_review(sale, CheckoutRejected::PERMISSION, message, None).await;
    }

    if !covers_expected_total(sale) {
        let message = "This sale was sent as fully paid, but its payments do not cover its total.";

        return needs_review(sale, CheckoutRejected::VALIDATION, message, None).await;
    }

    let ctx = context_of(sale, cashier, Some(session), None);
    match Box::pin(checkout(&sale.payload.0, &ctx)).await {
        Ok(invoice) => {
            update!(sale {
                status: QueuedSale::POSTED,
                invoice_id: Some(invoice.id),
                reason_code: None,
                error: None,
            })
            .await
        }
        Err(error) => {
            let (reason, message) = refusal_of(error);

            needs_review(sale, reason, &message, None).await
        }
    }
}

/// Why the checkout refused: the reason's code and what to tell the manager. An error that isn't
/// a refusal is reported too.
fn refusal_of(error: laravel::Error) -> (&'static str, String) {
    if let Some(rejected) = error.downcast_ref::<CheckoutRejected>() {
        return (rejected.reason, rejected.errors.join(" "));
    }
    let message = error.to_string();
    if error.downcast_ref::<InsufficientStockException>().is_some() {
        return (CheckoutRejected::STOCK, message);
    }
    if exceptions::is(&error, CREDIT_LIMIT_EXCEEDED) {
        return (CheckoutRejected::CREDIT_LIMIT, message);
    }
    laravel::report(error);

    (classify(&message), message)
}

/// The checkout of a sale that was rung up earlier: as the cashier, into its shift, under its own
/// id, at the total and balance that the receipt gave the customer.
fn context_of(
    sale: &QueuedSale,
    cashier: &User,
    session: Option<PosSession>,
    overrides: Option<ResolutionOverrides>,
) -> CheckoutContext {
    CheckoutContext {
        uuid: Some(sale.uuid.clone()),
        offline_reference: sale.reference.clone(),
        sold_at: Some(sale.sold_at),
        expected_net_total: sale.expected_total.clone().map(php::float),
        overrides,
        expected_balance: php_json::numeric(&sale.payload.0["expected_balance"]),
        ..CheckoutContext::new(cashier.clone(), sale.branch_id.unwrap_or_default(), session)
    }
}

/// Whether the payments add up to the total that the terminal quoted, to the cent per line. Only a
/// walk-in has to pay in full, since a customer may owe the rest on their account.
fn covers_expected_total(sale: &QueuedSale) -> bool {
    let payload = &sale.payload.0;
    let Some(expected) = &sale.expected_total else {
        return true;
    };
    if php_json::truthy(&payload["customer_id"]) {
        return true;
    }
    let count = |field: &str| php_json::values(&payload[field]).unwrap_or_default();
    let paid: f64 = count("payments")
        .iter()
        .map(|payment| mixed::float(&payment["amount"]))
        .sum();
    let lines = count("items").len().max(1) as f64;

    paid + 0.01 * lines >= php::float(expected.clone())
}

/// Leaves the sale for a manager, unless the books were just behind the till. `notify` says
/// whether to tell the managers. By default they're told the first time only.
async fn needs_review(
    sale: &mut QueuedSale,
    reason: &'static str,
    message: &str,
    notify: Option<bool>,
) -> laravel::Result<()> {
    update!(sale {
        status: QueuedSale::NEEDS_REVIEW,
        reason_code: Some(reason.to_owned()),
        error: Some(message.to_owned()),
    })
    .await?;

    if Box::pin(auto_resolver::attempt(sale)).await {
        return sale.refresh().await;
    }
    if notify.unwrap_or(sale.attempts <= 1) {
        alert::raise(sale).await;
    }

    Ok(())
}

/// A guess at the reason for an error that the checkout didn't give one.
fn classify(message: &str) -> &'static str {
    let message = message.to_ascii_lowercase();
    let has = |words: &[&str]| words.iter().any(|word| message.contains(word));

    if has(&["voucher"]) {
        CheckoutRejected::VOUCHER
    } else if has(&["loyalty", "points"]) {
        CheckoutRejected::LOYALTY
    } else if has(&["credit note"]) {
        CheckoutRejected::CREDIT
    } else if has(&["serial"]) {
        CheckoutRejected::SERIAL
    } else if has(&["lot", "sellable", "batch"]) {
        CheckoutRejected::LOT
    } else if has(&["stock"]) {
        CheckoutRejected::STOCK
    } else {
        CheckoutRejected::OTHER
    }
}

/// How people know a sale: the till's receipt number, or else its id.
fn name_of(sale: &QueuedSale) -> &str {
    let reference = sale.reference.as_deref();

    reference
        .filter(|reference| !php::empty(Some(reference)))
        .unwrap_or(&sale.uuid)
}

/// Each code once, where it came first.
fn unique(codes: impl Iterator<Item = &'static str>) -> Vec<&'static str> {
    let mut seen = HashSet::new();

    codes.filter(|code| seen.insert(*code)).collect()
}
