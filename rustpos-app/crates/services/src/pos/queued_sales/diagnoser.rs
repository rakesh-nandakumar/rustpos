//! `App\Services\Pos\QueuedSaleDiagnoser`: compares a waiting sale with the shop as it is now, and
//! says line by line what keeps it from being posted and what a manager could change.
//!
//! It only reads. It asks the database about lots, stock, serials, the shift and the cashier,
//! rather than reading the error that the sale was refused with, so the manager's screen offers
//! exactly the fixes that apply.

use std::cmp::Reverse;
use std::collections::BTreeMap;

use laravel::model::Relation;
use serde::Serialize;
use serde_json::Value;

use super::{cashier_of, session_of};
use crate::models::catalog::{BundleItem, Product, ProductBundle};
use crate::models::inventory::{Grn, ProductSerial, StockBatch};
use crate::models::lookups::PaymentMethod;
use crate::models::loyalty::CustomerLoyaltyBalance;
use crate::models::purchasing::Supplier;
use crate::models::returns::CreditNote;
use crate::models::sales::QueuedSale;
use crate::models::{BranchStock, User};
use crate::pos::{CheckoutRejected, checkout, refusal};
use crate::support::json::{self as php_json, truthy};
use crate::support::{clock, lazy, mixed, php, serial_input};
use crate::tenancy::Scoped;
use crate::{batch_service, loyalty_service, pos_settings, voucher_service};

/// What stands in a sale's way.
#[derive(Clone, Debug, Serialize)]
pub struct Diagnosis {
    pub cashier: Cashier,
    pub session: Shift,
    pub lines: Vec<Line>,
    pub sale_issues: Vec<Issue>,
    pub blocking: bool,
    /// How much stock is missing, by the line's place in the cart.
    pub shortfalls: BTreeMap<usize, f64>,
}

impl Diagnosis {
    /// The code of each line's issues.
    pub fn line_codes(&self) -> impl Iterator<Item = &'static str> {
        self.lines.iter().flat_map(|line| &line.issues).map(|issue| issue.code)
    }
}

#[derive(Clone, Debug, Serialize)]
pub struct Cashier {
    pub id: Option<u64>,
    pub name: Option<String>,
    pub active: bool,
}

#[derive(Clone, Debug, Serialize)]
pub struct Shift {
    pub id: Option<u64>,
    pub till: Option<String>,
    /// `open`, `closed` or `missing`.
    pub state: &'static str,
    pub closed_at: Option<String>,
}

/// One thing that is wrong.
///
/// On a line: `product_inactive`, `lot_gone`, `lot_short`, `not_front_lot`, `stock_short`,
/// `serial_gone`, `price_changed` or `bundle_inactive`. On the sale: `session_closed`,
/// `session_missing`, `cashier_inactive`, `permission`, `payment_method`, `voucher_invalid`,
/// `points_short`, `credit_short` or `credit_limit`.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Issue {
    pub code: &'static str,
    pub message: String,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Kind {
    Product,
    Bundle,
    Unlisted,
}

#[derive(Clone, Debug, Serialize)]
pub struct Line {
    pub index: usize,
    pub kind: Kind,
    pub name: String,
    pub product_id: Value,
    pub quantity: f64,
    pub quoted_price: f64,
    pub batch_tracked: bool,
    pub chosen_lot_id: Option<u64>,
    pub front_lot_id: Option<u64>,
    pub lots: Vec<Lot>,
    pub stock: Option<f64>,
    pub shortfall: f64,
    pub lot_price: Option<f64>,
    pub price_delta: Option<f64>,
    pub serial_ids: Vec<i64>,
    pub serials: Vec<Serial>,
    pub issues: Vec<Issue>,
}

#[derive(Clone, Debug, Serialize)]
pub struct Lot {
    pub id: u64,
    pub label: String,
    pub number: String,
    pub available: f64,
    pub price: f64,
}

#[derive(Clone, Debug, Serialize)]
pub struct Serial {
    pub id: u64,
    pub number: String,
    pub available: bool,
}

