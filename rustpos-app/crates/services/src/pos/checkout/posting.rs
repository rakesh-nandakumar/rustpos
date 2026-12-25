//! Books a checked cart: the returned goods of an exchange, the prices that the cashier changed, the
//! invoice with its payments, and what hangs on them. It's one transaction, so a refusal anywhere
//! leaves nothing behind.

use std::collections::{BTreeMap, HashMap};

use laravel::db::{col, values};
use laravel::model::update;
use laravel::numeric::Decimal;
use serde_json::{Value, json};

use super::super::{refusal, rejected_as};
use super::{CheckoutContext, CheckoutRejected, DiscountLimitCheck, invalid, reject};
use crate::invoice_service::{self, InvoiceHeader, SaleLine};
use crate::models::User;
use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::models::lookups::PaymentMethod;
use crate::models::returns::ReturnDoc;
use crate::models::sales::Invoice;
use crate::models::settings::ApprovalPassword;
use crate::returns::pos_exchange;
use crate::stock_columns::price;
use crate::support::json::truthy;
use crate::support::{clock, lazy, mixed, php, shared};
use crate::tenancy::{Scoped, stamps};
use crate::{
    approval_passwords, audit_log, cash_movement_service, discount_limits, negative_stock_lots, pos_session_service,
    pos_settings, quotation_service, voucher_service,
};

/// A cart that passed every check, ready to book.
#[derive(Clone)]
pub(super) struct Sale {
    pub header: InvoiceHeader,
    pub lines: Vec<Value>,
    pub splits: Vec<Value>,
    pub exchange: Option<Exchange>,
    pub quotation_id: Option<u64>,
    /// The prices that the quotation agreed, by the line's place.
    pub quoted_prices: Option<BTreeMap<usize, f64>>,
    pub employee_ids: Vec<u64>,
    /// What the receipt says is still owed.
    pub expected_balance: Option<f64>,
}

/// The goods that come back on this bill, and the cash that the cashier gives back for them.
#[derive(Clone)]
pub(super) struct Exchange {
    quote: Value,
    cash_back: Option<CashBack>,
}

#[derive(Clone)]
pub(super) struct CashBack {
    amount: f64,
    /// The password that approved it, where one is asked for.
    password: Option<ApprovalPassword>,
}

impl Exchange {
    pub(super) fn amount(&self) -> f64 {
        mixed::float(&self.quote["amount"])
    }
}

/// The exchange on the bill, checked against its sale and valued. The till sends the amount that it
/// showed. The goods may be worth something else by now, such as when another till took some of
/// them back, and then the sale is refused.
pub(super) async fn exchange_for(payload: &Value, user: &User) -> laravel::Result<Option<Exchange>> {
    let request = &payload["exchange"];
    if !truthy(request) {
        return Ok(None);
    }
    if !request.is_object() && !request.is_array() {
        return invalid("The exchange on this bill is not readable. Remove it and take the return again.");
    }
    if !user.has_permission_to("isms_returns.create").await? {
        return reject(
            CheckoutRejected::PERMISSION,
            "You do not have permission to take returns, so this bill's exchange cannot go through.",
        );
    }

    let quote = match pos_exchange::quote(request).await {
        Ok(quote) => quote,
        Err(error) => match refusal(&error) {
            Some(message) => return invalid(format!("Exchange: {message}")),
            None => return Err(error),
        },
    };
    let amount = mixed::float(&quote["amount"]);
    if let Some(shown) = mixed::numeric(&request["amount"])
        && (shown - amount).abs() > 0.01
    {
        return worth_changed(amount, shown);
    }

    Ok(Some(Exchange {
        quote,
        cash_back: cash_back_for(request, user).await?,
    }))
}

fn worth_changed<T>(now: f64, shown: f64) -> laravel::Result<T> {
    invalid(format!(
        "The returned goods now give back {}, not the {} on the bill. Remove the exchange and take the return again.",
        money(now),
        money(shown)
    ))
}

