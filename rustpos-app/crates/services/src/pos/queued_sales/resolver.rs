//! `App\Services\Pos\QueuedSaleResolver`: what a manager can do with a till sale that the server
//! refused.
//!
//! - [`retry`] tries it again as it is, after the cause was fixed elsewhere.
//! - [`resolve`] posts it with the manager's fixes. The customer left with the goods and a receipt,
//!   so the fixes adapt the books to the sale, never the sale to the books: they pick the lot that
//!   it really came from, add the stock that was missing, and honour the total that was paid.
//! - [`void`] cancels it with a reason, when it shouldn't exist.
//!
//! The audit log names the manager each time. The invoice itself is the cashier's, so that stock
//! and cash movements say what happened at the till.

use std::collections::BTreeMap;

use laravel::db::{col, values};
use laravel::model::update;
use serde_json::{Map, Value, json};

use super::diagnoser::{self, Diagnosis, Kind, Line};
use super::{acting_as, cashier_of, context_of, in_state, name_of, requeue, session_of, unique};
use crate::models::User;
use crate::models::catalog::Product;
use crate::models::inventory::{StockAdjustment, StockBatch};
use crate::models::lookups::AdjustmentReason;
use crate::models::sales::{Invoice, QueuedSale};
use crate::new_lot_adjustment::{self, NewLotData};
use crate::pos::{CheckoutRejected, ResolutionOverrides, checkout};
use crate::stock_adjustment_service::{self, Correction};
use crate::support::json::{self as php_json, PhpJson, truthy};
use crate::support::{clock, exceptions, mixed, php, serial_input, shared};
use crate::tenancy::{Scoped, context, stamps};
use crate::{audit_log, negative_stock_lots};

pub async fn retry(sale: &mut QueuedSale, manager: &User) -> laravel::Result<()> {
    authorize(manager, "resolve").await?;
    assert_waiting(sale)?;

    let description = format!("{} retried till sale {}.", manager.name, name_of(sale));
    audit_log::record_with(
        "queued_sale.retried",
        &*sale,
        json!([]),
        Some(manager.id),
        Some(&description),
    )
    .await?;

    requeue(sale).await
}

/// Posts the sale with the manager's `choices`, which are the fields of the resolve form:
///
/// - `lots`, `serials` and `new_lot_expiry_dates`, by the line's place in the cart
/// - `fix_stock`, `honour_receipt_total`, `skip_discount_permissions`, `drop_vouchers`,
///   `drop_points`, `leave_balance_on_account` and `allow_over_credit_limit`
/// - `employee_ids`, in place of the sale's own
/// - `note`, why the sale is posted this way
///
/// When the sale still can't be posted, nothing changes, and it fails with [`CheckoutRejected`].
pub async fn resolve(sale: &mut QueuedSale, manager: &User, choices: &Value) -> laravel::Result<Invoice> {
    authorize(manager, "resolve").await?;

    post(sale, Some(manager), choices).await
}

/// Posts the sale as the system, with no manager asked. `choices` may also have a
/// `honour_gap_limit`.
pub async fn resolve_automatically(sale: &mut QueuedSale, choices: &Value) -> laravel::Result<Invoice> {
    post(sale, None, choices).await
}

pub async fn void(sale: &mut QueuedSale, manager: &User, reason: &str) -> laravel::Result<()> {
    authorize(manager, "void").await?;
    assert_waiting(sale)?;

    let reason = php::trim(reason);
    if reason.chars().count() < 3 {
        return refuse(CheckoutRejected::VALIDATION, "Say why the sale is being cancelled.");
    }

    update!(sale {
        status: QueuedSale::VOIDED,
        void_reason: Some(reason.to_owned()),
        resolved_by: Some(manager.id),
        resolved_at: Some(clock::now()),
    })
    .await?;

    let context = json!({ "reference": sale.reference, "reason": reason });
    let description = format!(
        "{} cancelled till sale {}. Reason: {reason}",
        manager.name,
        name_of(sale)
    );
    audit_log::record_with(
        "queued_sale.voided",
        &*sale,
        context,
        Some(manager.id),
        Some(&description),
    )
    .await?;

    Ok(())
}