impl Line {
    fn new(index: usize, item: &Value) -> Self {
        let kind = if truthy(&item["bundle_id"]) {
            Kind::Bundle
        } else if truthy(&item["is_unlisted"]) {
            Kind::Unlisted
        } else {
            Kind::Product
        };
        let name = &item["name"];
        let serials = php_json::values(&item["serial_ids"]).unwrap_or_default();

        Self {
            index,
            kind,
            name: if name.is_null() {
                "Item".into()
            } else {
                mixed::text(name)
            },
            product_id: item["product_id"].clone(),
            quantity: mixed::float(&item["quantity"]),
            quoted_price: mixed::float(&item["price"]),
            batch_tracked: false,
            chosen_lot_id: mixed::id(&item["batch_id"]),
            front_lot_id: None,
            lots: Vec::new(),
            stock: None,
            shortfall: 0.0,
            lot_price: None,
            price_delta: None,
            serial_ids: serials.into_iter().map(serial_input::int).collect(),
            serials: Vec::new(),
            issues: Vec::new(),
        }
    }

    fn issue(&mut self, code: &'static str, message: String) {
        self.issues.push(Issue {
            code,
            message: format!("{}{message}", self.name),
        });
    }

    /// Compares today's price with the one that the customer was quoted.
    fn compare_price(&mut self, now_says: &str) {
        let Some(price) = self.lot_price else {
            return;
        };
        let delta = php::round(price - self.quoted_price, 2);
        self.price_delta = Some(delta);
        if delta.abs() > 0.005 {
            let quoted = qty(self.quoted_price);
            let price = qty(price);
            self.issue(
                "price_changed",
                format!(": priced {quoted} at the till, {now_says} {price}."),
            );
        }
    }
}

pub async fn diagnose(sale: &QueuedSale) -> laravel::Result<Diagnosis> {
    let branch_id = sale.branch_id.unwrap_or_default();
    let cashier = cashier_of(sale).await?;

    let mut lines = Vec::new();
    let items = php_json::values(&sale.payload.0["items"]).unwrap_or_default();
    for (index, item) in items.into_iter().enumerate() {
        lines.push(line(index, item, branch_id).await?);
    }
    let session = shift(sale).await?;
    let sale_issues = sale_issues(sale, cashier.as_ref(), &session).await?;

    Ok(Diagnosis {
        blocking: !sale_issues.is_empty() || lines.iter().any(|line| !line.issues.is_empty()),
        shortfalls: lines
            .iter()
            .filter(|line| line.shortfall > 0.0001)
            .map(|line| (line.index, line.shortfall))
            .collect(),
        cashier: Cashier {
            active: cashier.as_ref().is_some_and(User::is_active),
            id: cashier.as_ref().map(|cashier| cashier.id),
            name: cashier.map(|cashier| cashier.name),
        },
        session,
        lines,
        sale_issues,
    })
}

async fn shift(sale: &QueuedSale) -> laravel::Result<Shift> {
    let Some(session) = session_of(sale).await? else {
        return Ok(Shift {
            id: None,
            till: None,
            state: "missing",
            closed_at: None,
        });
    };
    let till = session.till_of().await?;

    Ok(Shift {
        id: Some(session.id),
        till: till.map(|till| till.name),
        state: if session.is_cashier_open().await? {
            "open"
        } else {
            "closed"
        },
        closed_at: session.closed_at.map(clock::iso8601),
    })
}

async fn line(index: usize, item: &Value, branch_id: u64) -> laravel::Result<Line> {
    let mut line = Line::new(index, item);
    match line.kind {
        Kind::Unlisted => {}
        Kind::Bundle => check_bundle(&mut line, &item["bundle_id"], branch_id).await?,
        Kind::Product => check_product(&mut line, branch_id).await?,
    }

    Ok(line)
}