/// The cash that the cashier asked to give back, with its approval.
async fn cash_back_for(request: &Value, user: &User) -> laravel::Result<Option<CashBack>> {
    let amount = php::round(mixed::float(&request["cash_back"]), 2);
    if amount < 0.01 {
        return Ok(None);
    }
    let purpose = approval_passwords::POS_EXCHANGE_CASH_BACK;
    if !approval_passwords::asks(purpose, Some(user)).await? {
        return Ok(Some(CashBack { amount, password: None }));
    }

    let password = approval_passwords::approver_for(purpose, &mixed::text(&request["cash_back_password"]), None)
        .await
        .map_err(rejected_as(CheckoutRejected::EXCHANGE_CASH_BACK))?;
    if password.is_none() {
        return reject(
            CheckoutRejected::EXCHANGE_CASH_BACK,
            "Giving cash back on an exchange needs a valid 4-digit Return approval or Administrator password.",
        );
    }

    Ok(Some(CashBack { amount, password }))
}

/// Books the sale. When its total isn't the receipt's, and a manager chose to honour the receipt,
/// it's booked at the receipt's total.
pub(super) async fn post_or_honour(
    sale: Sale,
    ctx: &CheckoutContext,
    mut check: Option<DiscountLimitCheck>,
) -> laravel::Result<Invoice> {
    let error = match Box::pin(post(sale.clone(), ctx, check.as_mut())).await {
        Ok(invoice) => return Ok(invoice),
        Err(error) => error,
    };
    let totals = error
        .downcast_ref::<CheckoutRejected>()
        .filter(|rejected| rejected.reason == CheckoutRejected::PRICE_CHANGED)
        .map(|rejected| ["server_total", "expected_total"].map(|total| mixed::float(&rejected.context[total])));
    let Some([server, expected]) = totals else {
        return Err(error);
    };
    if !ctx.waives(|overrides| overrides.honour_receipt_total)
        || !ctx
            .overrides
            .as_ref()
            .is_some_and(|overrides| overrides.honours_gap(server, expected))
    {
        return Err(error);
    }

    // What a manager honours isn't the cashier's discount, so no limit applies to it.
    honour_receipt(sale, ctx, server, expected).await
}

async fn honour_receipt(mut sale: Sale, ctx: &CheckoutContext, server: f64, expected: f64) -> laravel::Result<Invoice> {
    let difference = php::round(server - expected, 2);
    let reference = ctx.offline_reference.as_deref().unwrap_or("offline sale");
    sale.header.expected_net_total = None;
    // An exchange can't come with a sale that was made earlier.
    sale.exchange = None;

    let mut overcharged_cash = 0.0;
    let reason = if difference > 0.0 {
        sale.header.discount += difference;

        format!(
            "Price adjustment of {} applied so the invoice matches the receipt issued ({reference}).",
            php::float_to_string(difference)
        )
    } else {
        let overcharge = difference.abs();
        overcharged_cash = cut_splits(&mut sale.splits, overcharge);

        format!(
            "The customer was charged {} more than the system price ({reference}); return or credit it.",
            php::float_to_string(overcharge)
        )
    };
    add_note(&mut sale.header, &reason);

    let invoice = Box::pin(post(sale, ctx, None)).await?;

    if overcharged_cash > 0.001
        && !ctx.is_detached()
        && let Some(session) = &ctx.session
        && session.is_open().await?
    {
        let note = format!(
            "Price difference on {} ({reference}) — return or credit to customer",
            invoice.invoice_number
        );
        cash_movement_service::cash_in(session, php::round(overcharged_cash, 2), Some(&note), None).await?;
    }

    Ok(invoice)
}

fn add_note(header: &mut InvoiceHeader, line: &str) {
    let note = format!("{}\n{line}", header.note.as_deref().unwrap_or_default());
    header.note = Some(php::trim(&note).to_owned());
}