async fn post(sale: &mut QueuedSale, manager: Option<&User>, choices: &Value) -> laravel::Result<Invoice> {
    assert_waiting(sale)?;

    let note = mixed::text(&choices["note"]);
    let note = php::trim(&note);
    if note.chars().count() < 3 {
        return refuse(
            CheckoutRejected::VALIDATION,
            "Say why the sale is being posted this way.",
        );
    }
    let Some(cashier) = cashier_of(sale).await? else {
        return refuse(
            CheckoutRejected::PERMISSION,
            "The cashier who rang up this sale no longer exists, so it cannot be posted as them. Void it instead.",
        );
    };

    claim(sale).await?;
    let posted = shared::transaction(async |_| post_claimed(sale, manager, &cashier, choices, note).await).await;
    if let Err(error) = &posted {
        release(sale, &error.to_string()).await?;
    }

    posted
}

async fn post_claimed(
    sale: &mut QueuedSale,
    manager: Option<&User>,
    cashier: &User,
    choices: &Value,
    note: &str,
) -> laravel::Result<Invoice> {
    // The stock correction, like the sale, happens at the sale's branch.
    context::current().set_branch(sale.branch_id.unwrap_or_default());

    let diagnosis = diagnoser::diagnose(sale).await?;
    let lots = chosen_lots(&choices["lots"], &diagnosis);
    let adjustments = if truthy(&choices["fix_stock"]) {
        fix_stock(sale, &diagnosis, &lots, &by_line(&choices["new_lot_expiry_dates"])).await?
    } else {
        Vec::new()
    };

    let session = session_of(sale).await?;
    let is_open = match &session {
        Some(session) => session.is_cashier_open().await?,
        None => false,
    };
    let is_on = |choice: &str| truthy(&choices[choice]);
    let overrides = ResolutionOverrides {
        allow_any_lot: true,
        lot_by_line: lots,
        serials_by_line: chosen_serials(&choices["serials"]),
        honour_receipt_total: choices["honour_receipt_total"].is_null() || is_on("honour_receipt_total"),
        skip_discount_permissions: is_on("skip_discount_permissions"),
        detach_from_shift: !is_open,
        drop_vouchers: is_on("drop_vouchers"),
        drop_points: is_on("drop_points"),
        leave_balance_on_account: is_on("leave_balance_on_account"),
        allow_over_credit_limit: is_on("allow_over_credit_limit"),
        honour_gap_limit: Some(&choices["honour_gap_limit"])
            .filter(|limit| !limit.is_null())
            .map(mixed::float),
    };

    let mut payload = sale.payload.0.clone();
    if let Some(employees) = choices.get("employee_ids") {
        payload["employee_ids"] = employees.clone();
    }
    let ctx = context_of(sale, cashier, session, Some(overrides.clone()));
    let invoice = Box::pin(acting_as(cashier, checkout(&payload, &ctx))).await?;

    let problems = unique(
        diagnosis
            .line_codes()
            .chain(diagnosis.sale_issues.iter().map(|issue| issue.code)),
    );
    let employees = Some(&payload["employee_ids"]).filter(|employees| !employees.is_null());
    let resolution = json!({
        "automatic": manager.is_none(),
        "note": note,
        "employee_ids": employees.cloned().unwrap_or_else(|| json!([])),
        "overrides": overrides.to_json(),
        "stock_adjustments": adjustments,
        "problems": problems,
    });
    update!(sale {
        status: QueuedSale::RESOLVED,
        invoice_id: Some(invoice.id),
        resolved_by: manager.map(|manager| manager.id),
        resolved_at: Some(clock::now()),
        error: None,
        resolution: Some(PhpJson(resolution)),
    })
    .await?;

    let context = json!({
        "queued_sale_id": sale.id,
        "reference": sale.reference,
        "note": note,
        "stock_adjustments": adjustments,
        "overrides": overrides.to_json(),
    });
    let (action, who, how) = match manager {
        Some(manager) => ("queued_sale.resolved", manager.name.as_str(), ""),
        None => ("queued_sale.auto_resolved", "The system", " automatically"),
    };
    let description = format!(
        "{who} posted till sale {} as {}{how}. Reason: {note}",
        name_of(sale),
        invoice.invoice_number
    );
    let actor = manager.map(|manager| manager.id);
    audit_log::record_with(action, &invoice, context, actor, Some(&description)).await?;

    Ok(invoice)
}