async fn check_product(line: &mut Line, branch_id: u64) -> laravel::Result<()> {
    let product = match mixed::id(&line.product_id) {
        Some(id) => Product::with_trashed().await?.find(id).await?,
        None => None,
    };
    let sold = product.filter(|product| product.deleted_at.is_none() && product.is_active);
    let Some(product) = sold else {
        line.issue("product_inactive", " is no longer sold.".into());

        return Ok(());
    };
    let tracking = product.tracking().await?;
    line.batch_tracked = tracking.is_batch_tracked;

    let lots = batch_service::sellable_for(product.id, branch_id, Some(tracking.is_expiry_tracked), false).await?;
    line.front_lot_id = lots.first().map(|lot| lot.id);
    for lot in &lots {
        line.lots.push(shown(lot).await?);
    }
    let stock = BranchStock::quantity_for(branch_id, product.id).await?;
    line.stock = Some(stock);

    if line.batch_tracked {
        check_lot(line, &lots).await?;
    } else {
        // Without batch tracking the server takes from whichever lots there are, so what counts is
        // the branch's total. The newest lot has the price.
        line.shortfall = (line.quantity - total(&lots)).max(0.0);
        let newest = lots
            .iter()
            .min_by_key(|lot| Reverse(lot.created_at.map_or(0, clock::timestamp)));
        line.lot_price = newest.map(price_of);

        if line.shortfall > 0.0001 {
            let message = format!(": {} sold but only {} on hand.", qty(line.quantity), qty(stock));
            line.issue("stock_short", message);
        }
    }

    line.compare_price("the lot now says");
    check_serials(line, branch_id).await
}

async fn shown(lot: &StockBatch) -> laravel::Result<Lot> {
    let receipt: Option<Grn> = lazy::one(lot.grn.try_loaded(), lot.grn_id).await?;
    let supplier: Option<Supplier> = match &receipt {
        Some(receipt) => lazy::one(receipt.supplier.try_loaded(), receipt.supplier_id).await?,
        None => None,
    };
    let number = lot.internal_batch_number.clone();
    let mut label = number.clone();
    if let Some(supplier) = supplier.filter(|supplier| !php::empty(Some(&supplier.name))) {
        label.push_str(&format!(" · {}", supplier.name));
    }
    if let Some(expiry_date) = lot.expiry_date {
        label.push_str(&format!(" · exp {expiry_date}"));
    }

    Ok(Lot {
        id: lot.id,
        label,
        number,
        available: available(lot),
        price: price_of(lot),
    })
}

/// The lot that the sale names, for a product with batch tracking.
async fn check_lot(line: &mut Line, lots: &[StockBatch]) -> laravel::Result<()> {
    let chosen = lots.iter().find(|lot| Some(lot.id) == line.chosen_lot_id);
    let Some(chosen) = chosen else {
        line.issue("lot_gone", ": the lot it was sold from is no longer available.".into());
        line.shortfall = (line.quantity - total(lots)).max(0.0);

        return Ok(());
    };

    line.lot_price = Some(price_of(chosen));
    let available = available(chosen);
    let number = &chosen.internal_batch_number;
    if available + 0.0001 < line.quantity {
        line.shortfall = line.quantity - available;
        let message = format!(
            ": {} sold from lot {number}, which holds {}.",
            qty(line.quantity),
            qty(available)
        );
        line.issue("lot_short", message);
    }

    // Where cashiers may pick any lot, another one than the next isn't a problem.
    if line.front_lot_id != Some(chosen.id) && !pos_settings::free_lot_selection().await? {
        line.issue("not_front_lot", format!(": lot {number} is not the next lot to sell."));
    }

    Ok(())
}

async fn check_serials(line: &mut Line, branch_id: u64) -> laravel::Result<()> {
    if line.serial_ids.is_empty() {
        return Ok(());
    }
    let ids: Vec<u64> = line
        .serial_ids
        .iter()
        .filter_map(|id| u64::try_from(*id).ok())
        .collect();
    let available = ProductSerial::scoped()
        .await?
        .filter(ProductSerial::available().await?)
        .filter(ProductSerial::in_branch(branch_id))
        .filter(ProductSerial::id.is_in(ids.clone()))
        .pluck(ProductSerial::id)
        .await?;
    let serials = ProductSerial::scoped()
        .await?
        .filter(ProductSerial::id.is_in(ids))
        .get()
        .await?;

    for serial in serials {
        let is_available = available.contains(&serial.id);
        if !is_available {
            let message = format!(": serial {} is no longer available.", serial.serial_number);
            line.issue("serial_gone", message);
        }
        line.serials.push(Serial {
            id: serial.id,
            number: serial.serial_number,
            available: is_available,
        });
    }

    Ok(())
}