/// Takes `amount` off the payments, the last one first. Returns how much of it was cash.
fn cut_splits(splits: &mut Vec<Value>, amount: f64) -> f64 {
    let mut left = amount;
    let mut cash = 0.0;
    for split in splits.iter_mut().rev() {
        if left <= 0.001 {
            break;
        }
        let paid = mixed::float(&split["amount"]);
        let part = paid.min(left);
        split["amount"] = php::round(paid - part, 2).into();
        left = php::round(left - part, 2);
        if split["method"] == PaymentMethod::CASH {
            cash += part;
        }
    }
    splits.retain(|split| mixed::float(&split["amount"]) > 0.001);

    cash
}

async fn post(
    mut sale: Sale,
    ctx: &CheckoutContext,
    mut check: Option<&mut DiscountLimitCheck>,
) -> laravel::Result<Invoice> {
    shared::transaction(async |_| {
        if let Some(session) = ctx.session.as_ref().filter(|_| !ctx.is_detached()) {
            pos_session_service::lock_cashier_open(session.id)
                .await
                .map_err(rejected_as(CheckoutRejected::SESSION))?;
        }

        // The goods come back first, so that swapping a size can sell the unit just returned.
        let mut splits = sale.splits.clone();
        let mut returned = None;
        if let Some(exchange) = &sale.exchange {
            let (return_doc, split) = book_exchange(exchange, &sale.header).await?;
            splits.insert(0, split);
            returned = Some(return_doc);
        }

        // Locked, so that two tills can't both sell the quotation.
        let mut quotation = match sale.quotation_id {
            Some(id) => Some(quotation_service::for_till(id, ctx.branch_id, true).await?),
            None => None,
        };
        let mut header = sale.header.clone();
        if let Some(quotation) = &quotation {
            add_note(&mut header, &format!("Quotation {}", quotation.quotation_number));
        }
        let quoted_prices = quotation
            .as_ref()
            .map(|_| sale.quoted_prices.clone().unwrap_or_default());

        let mut lines = sale.lines.clone();
        open_missing_lots(&mut lines, ctx, quoted_prices.as_ref()).await?;
        if let Some(check) = check.as_deref_mut() {
            // Before a changed price of this sale reaches its lot.
            let lines: Vec<SaleLine> = lines.iter().map(SaleLine::new).collect();
            check.snapshot(&lines).await?;
        }
        let borrowed = change_prices(&lines, ctx, quotation.is_some()).await?;

        // Locked, so that two tills can't both sell the same voucher.
        let mut gifts = Vec::new();
        for line in &mut lines {
            if mixed::blank(&line["gift_voucher_code"]) {
                continue;
            }
            let code = mixed::text(&line["gift_voucher_code"]);
            let voucher = voucher_service::gift_for_issue(&code, Some(ctx.branch_id), true)
                .await
                .map_err(rejected_as(CheckoutRejected::VOUCHER))?;
            line["voucher_id"] = voucher.id.into();
            gifts.push((
                voucher,
                mixed::float(&line["unit_price"]),
                line["gift_voucher_terms"].clone(),
            ));
        }

        let selling = check.as_deref_mut();
        let mut invoice = match &quoted_prices {
            Some(prices) => {
                Box::pin(invoice_service::create_for_quotation(
                    &header, &lines, prices, &splits, selling,
                ))
                .await?
            }
            None => Box::pin(invoice_service::create(&header, &lines, &splits, selling)).await?,
        };
        restore_lot_prices(borrowed).await?;
        if let Some(check) = check.as_deref_mut() {
            check.spend(&invoice).await?;
        }

        for (voucher, unit_price, terms) in &mut gifts {
            let terms = Some(&*terms).filter(|terms| !terms.is_null());
            voucher_service::issue_gift(voucher, *unit_price, &invoice, terms)
                .await
                .map_err(rejected_as(CheckoutRejected::VOUCHER))?;
        }
        if let Some(quotation) = &mut quotation {
            quotation_service::mark_invoiced(quotation, &invoice).await?;
        }
        if let (Some(return_doc), Some(exchange)) = (&mut returned, &mut sale.exchange) {
            let amount = php::round(php::float(return_doc.refund_amount.clone()), 2);
            invoice = Invoice::unscoped().find_or_fail(invoice.id).await?;
            let approver =
                settle_shortfall(return_doc, &invoice, exchange.cash_back.as_mut(), ctx, lines.len()).await?;
            pos_exchange::link(return_doc, &invoice, amount, approver.as_deref()).await?;
        }

        credit_employees(&invoice, &sale.employee_ids).await?;
        if let Some(expected) = sale.expected_balance {
            invoice = Invoice::unscoped().find_or_fail(invoice.id).await?;
            assert_balance(&invoice, expected, lines.len())?;
        }

        Ok(invoice)
    })
    .await
}