/// Adds the stock that the books were missing to the lots that the sale is posted from, as audited
/// adjustments. The goods left the shop, so the count was wrong. Stock never goes below zero.
async fn fix_stock(
    sale: &QueuedSale,
    diagnosis: &Diagnosis,
    lots: &BTreeMap<usize, u64>,
    new_lot_expiry_dates: &BTreeMap<usize, &Value>,
) -> laravel::Result<Vec<Value>> {
    let branch_id = sale.branch_id.unwrap_or_default();
    let Some(reason_id) = reason_id().await? else {
        return refuse(
            CheckoutRejected::OTHER,
            "No stock adjustment reason is set up, so the missing stock cannot be added.",
        );
    };
    let note = format!("Offline sale sync correction — {}", name_of(sale));

    let mut done = Vec::new();
    for line in &diagnosis.lines {
        if line.shortfall <= 0.0001 || line.kind != Kind::Product {
            continue;
        }
        let picked = lots.get(&line.index).copied();
        let expiry_date = new_lot_expiry_dates.get(&line.index).filter(|date| !mixed::blank(date));

        let mut adjustment = None;
        // The manager gave the expiry date of a new lot, and there is no active one to add to.
        if let Some(expiry_date) = expiry_date
            && active_lot(line, picked, branch_id).await?.is_none()
        {
            adjustment = new_lot(line, branch_id, expiry_date, reason_id, &note).await?;
        }
        let adjustment = match adjustment {
            Some(adjustment) => adjustment,
            None => top_up(line, picked, branch_id, reason_id, &note).await?,
        };

        done.push(json!({
            "line": line.index,
            "product_id": line.product_id,
            "lot_id": adjustment.stock_batch_id,
            "added": php::round(line.shortfall, 4),
            "adjustment_id": adjustment.id,
        }));
    }

    Ok(done)
}

async fn reason_id() -> laravel::Result<Option<u64>> {
    let count_error = AdjustmentReason::scoped()
        .await?
        .filter(AdjustmentReason::code.eq(AdjustmentReason::COUNT_ERROR))
        .value(AdjustmentReason::id)
        .await?;
    if count_error.is_some() {
        return Ok(count_error);
    }

    AdjustmentReason::scoped()
        .await?
        .filter(AdjustmentReason::is_active.eq(true))
        .order_by(AdjustmentReason::sort_order)
        .value(AdjustmentReason::id)
        .await
}

/// Puts what is missing in a new lot, if the product takes one and the sale has a price for it.
async fn new_lot(
    line: &Line,
    branch_id: u64,
    expiry_date: &Value,
    reason_id: u64,
    note: &str,
) -> laravel::Result<Option<StockAdjustment>> {
    let product_id = mixed::id(&line.product_id).unwrap_or_default();
    let product = Product::scoped().await?.find_or_fail(product_id).await?;
    if line.quoted_price <= 0.0 || !new_lot_adjustment::allowed_for(Some(&product)).await? {
        return Ok(None);
    }

    let lot = NewLotData {
        quantity: json!(line.shortfall),
        sale_price: json!(line.quoted_price),
        expiry_date: expiry_date.clone(),
        adjustment_reason_id: json!(reason_id),
        note: json!(note),
        ..NewLotData::default()
    };

    new_lot_adjustment::add(&product, branch_id, &lot).await.map(Some)
}

async fn top_up(
    line: &Line,
    picked: Option<u64>,
    branch_id: u64,
    reason_id: u64,
    note: &str,
) -> laravel::Result<StockAdjustment> {
    let lot = lot_to_top_up(line, picked, branch_id).await?;

    stock_adjustment_service::apply(&Correction {
        branch_id,
        product_id: mixed::id(&line.product_id).unwrap_or_default(),
        unit_id: None,
        stock_batch_id: Some(lot.id),
        new_stock: php::round(php::float(lot.available_quantity) + line.shortfall, 4),
        adjustment_reason_id: Some(reason_id),
        note: Some(note.to_owned()),
    })
    .await
}

/// The lot that missing stock is added to: the active one, or else an empty lot that is opened for
/// a product that never came to this branch.
///
/// A product whose lots are all switched off or expired gets neither. Reviving a parked lot, or
/// opening another beside it, isn't for this to decide.
async fn lot_to_top_up(line: &Line, picked: Option<u64>, branch_id: u64) -> laravel::Result<StockBatch> {
    if let Some(lot) = active_lot(line, picked, branch_id).await? {
        return Ok(lot);
    }

    let product_id = mixed::id(&line.product_id).unwrap_or_default();
    let price = Some(line.quoted_price).filter(|price| *price > 0.0);
    let name = &line.name;
    match negative_stock_lots::lot_for(product_id, branch_id, true, price).await? {
        Some(lot) if lot.is_active().await? => Ok(lot),
        Some(_) => refuse(
            CheckoutRejected::STOCK,
            format!(
                "{name} only has lots that are switched off or expired at this branch, so there is no lot to add the missing stock to. Receive it on a GRN, or switch a lot back on, first."
            ),
        ),
        None => refuse(
            CheckoutRejected::STOCK,
            format!(
                "{name} has no active lot at this branch to add the missing stock to, and no selling price to open one at. Receive it on a GRN first."
            ),
        ),
    }
}