async fn check_bundle(line: &mut Line, bundle_id: &Value, branch_id: u64) -> laravel::Result<()> {
    let bundle = match mixed::id(bundle_id) {
        Some(id) => {
            let products = Product::visible().await?;
            let items = ProductBundle::items.with(BundleItem::product.query(|query| query.filter(products)));

            ProductBundle::scoped().await?.with(items).find(id).await?
        }
        None => None,
    };
    let Some(bundle) = bundle.filter(|bundle| bundle.is_active) else {
        line.issue("bundle_inactive", " is no longer sold.".into());

        return Ok(());
    };

    line.lot_price = Some(php::float(bundle.sale_price.clone()));
    line.compare_price("the bundle now costs");

    for part in bundle.items.iter() {
        let need = php::float(part.quantity.clone()) * line.quantity;
        let have = BranchStock::quantity_for(branch_id, part.product_id).await?;
        if have + 0.0001 < need {
            line.shortfall = line.shortfall.max(need - have);
            let name = part.product.as_ref().map_or("", |product| &product.name);
            let message = format!(": needs {} of {name}, only {} on hand.", qty(need), qty(have));
            line.issue("stock_short", message);
        }
    }

    Ok(())
}

async fn sale_issues(sale: &QueuedSale, cashier: Option<&User>, session: &Shift) -> laravel::Result<Vec<Issue>> {
    let payload = &sale.payload.0;
    let mut issues = Vec::new();
    let mut add = |code, message: String| issues.push(Issue { code, message });

    match session.state {
        "closed" => add(
            "session_closed",
            "The till shift was closed before this sale reached the server.".into(),
        ),
        "missing" => add(
            "session_missing",
            "The till shift this sale belongs to could not be found.".into(),
        ),
        _ => {}
    }

    match cashier.filter(|cashier| cashier.is_active()) {
        Some(cashier) => {
            for message in checkout::discount_errors_for(payload, cashier).await? {
                add("permission", message);
            }
        }
        None => add(
            "cashier_inactive",
            "The cashier who rang this up can no longer sign in.".into(),
        ),
    }
    // The manager approves it like a discount that the cashier had no permission for.
    if refused_for(sale, CheckoutRejected::DISCOUNT_LIMIT) {
        let message = "A discount on this sale is below what the cashier may give.";
        add("permission", error_or(sale, message));
    }

    let active = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::is_active.eq(true))
        .pluck(PaymentMethod::code)
        .await?;
    for payment in php_json::values(&payload["payments"]).unwrap_or_default() {
        let method = payment["method"].as_str();
        if !method.is_some_and(|method| active.iter().any(|code| code == method)) {
            let method = if payment["method"].is_null() {
                "?".into()
            } else {
                mixed::text(&payment["method"])
            };
            add(
                "payment_method",
                format!("The payment method \"{method}\" is switched off."),
            );
        }
    }

    issues.extend(tender_issues(sale).await?);

    Ok(issues)
}