/// Books the return, and makes the payment that it is for the new goods. That's never cash, so the
/// drawer stays as it is.
async fn book_exchange(exchange: &Exchange, header: &InvoiceHeader) -> laravel::Result<(ReturnDoc, Value)> {
    let return_doc = Box::pin(pos_exchange::book(
        &exchange.quote,
        header.branch_id,
        header.pos_session_id,
    ))
    .await?;
    let amount = php::round(php::float(return_doc.refund_amount.clone()), 2);
    if (amount - exchange.amount()).abs() > 0.01 {
        return worth_changed(amount, exchange.amount());
    }
    let number = &return_doc.return_number;
    let split = json!({
        "method": PaymentMethod::EXCHANGE,
        "amount": amount,
        "reference": number,
        "note": format!(
            "Exchange: goods returned from {} ({number})",
            mixed::text(&exchange.quote["invoice_number"])
        ),
    });

    Ok((return_doc, split))
}

/// The new goods should cover everything that the returned ones are worth. The rest is given back in
/// cash when that was asked for, and approved for exactly this amount. Otherwise the sale is
/// refused. Returns who approved the cash.
async fn settle_shortfall(
    return_doc: &mut ReturnDoc,
    invoice: &Invoice,
    cash_back: Option<&mut CashBack>,
    ctx: &CheckoutContext,
    line_count: usize,
) -> laravel::Result<Option<String>> {
    let worth = php::round(php::float(return_doc.refund_amount.clone()), 2);
    let replacement = php::round(php::float(invoice.net_total.clone()), 2);
    let short = php::round(worth - replacement, 2).max(0.0);
    // The till's own total may be off by a cent for each line, too.
    let rounding = ctx.expected_net_total.map_or(0.0, |_| cents_of(line_count));
    let tolerance = rounding + 0.0001;

    let Some(cash_back) = cash_back else {
        if short > tolerance {
            return invalid(format!(
                "The replacement comes to {}, so {} more has to be bought to cover the {} the returned goods are worth.",
                money(replacement),
                money(short),
                money(worth)
            ));
        }

        return Ok(None);
    };
    if (short - cash_back.amount).abs() > tolerance {
        return reject(
            CheckoutRejected::EXCHANGE_CASH_BACK,
            format!(
                "The cash to give back on this exchange is now {}, not the {} that was approved.",
                money(short),
                money(cash_back.amount)
            ),
        );
    }
    if short < 0.01 {
        return Ok(None);
    }
    let Some(session) = ctx.session.as_ref().filter(|_| !ctx.is_detached()) else {
        return reject(
            CheckoutRejected::SESSION,
            "Cash back on an exchange comes out of the drawer, so it needs an open till shift.",
        );
    };
    pos_exchange::give_cash_back(return_doc, session, short).await?;

    let Some(password) = &mut cash_back.password else {
        return Ok(Some(ctx.user.name.clone()));
    };
    approval_passwords::mark_used(password).await?;
    let mut context = approval_passwords::audit_context(password).await?;
    context["purpose"] = approval_passwords::purpose_label(approval_passwords::POS_EXCHANGE_CASH_BACK).into();
    context["amount"] = php::float_to_string(short).into();
    audit_log::record_with(
        "approval_password.used",
        &*return_doc,
        context,
        Some(ctx.user.id),
        Some("Approved cash back on an exchange."),
    )
    .await?;
    let holder: Option<User> = lazy::one(password.user.try_loaded(), password.user_id).await?;

    Ok(holder.map(|holder| holder.name))
}