/// The active lot that the manager picked, or that the sale was rung up from, or the newest here.
async fn active_lot(line: &Line, picked: Option<u64>, branch_id: u64) -> laravel::Result<Option<StockBatch>> {
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::active().await?)
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::product_id.eq(mixed::id(&line.product_id).unwrap_or_default()));

    for id in [picked, line.chosen_lot_id].into_iter().flatten().filter(|id| *id != 0) {
        if let Some(lot) = lots.clone().find(id).await? {
            return Ok(Some(lot));
        }
    }

    lots.order_by(StockBatch::id.desc()).first().await
}

/// The lots that the manager picked, for the product lines of the sale.
fn chosen_lots(picked: &Value, diagnosis: &Diagnosis) -> BTreeMap<usize, u64> {
    let is_product = |index: usize| {
        diagnosis
            .lines
            .get(index)
            .is_some_and(|line| line.kind == Kind::Product)
    };

    by_line(picked)
        .into_iter()
        .filter(|(index, lot)| !mixed::blank(lot) && is_product(*index))
        .map(|(index, lot)| (index, mixed::id(lot).unwrap_or_default()))
        .collect()
}

fn chosen_serials(picked: &Value) -> BTreeMap<usize, Vec<u64>> {
    let ids = |serials: &Value| -> Vec<u64> {
        let serials = php_json::values(serials).unwrap_or_default();

        serials
            .into_iter()
            .filter_map(|id| u64::try_from(serial_input::int(id)).ok())
            .collect()
    };

    by_line(picked)
        .into_iter()
        .map(|(index, serials)| (index, ids(serials)))
        .filter(|(_, serials)| !serials.is_empty())
        .collect()
}

/// A PHP array whose keys are places in the cart. JSON has a list for one that starts at 0.
fn by_line(value: &Value) -> BTreeMap<usize, &Value> {
    match value {
        Value::Array(items) => items.iter().enumerate().collect(),
        Value::Object(items) => keyed(items),
        _ => BTreeMap::new(),
    }
}

fn keyed(items: &Map<String, Value>) -> BTreeMap<usize, &Value> {
    items
        .iter()
        .filter_map(|(index, item)| Some((index.parse().ok()?, item)))
        .collect()
}

fn refuse<T>(reason: &'static str, message: impl Into<String>) -> laravel::Result<T> {
    Err(CheckoutRejected::because(reason, message).into())
}

async fn authorize(manager: &User, action: &str) -> laravel::Result<()> {
    if manager.has_permission_to(&format!("pos_sync_issues.{action}")).await? {
        return Ok(());
    }

    refuse(CheckoutRejected::PERMISSION, "You do not have permission to do that.")
}

fn assert_waiting(sale: &QueuedSale) -> laravel::Result<()> {
    if sale.status == QueuedSale::NEEDS_REVIEW {
        return Ok(());
    }

    Err(exceptions::runtime(format!(
        "This sale is not waiting for review (it is {}).",
        sale.status.replace('_', " ")
    )))
}

/// Takes the sale, so that a second manager gets a clear message. The sale's id already keeps it
/// from being posted twice.
async fn claim(sale: &QueuedSale) -> laravel::Result<()> {
    let taken = in_state(QueuedSale::NEEDS_REVIEW)
        .filter(col("id").eq(sale.id))
        .update(stamps::touch(values! { "status": QueuedSale::PROCESSING }))
        .await?;
    if taken != 1 {
        return Err(exceptions::runtime("Someone else is already resolving this sale."));
    }

    Ok(())
}

/// Puts the sale back after a failed attempt, with what stopped it this time.
async fn release(sale: &QueuedSale, message: &str) -> laravel::Result<()> {
    in_state(QueuedSale::PROCESSING)
        .filter(col("id").eq(sale.id))
        .update(stamps::touch(values! {
            "status": QueuedSale::NEEDS_REVIEW,
            "error": message,
        }))
        .await?;

    Ok(())
}
