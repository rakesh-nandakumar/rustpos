//! `App\Services\Pos\PosCheckoutService`: turns the till's cart into an invoice.
//!
//! The same sale is posted from three places: the terminal while the cashier waits, the sync of a
//! sale that the till made earlier, and a manager who solves a sale that the server refused. What
//! differs between them is the [`CheckoutContext`].
//!
//! Every refusal is a [`CheckoutRejected`] with a code for its reason. A sale with an id is safe to
//! post again: the second time returns the first time's invoice.
//!
//! Also ports `App\Services\Pos\PosCheckoutContext`.

mod lines;
mod posting;
mod rules;

use std::collections::BTreeMap;

use laravel::db;
use laravel::model::update;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json};

use self::lines::{build_lines, discount_estimate, quoted_prices, with_resolver_choices};
use self::posting::{Sale, exchange_for};
pub use self::rules::{discount_errors_for, has_unlisted_line};
use super::{CheckoutRejected, DiscountLimitCheck, ResolutionOverrides};
use crate::invoice_service::{InvoiceHeader, SaleLine, quote_lines};
use crate::models::User;
use crate::models::lookups::PaymentMethod;
use crate::models::sales::{Invoice, PosSession, Quotation};
use crate::stock_columns::price;
use crate::support::json::truthy;
use crate::support::{clock, lazy, mixed};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;
use crate::{
    cart_discount_service, checkout_credit, credit_note_service, deal_service, discount_limits, pos_settings,
    quotation_service,
};

/// The hint of a cart that an approval password allowed, instead of a code.
pub const PASSWORD_HINT: &str = "password";

/// What a checkout needs to know besides the cart.
#[derive(Clone)]
pub struct CheckoutContext {
    /// Whose permissions the sale is checked against.
    pub user: User,
    pub branch_id: u64,
    pub session: Option<PosSession>,
    /// The voided sale that this one replaces.
    pub amended_from_invoice_id: Option<u64>,
    /// The sale's id, which the till made.
    pub uuid: Option<String>,
    /// The number on the receipt that the till printed.
    pub offline_reference: Option<String>,
    /// When the till made the sale, if that was earlier than now.
    pub sold_at: Option<DateTime>,
    /// The total that the cashier quoted. The sale is refused when the server's differs.
    pub expected_net_total: Option<f64>,
    /// What the till recorded as still owed. The sale is refused when the server's differs, such as
    /// when a credit note doesn't cover what the receipt says it paid.
    pub expected_balance: Option<f64>,
    pub overrides: Option<ResolutionOverrides>,
}

impl CheckoutContext {
    pub fn new(user: User, branch_id: u64, session: Option<PosSession>) -> Self {
        Self {
            user,
            branch_id,
            session,
            amended_from_invoice_id: None,
            uuid: None,
            offline_reference: None,
            sold_at: None,
            expected_net_total: None,
            expected_balance: None,
            overrides: None,
        }
    }

    /// Whether a manager waived a rule for this sale.
    fn waives(&self, rule: fn(&ResolutionOverrides) -> bool) -> bool {
        self.overrides.as_ref().is_some_and(rule)
    }

    fn is_detached(&self) -> bool {
        self.waives(|overrides| overrides.detach_from_shift)
    }
}

/// What authorized a cart's discounts, for the terminal to show.
#[derive(Clone, Debug, Default, PartialEq, serde::Serialize)]
pub struct DiscountHint {
    /// The last digits of the code, or [`PASSWORD_HINT`]. `None` when the cart needs neither.
    pub hint: Option<String>,
    /// Whose approval password it was. Only with [`PASSWORD_HINT`].
    #[serde(skip_serializing_if = "Option::is_none")]
    pub approver: Option<Option<String>>,
}

fn reject<T>(reason: &'static str, message: impl Into<String>) -> laravel::Result<T> {
    Err(CheckoutRejected::because(reason, message).into())
}

fn invalid<T>(message: impl Into<String>) -> laravel::Result<T> {
    reject(CheckoutRejected::VALIDATION, message)
}