/// Opens a lot for each product that never had one at this branch, where stock may go below zero,
/// and points its lines at it. It comes first, so that the discount check reads the lot's price
/// levels, and a changed price has a lot to go to.
///
/// A quotation always sells into negative stock. Its price is the lot's when the product has none.
async fn open_missing_lots(
    lines: &mut [Value],
    ctx: &CheckoutContext,
    quoted_prices: Option<&BTreeMap<usize, f64>>,
) -> laravel::Result<()> {
    if quoted_prices.is_none() && !pos_settings::allow_negative_stock().await? {
        return Ok(());
    }
    let without_lot = |line: &Value| {
        let is_goods = truthy(&line["product_id"])
            && !["product_bundle_id", "_bundle_id", "is_unlisted", "batch_id"]
                .iter()
                .any(|field| truthy(&line[*field]));

        mixed::id(&line["product_id"]).filter(|_| is_goods)
    };

    let mut product_ids = Vec::new();
    let mut quoted_price_of = HashMap::new();
    for (index, line) in lines.iter().enumerate() {
        if let Some(product_id) = without_lot(line) {
            product_ids.push(product_id);
            if let Some(price) = quoted_prices.and_then(|prices| prices.get(&index)) {
                quoted_price_of.entry(product_id).or_insert(*price);
            }
        }
    }

    let mut opened = HashMap::new();
    for product_id in negative_stock_lots::products_without_lots(&product_ids, ctx.branch_id).await? {
        let fallback = quoted_price_of.get(&product_id).copied();
        let lot = negative_stock_lots::lot_for(product_id, ctx.branch_id, true, fallback).await?;
        if let Some(lot) = lot.filter(|lot| lot.id != 0)
            && lot.is_active().await?
        {
            opened.insert(product_id, lot.id);
        }
    }
    for line in lines {
        if let Some(lot_id) = without_lot(line).and_then(|product_id| opened.get(&product_id)) {
            line["batch_id"] = json!(lot_id);
        }
    }

    Ok(())
}

/// A lot's own prices, to put back after a sale that borrowed another price for it.
struct Borrowed {
    lot_id: u64,
    sale_price: Option<Decimal>,
    discount_limit_price: Option<Decimal>,
    updated_by: Option<u64>,
}

struct PriceChange {
    key: String,
    product: Product,
    lots: Vec<StockBatch>,
    price: f64,
    /// Only this sale gets the price.
    sale_only: bool,
    is_batch: bool,
}