/// The vouchers, points, credit notes and credit that paid for the sale, against what they hold
/// now. The sale was completed at the till, so another till may have used them since.
async fn tender_issues(sale: &QueuedSale) -> laravel::Result<Vec<Issue>> {
    let payload = &sale.payload.0;
    let snapshot = sale.snapshot.as_ref().map_or(&Value::Null, |snapshot| &snapshot.0);
    let customer_id = Some(&payload["customer_id"])
        .filter(|id| truthy(id))
        .and_then(mixed::id);
    let mut issues: Vec<Issue> = Vec::new();

    let eligible = sale.expected_total.clone().map_or(0.0, php::float)
        + mixed::float(&snapshot["voucher_discount"])
        + mixed::float(&snapshot["loyalty_discount"]);
    for code in php_json::values(&payload["voucher_codes"]).unwrap_or_default() {
        if !truthy(code) {
            continue;
        }
        let code = mixed::text(code);
        if let Err(error) = voucher_service::validate(&code, customer_id, sale.branch_id, eligible).await {
            let message = refusal(&error).ok_or(error)?;
            issues.push(Issue {
                code: "voucher_invalid",
                message,
            });
        }
    }

    if let Some(customer_id) = customer_id {
        issues.extend(points_issue(mixed::float(&payload["redeem_points"]), customer_id).await?);
        issues.extend(credit_issue(payload, snapshot, customer_id).await?);
    }

    let has = |issues: &[Issue], code| issues.iter().any(|issue| issue.code == code);
    let refusals = [
        (
            CheckoutRejected::CREDIT,
            "credit_short",
            "The customer's credit no longer covers what the receipt says was paid from it.",
        ),
        (
            CheckoutRejected::CREDIT_LIMIT,
            "credit_limit",
            "The balance left would take the customer over their credit limit.",
        ),
        (
            CheckoutRejected::VOUCHER,
            "voucher_invalid",
            "A voucher on this sale could not be used.",
        ),
        (
            CheckoutRejected::LOYALTY,
            "points_short",
            "The loyalty points on this sale could not be redeemed.",
        ),
    ];
    for (reason, code, message) in refusals {
        if refused_for(sale, reason) && !has(&issues, code) {
            issues.push(Issue {
                code,
                message: error_or(sale, message),
            });
        }
    }

    Ok(issues)
}

async fn points_issue(points: f64, customer_id: u64) -> laravel::Result<Option<Issue>> {
    if points <= 0.0 {
        return Ok(None);
    }
    let message = match loyalty_service::active_program().await? {
        Some(program) => {
            let held = CustomerLoyaltyBalance::scoped()
                .await?
                .filter(CustomerLoyaltyBalance::customer_id.eq(customer_id))
                .filter(CustomerLoyaltyBalance::program_id.eq(program.id))
                .value(CustomerLoyaltyBalance::points_balance)
                .await?
                .map_or(0.0, php::float);
            if held + 0.001 >= points {
                return Ok(None);
            }

            format!(
                "The sale redeemed {} points, but the customer now has {}.",
                qty(points),
                qty(held)
            )
        }
        None => "The sale redeemed loyalty points, but there is no active loyalty programme now.".into(),
    };

    Ok(Some(Issue {
        code: "points_short",
        message,
    }))
}

async fn credit_issue(payload: &Value, snapshot: &Value, customer_id: u64) -> laravel::Result<Option<Issue>> {
    let used = mixed::float(&snapshot["credit_notes_amount"]);
    let ids = php_json::values(&payload["credit_note_ids"]).unwrap_or_default();
    if used <= 0.001 || ids.is_empty() {
        return Ok(None);
    }
    let left: f64 = CreditNote::scoped()
        .await?
        .filter(CreditNote::id.is_in(ids.into_iter().filter_map(mixed::id).collect::<Vec<_>>()))
        .filter(CreditNote::customer_id.eq(customer_id))
        .filter(CreditNote::spendable())
        .get()
        .await?
        .iter()
        .map(CreditNote::remaining_amount)
        .sum();
    if left + 0.01 >= used {
        return Ok(None);
    }

    Ok(Some(Issue {
        code: "credit_short",
        message: format!(
            "The receipt paid {} from credit notes, but they now hold {}.",
            php::number_format(used, 2),
            php::number_format(left, 2)
        ),
    }))
}

fn refused_for(sale: &QueuedSale, reason: &str) -> bool {
    sale.reason_code.as_deref() == Some(reason)
}

/// What the sale was refused with, or `message`.
fn error_or(sale: &QueuedSale, message: &str) -> String {
    let error = sale.error.as_deref().filter(|error| !php::empty(Some(error)));

    error.unwrap_or(message).to_owned()
}

fn available(lot: &StockBatch) -> f64 {
    php::float(lot.available_quantity.clone())
}

fn price_of(lot: &StockBatch) -> f64 {
    lot.sale_price.clone().map_or(0.0, php::float)
}

fn total(lots: &[StockBatch]) -> f64 {
    lots.iter().map(available).sum()
}

/// Up to three decimals, without trailing zeros.
fn qty(value: f64) -> String {
    let text = php::number_format_with(value, 3, ".", "");

    text.trim_end_matches('0').trim_end_matches('.').to_owned()
}