/// Sells the cart. `payload` is what the terminal sent.
pub async fn checkout(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<Invoice> {
    if let Some(uuid) = &ctx.uuid
        && let Some(existing) = existing_invoice(uuid).await?
    {
        return Ok(existing);
    }

    let mut payload = payload.clone();
    rules::check_permissions(&mut payload, ctx).await?;
    let employee_ids = rules::check(&mut payload, ctx).await?;
    let sells_gift_vouchers = rules::check_gift_vouchers(&payload, ctx).await?;
    rules::check_features(&payload).await?;

    // The goods that come back are only checked and valued here. The sale books them.
    let exchange = exchange_for(&payload, &ctx.user).await?;
    let quotation = quotation_of(&payload, ctx).await?;

    let customer_id = mixed::id(&payload["customer_id"]);
    let discount = mixed::float(&payload["discount"]);
    let items = items_of(&payload);
    let lines = build_lines(&items).await?;
    let quoted = match &quotation {
        Some(quotation) => Some(quoted_prices(&items, &lines, quotation).await?),
        None => None,
    };

    let owed = owed_estimate(&items, &lines, quoted.as_ref(), discount, ctx.sold_at).await?;
    // The exchange pays first, so that credit notes are measured against what is left.
    let owed = exchange
        .as_ref()
        .map_or(owed, |exchange| (owed - exchange.amount()).max(0.0));

    let credit_note_ids: Vec<u64> = list(&payload["credit_note_ids"])
        .iter()
        .map(|id| mixed::id(id).unwrap_or(0))
        .collect();
    if !credit_note_ids.is_empty() && pos_settings::walkin_only().await? {
        return invalid("Credit notes are disabled in walk-in only mode.");
    }
    let credit = checkout_credit::resolve(customer_id, &credit_note_ids, owed, None).await?;

    let overpaid = mixed::float(&payload["overpay_amount"]);
    let wants_credit_note = payload["overpay_action"] == "credit_note";
    let overpaid_customer = customer_id.filter(|_| wants_credit_note && overpaid > 0.001);
    if overpaid_customer.is_some() {
        if pos_settings::walkin_only().await? {
            return invalid("Credit notes are disabled in walk-in only mode.");
        }
        // Without this, a payment of 400 on a sale of 4,000 could claim a credit note for 3,600.
        let tendered: f64 = list(&payload["payments"])
            .iter()
            .map(|payment| mixed::float(&payment["amount"]))
            .sum();
        if tendered + 0.001 < (owed - credit.applied).max(0.0) {
            return invalid("The sale is not fully paid, so an overpayment credit note cannot be issued.");
        }
    }

    // Credit is a way of paying, so it's one of the payments and not a discount.
    let mut splits: Vec<Value> = list(&payload["payments"]).iter().map(split_of).collect();
    splits.extend(credit.splits);

    // A manager who approves a refused sale's discount waives the limits too.
    let check = if ctx.waives(|overrides| overrides.skip_discount_permissions) {
        None
    } else {
        discount_check(&payload, ctx).await?
    };
    // The code is tried before the transaction that would spend it. A wrong one has to count as a
    // wrong guess, and that transaction is undone when the sale is refused.
    if check.is_some() && !mixed::blank(&payload["discount_code"]) {
        try_discounts(&payload, ctx).await?;
    }

    let header = header_of(&payload, ctx, customer_id, discount, sells_gift_vouchers).await?;
    // Unless a manager lets the customer owe the difference.
    let expected_balance = ctx
        .expected_balance
        .filter(|_| !ctx.waives(|overrides| overrides.leave_balance_on_account));

    let sale = Sale {
        header,
        lines,
        splits,
        exchange,
        quotation_id: quotation.map(|quotation| quotation.id),
        quoted_prices: quoted,
        employee_ids,
        expected_balance,
    };
    let tendered: f64 = sale.splits.iter().map(|split| mixed::float(&split["amount"])).sum();
    let mut invoice = match Box::pin(posting::post_or_honour(sale, ctx, check)).await {
        Err(error) if db::is_unique_violation(&error) => {
            // Another request with the same sale id was faster. Its invoice is this sale.
            let existing = match &ctx.uuid {
                Some(uuid) => existing_invoice(uuid).await?,
                None => None,
            };

            return existing.ok_or(error);
        }
        posted => posted?,
    };

    if let Some(customer_id) = overpaid_customer {
        credit_note_service::issue_for_checkout_overpayment(customer_id, overpaid, &invoice).await?;
    }
    // What the customer handed over, and the change. The payments stop at the balance, so the
    // invoice wouldn't show it. Change is only real on a sale that is paid.
    if overpaid > 0.001 && !wants_credit_note && invoice.is_fully_paid() {
        update!(invoice {
            tendered_amount: Some(price(tendered + overpaid)?),
            change_amount: Some(price(overpaid)?),
        })
        .await?;
    }

    Ok(invoice)
}

/// Whether the cart's discounts may be given with the code on it (`discount_code`, which is a code
/// or an approval password), without selling anything.
pub async fn authorize_discounts(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<DiscountHint> {
    rules::check_cart(payload).await?;
    let Some(check) = try_discounts(payload, ctx).await? else {
        return Ok(DiscountHint::default());
    };

    if let Some(password) = check.approver() {
        let holder: Option<User> = lazy::one(password.user.try_loaded(), password.user_id).await?;

        return Ok(DiscountHint {
            hint: Some(PASSWORD_HINT.into()),
            approver: Some(holder.map(|holder| holder.name)),
        });
    }

    Ok(DiscountHint {
        hint: check
            .authorization()
            .map(|authorization| authorization.code_hint.clone()),
        approver: None,
    })
}

async fn try_discounts(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<Option<DiscountLimitCheck>> {
    let Some(mut check) = discount_check(payload, ctx).await? else {
        return Ok(None);
    };

    let items = with_resolver_choices(items_of(payload), ctx.overrides.as_ref());
    let lines = build_lines(&items).await?;
    let sale_lines: Vec<SaleLine> = lines.iter().map(SaleLine::new).collect();
    check.snapshot(&sale_lines).await?;
    let quoted = match quotation_of(payload, ctx).await? {
        Some(quotation) => Some(quoted_prices(&items, &lines, &quotation).await?),
        None => None,
    };
    let quote = Box::pin(quote_lines(
        &sale_lines,
        ctx.branch_id,
        may_take_any_lot(ctx).await?,
        quoted.as_ref(),
    ))
    .await?;
    check
        .assert_allowed(&quote.lines, &quote.totals, mixed::float(&payload["discount"]))
        .await?;

    Ok(Some(check))
}

/// The invoice of the sale with this id. It looks in every branch: the till may have moved since.
pub async fn existing_invoice(uuid: &str) -> laravel::Result<Option<Invoice>> {
    Invoice::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(Invoice::uuid.eq(uuid))
    .first()
    .await
}

/// `None` when the workspace doesn't hold its tills to discount limits.
async fn discount_check(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<Option<DiscountLimitCheck>> {
    if !discount_limits::enabled().await? {
        return Ok(None);
    }
    let code = &payload["discount_code"];

    Ok(Some(DiscountLimitCheck::new(
        ctx.user.clone(),
        ctx.branch_id,
        (!mixed::blank(code)).then(|| mixed::text(code)),
        ctx.amended_from_invoice_id,
    )))
}

/// The quotation that was sent to the till. The sale checks it again under a lock.
async fn quotation_of(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<Option<Quotation>> {
    let id = &payload["quotation_id"];
    if !truthy(id) {
        return Ok(None);
    }

    quotation_service::for_till(mixed::id(id).unwrap_or(0), ctx.branch_id, false)
        .await
        .map(Some)
}

/// Whether the lines may name any lot, and not only the next one to sell.
async fn may_take_any_lot(ctx: &CheckoutContext) -> laravel::Result<bool> {
    Ok(ctx.waives(|overrides| overrides.allow_any_lot) || pos_settings::free_lot_selection().await?)
}

/// A rough total, only to limit what credit notes may pay. The sale works out the real one.
async fn owed_estimate(
    items: &[Value],
    lines: &[Value],
    quoted: Option<&BTreeMap<usize, f64>>,
    discount: f64,
    sold_at: Option<DateTime>,
) -> laravel::Result<f64> {
    let product_ids: Vec<u64> = lines.iter().filter_map(|line| mixed::id(&line["product_id"])).collect();
    let deals = deal_service::active_deals_for_products(&product_ids, sold_at).await?;

    let (mut subtotal, mut line_discounts, mut vat) = (0.0, 0.0, 0.0);
    for (index, (item, line)) in items.iter().zip(lines).enumerate() {
        let total = mixed::float(&line["line_total"]);
        // A quoted line gets no deal.
        let is_quoted = quoted.is_some_and(|prices| prices.contains_key(&index));
        let deal = mixed::id(&item["product_id"])
            .filter(|_| !is_quoted)
            .and_then(|id| deals.get(&id));
        let off = discount_estimate(item, deal).await?;
        subtotal += total;
        line_discounts += off;
        vat += (total - off).max(0.0) * (mixed::float(&line["vat_rate"]) / 100.0);
    }

    let eligible = subtotal - line_discounts + vat;
    let rule = match quoted {
        Some(_) => None,
        None => cart_discount_service::best_rule(eligible).await?,
    };
    let rule_discount = match rule {
        Some(rule) => cart_discount_service::compute_discount(&rule, eligible).await?,
        None => 0.0,
    };

    Ok((subtotal - discount - line_discounts - rule_discount + vat).max(0.0))
}

async fn header_of(
    payload: &Value,
    ctx: &CheckoutContext,
    customer_id: Option<u64>,
    discount: f64,
    gift_voucher_sale: bool,
) -> laravel::Result<InvoiceHeader> {
    let session = ctx.session.as_ref();
    // A sale that reached the server within seconds looks like any other.
    let sold_earlier = ctx.sold_at.filter(|sold_at| {
        let seconds = clock::now().duration_since(*sold_at).as_secs_f64();

        seconds.abs() > 10.0
    });

    Ok(InvoiceHeader {
        channel: "till".into(),
        branch_id: ctx.branch_id,
        customer_id,
        till_id: session.map(|session| session.till_id),
        pos_session_id: session.filter(|_| !ctx.is_detached()).map(|session| session.id),
        amended_from_invoice_id: ctx.amended_from_invoice_id,
        discount,
        voucher_codes: list(&payload["voucher_codes"]).iter().map(mixed::text).collect(),
        redeem_points: mixed::float(&payload["redeem_points"]),
        note: payload["order_notes"].as_str().map(str::to_owned),
        gift_voucher_sale,
        uuid: ctx.uuid.clone(),
        allow_lot_override: may_take_any_lot(ctx).await?,
        allow_over_credit_limit: ctx.waives(|overrides| overrides.allow_over_credit_limit),
        offline_reference: ctx.offline_reference.clone(),
        offline_sold_at: sold_earlier,
        expected_net_total: ctx.expected_net_total,
        ..InvoiceHeader::default()
    })
}

/// One payment, as `payment_service` takes it.
fn split_of(payment: &Value) -> Value {
    let is_card = payment["method"] == PaymentMethod::CARD;
    let mut custom_fields = payment["custom_fields"].clone();
    // The card's last digits are one of the payment's own fields, so that the receipt names it.
    if is_card && !mixed::blank(&payment["card_number"]) {
        let mut fields = custom_fields.as_object().cloned().unwrap_or_else(Map::new);
        fields.insert("card_number".into(), mixed::text(&payment["card_number"]).into());
        custom_fields = fields.into();
    }

    json!({
        "method": payment["method"],
        "amount": mixed::float(&payment["amount"]),
        "reference": payment["reference"],
        "cheque_number": payment["cheque_number"],
        "cheque_bank": payment["cheque_bank"],
        "cheque_branch_code": payment["cheque_branch"],
        "cheque_date": payment["cheque_date"],
        "custom_fields": custom_fields,
        "card_machine_id": mixed::id(&payment["card_machine_id"]).filter(|_| is_card),
    })
}

fn items_of(payload: &Value) -> Vec<Value> {
    list(&payload["items"]).to_vec()
}

fn list(value: &Value) -> &[Value] {
    value.as_array().map_or(&[], Vec::as_slice)
}