/// Saves the prices that the cashier changed to their lots, in the sale's own transaction. The sale
/// then reads them there, like any other price.
async fn change_prices(lines: &[Value], ctx: &CheckoutContext, for_quotation: bool) -> laravel::Result<Vec<Borrowed>> {
    let allow_negative_stock = for_quotation || pos_settings::allow_negative_stock().await?;
    let mut changes: Vec<PriceChange> = Vec::new();
    for line in lines.iter().filter(|line| truthy(&line["_pos_price_override"])) {
        approve_price_change(line, ctx).await?;

        let sent = mixed::float(&line["unit_price"]);
        let new_price = php::round(sent, 2);
        let is_valid = (0.01..=99_999_999.99).contains(&new_price) && (sent - new_price).abs() < 0.0001;
        let Some(product_id) = mixed::id(&line["product_id"]).filter(|_| is_valid) else {
            return invalid("A product price must be between 0.01 and 99,999,999.99.");
        };
        let Some(product) = Product::scoped().await?.find(product_id).await? else {
            return invalid("The product for a price edit no longer exists.");
        };
        let is_batch = product.tracking().await?.is_batch_tracked;
        let lot_id = mixed::id(&line["batch_id"]);
        if is_batch && lot_id.is_none() {
            return invalid("Select a batch before editing its price.");
        }

        let sale_only = truthy(&line["_pos_price_sale_only"]);
        let target = if is_batch {
            format!("batch:{}", lot_id.unwrap_or(0))
        } else {
            format!("product:{product_id}")
        };
        let key = if sale_only { format!("{target}:sale") } else { target };
        if let Some(known) = changes.iter().find(|change| change.key == key) {
            if (known.price - new_price).abs() >= 0.005 {
                return invalid("The same product or batch has conflicting prices in this cart.");
            }
            continue;
        }

        let mut lots = StockBatch::everywhere()
            .await?
            .filter(StockBatch::branch_id.eq(ctx.branch_id))
            .filter(StockBatch::product_id.eq(product_id))
            .filter(StockBatch::active().await?);
        if let Some(lot_id) = lot_id.filter(|_| is_batch) {
            lots = lots.filter(StockBatch::id.eq(lot_id));
        }
        let lots = lots.lock_for_update().get().await?;
        let on_hand: f64 = lots.iter().map(|lot| php::float(lot.available_quantity.clone())).sum();
        if lots.is_empty() || (!allow_negative_stock && on_hand <= 0.0) || (is_batch && lots.len() != 1) {
            return invalid("The selected stock batch is not available at this branch.");
        }

        changes.push(PriceChange {
            key,
            product,
            lots,
            price: new_price,
            sale_only,
            is_batch,
        });
    }

    let mut borrowed = Vec::new();
    for change in changes {
        save_price(change, ctx, &mut borrowed).await?;
    }

    Ok(borrowed)
}

async fn approve_price_change(line: &Value, ctx: &CheckoutContext) -> laravel::Result<()> {
    if !ctx.user.has_permission_to("pos.edit_price").await? {
        return reject(
            CheckoutRejected::PERMISSION,
            "You do not have permission to edit POS unit prices.",
        );
    }
    if !approval_passwords::enabled().await? {
        return Ok(());
    }

    let purpose = approval_passwords::POS_PRICE_CHANGE;
    let approver = approval_passwords::approver_for(purpose, &mixed::text(&line["price_approval_password"]), None)
        .await
        .map_err(rejected_as(CheckoutRejected::PRICE_CHANGE_APPROVAL))?;
    let Some(mut approver) = approver else {
        return reject(
            CheckoutRejected::PRICE_CHANGE_APPROVAL,
            "Enter a valid 4-digit Price Change approval password.",
        );
    };
    approval_passwords::mark_used(&mut approver).await?;
    let mut context = approval_passwords::audit_context(&approver).await?;
    context["purpose"] = approval_passwords::purpose_label(purpose).into();
    audit_log::record_with(
        "approval_password.used",
        audit_log::Subject::NONE,
        context,
        Some(ctx.user.id),
        Some("Approved a POS unit price change."),
    )
    .await?;

    Ok(())
}

async fn save_price(change: PriceChange, ctx: &CheckoutContext, borrowed: &mut Vec<Borrowed>) -> laravel::Result<()> {
    let PriceChange {
        product,
        lots,
        price: new_price,
        ..
    } = change;
    let first_id = lots.first().map(|lot| lot.id);
    let previous = lots.first().and_then(|lot| lot.sale_price.clone());
    let levels = if discount_limits::enabled().await? {
        discount_limits::for_lots(&lots).await?
    } else {
        HashMap::new()
    };

    let mut repriced = 0;
    for mut lot in lots {
        let old_price = lot.sale_price.clone().map_or(0.0, php::float);
        if (old_price - new_price).abs() < 0.005 {
            continue;
        }
        // A lowered price keeps the limit that it had. Worked out from the lower price, the limit
        // would come down too, and a cashier could walk a price down one sale at a time.
        let limit = levels.get(&lot.id).and_then(|levels| levels.limit);
        let kept_limit = limit.filter(|_| lot.discount_limit_price.is_none() && new_price < old_price);

        if change.sale_only && !borrowed.iter().any(|known| known.lot_id == lot.id) {
            borrowed.push(Borrowed {
                lot_id: lot.id,
                sale_price: lot.sale_price.clone(),
                discount_limit_price: lot.discount_limit_price.clone(),
                updated_by: lot.updated_by,
            });
        }
        let discount_limit_price = match kept_limit {
            Some(limit) => Some(price(limit)?),
            None => lot.discount_limit_price.clone(),
        };
        update!(lot {
            sale_price: Some(price(new_price)?),
            updated_by: Some(ctx.user.id),
            discount_limit_price,
        })
        .await?;
        repriced += 1;
    }
    if repriced == 0 || change.sale_only {
        return Ok(());
    }

    audit_log::record_with(
        "product.price_updated",
        &product,
        json!({
            "name": product.name,
            "code": product.sku,
            "from": previous.map(|price| price.with_scale(2).to_string()),
            "to": new_price,
            "branch_id": ctx.branch_id,
            "batch_id": first_id.filter(|_| change.is_batch),
            "lots_repriced": repriced,
            "source": "pos_checkout",
        }),
        Some(ctx.user.id),
        None,
    )
    .await?;

    Ok(())
}

async fn restore_lot_prices(borrowed: Vec<Borrowed>) -> laravel::Result<()> {
    for lot in borrowed {
        shared::table("stock_batches")
            .filter(col("id").eq(lot.lot_id))
            .update(stamps::touch(values! {
                sale_price: lot.sale_price,
                discount_limit_price: lot.discount_limit_price,
                updated_by: lot.updated_by,
            }))
            .await?;
    }

    Ok(())
}

/// Credits the sale to its employees. Each row keeps today's commission rate, so a later change of
/// the rate doesn't change what this sale earned.
async fn credit_employees(invoice: &Invoice, employee_ids: &[u64]) -> laravel::Result<()> {
    if employee_ids.is_empty() {
        return Ok(());
    }
    let rate = pos_settings::employee_commission_rate().await?;
    let now = clock::now();
    let rows: Vec<_> = employee_ids
        .iter()
        .map(|employee_id| {
            values! {
                invoice_id: invoice.id,
                employee_id: *employee_id,
                tenant_id: invoice.tenant_id,
                contributor_count: employee_ids.len() as u64,
                commission_rate: rate,
                created_at: now,
                updated_at: now,
            }
        })
        .collect();
    shared::table("invoice_employees").insert(rows).await?;

    Ok(())
}

/// The customer left with a receipt that says what they still owe. When the invoice would say
/// something else, such as when a credit note was spent elsewhere meanwhile, the sale is refused.
fn assert_balance(invoice: &Invoice, expected: f64, line_count: usize) -> laravel::Result<()> {
    let balance = php::round(php::float(invoice.balance.clone()), 2);
    let shown = php::round(expected, 2);
    if (balance - shown).abs() <= cents_of(line_count) + 0.0001 {
        return Ok(());
    }

    let message = if balance > expected {
        format!(
            "The receipt shows {} left owing, but the customer's credit notes or credit now cover less, so {} would \
             be owing.",
            money(expected),
            money(balance)
        )
    } else {
        format!(
            "The receipt shows {} left owing, but the server would leave {}.",
            money(expected),
            money(balance)
        )
    };

    Err(CheckoutRejected::because(CheckoutRejected::CREDIT, message)
        .with_context(json!({ "server_balance": balance, "expected_balance": shown }))
        .into())
}

/// A cent for each line, which is how far rounding can move a total.
fn cents_of(line_count: usize) -> f64 {
    0.01 * line_count.max(1) as f64
}

fn money(amount: f64) -> String {
    php::number_format(amount, 2)
}
