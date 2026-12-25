//! Creates an invoice: its totals, its stock, its payments and its points, all or nothing.

use std::collections::BTreeMap;

use laravel::model::create;
use laravel::time::civil::DateTime;
use serde::Deserialize;
use serde_json::{Value, json};

use super::lines::{LineTotals, SaleLine};
use super::pricing::{LotRules, attach_deals, set_quoted_prices, with_lot_prices};
use super::selling::{SaleRules, sell_line};
use super::{refresh, refuse, status_id};
use crate::models::catalog::ProductBundle;
use crate::models::customers::Customer;
use crate::models::lookups::{PaymentMethod, Status};
use crate::models::sales::Invoice;
use crate::models::vouchers::Voucher;
use crate::pos::{CheckoutRejected, DiscountLimitCheck};
use crate::stock_columns::price;
use crate::support::{lazy, mixed, php, shared};
use crate::tenancy::Scoped;
use crate::{
    audit_log, cart_discount_service, cash_movement_service, customer_credit_limit_service, document_number_service,
    invoice_cost_service, loyalty_service, payment_service, pos_settings, vat_settings, voucher_service,
};

/// What a sale has besides its lines.
#[derive(Clone, Debug, Default, Deserialize)]
#[serde(default)]
pub struct InvoiceHeader {
    /// `till` or `sales`.
    pub channel: String,
    pub branch_id: u64,
    pub customer_id: Option<u64>,
    pub delivery_address_id: Option<u64>,
    pub till_id: Option<u64>,
    pub pos_session_id: Option<u64>,
    pub amended_from_invoice_id: Option<u64>,
    pub sales_rep_id: Option<u64>,
    pub note: Option<String>,
    /// The discount on the bill.
    pub discount: f64,
    pub voucher_codes: Vec<String>,
    pub redeem_points: f64,
    /// The id that the till made for the sale, which makes posting it twice safe.
    pub uuid: Option<String>,
    pub physical_reference: Option<String>,
    pub offline_reference: Option<String>,
    /// When the till made the sale, if that was earlier.
    pub offline_sold_at: Option<DateTime>,
    /// The total that the cashier quoted. The sale is refused when the real one differs.
    pub expected_net_total: Option<f64>,
    /// A manager approved the sale, so its lines may take any lot.
    pub allow_lot_override: bool,
    /// A manager approved going over the customer's credit limit.
    pub allow_over_credit_limit: bool,
    /// The bill sells gift vouchers, which sell at their value and earn no points.
    pub gift_voucher_sale: bool,
}

/// What is taken off a sale besides the discounts of its lines.
#[derive(Default)]
struct BillDiscounts {
    vouchers: Vec<Voucher>,
    voucher_total: f64,
    cart_rule: Option<String>,
    cart_rule_amount: f64,
    points: f64,
    points_amount: f64,
}

/// Sells the lines, paid with `splits`. `discount_check` holds a till's manual discounts to the
/// price levels of the goods.
pub async fn create(
    header: &InvoiceHeader,
    lines: &[Value],
    splits: &[Value],
    discount_check: Option<&mut DiscountLimitCheck>,
) -> laravel::Result<Invoice> {
    sell(header, lines, None, splits, discount_check).await
}

/// Sells a quotation at the till, after it was locked and checked. A line with a price in
/// `quoted_prices`, by its place, sells at that price and gets no deal. The sale gets no cart-value
/// rule, and may take stock below zero whatever the workspace allows.
pub async fn create_for_quotation(
    header: &InvoiceHeader,
    lines: &[Value],
    quoted_prices: &BTreeMap<usize, f64>,
    splits: &[Value],
    discount_check: Option<&mut DiscountLimitCheck>,
) -> laravel::Result<Invoice> {
    sell(header, lines, Some(quoted_prices), splits, discount_check).await
}

async fn sell(
    header: &InvoiceHeader,
    lines: &[Value],
    quoted_prices: Option<&BTreeMap<usize, f64>>,
    splits: &[Value],
    discount_check: Option<&mut DiscountLimitCheck>,
) -> laravel::Result<Invoice> {
    shared::transaction(async |_| {
        let allow_negative_stock = quoted_prices.is_some() || pos_settings::allow_negative_stock().await?;
        let vat_enabled = vat_settings::enabled().await?;
        let lines = priced_lines(header, lines, quoted_prices, allow_negative_stock).await?;

        // The subtotal is before any discount, and `discount` is all of them together.
        let mut totals = Vec::with_capacity(lines.len());
        for line in &lines {
            totals.push(line.totals(vat_enabled).await?);
        }
        let sum = |part: fn(&LineTotals) -> f64| totals.iter().map(part).sum::<f64>();
        let subtotal = sum(|line| line.gross_total);
        let line_discounts = totals.iter().fold(0.0, |total, line| {
            total + (line.discount_amount + line.deal_discount_amount)
        });
        let vat_total = sum(|line| line.vat_amount);
        let net_subtotal = php::round(subtotal - line_discounts, 2);

        // Before an invoice, a stock movement or a payment exists.
        if let Some(check) = discount_check {
            check.assert_allowed(&lines, &totals, header.discount).await?;
        }

        let eligible = net_subtotal + vat_total;
        let off = bill_discounts(header, eligible, quoted_prices.is_some()).await?;
        let discount = header.discount + off.voucher_total + off.cart_rule_amount + off.points_amount + line_discounts;
        let net_total = (subtotal - discount + vat_total).max(0.0);

        let mut splits = splits.to_vec();
        cap_exchange(&mut splits, net_total);
        if let Some(expected) = header.expected_net_total {
            assert_quoted_total(&lines, net_total, expected).await?;
            settle_rounding(&mut splits, net_total, lines.len());
        }

        // Nothing is left to pay when discounts cover the whole sale.
        let payment_status = if net_total <= 0.001 {
            Status::PAID
        } else {
            Status::UNPAID
        };
        let mut invoice = create!(Invoice {
            // The model makes one when it's empty.
            uuid: header.uuid.clone().unwrap_or_default(),
            invoice_number: document_number_service::next("invoice").await?,
            physical_reference: header.physical_reference.clone(),
            offline_reference: header.offline_reference.clone(),
            offline_sold_at: header.offline_sold_at,
            branch_id: header.branch_id,
            customer_id: header.customer_id,
            delivery_address_id: header.delivery_address_id,
            till_id: header.till_id,
            pos_session_id: header.pos_session_id,
            amended_from_invoice_id: header.amended_from_invoice_id,
            sales_rep_id: header.sales_rep_id,
            channel: header.channel.clone(),
            order_status_id: status_id(Status::CTX_INVOICE_ORDER, Status::INVOICED).await?,
            payment_status_id: status_id(Status::CTX_INVOICE_PAYMENT, payment_status).await?,
            subtotal: price(subtotal)?,
            vat_total: price(vat_total)?,
            total: price(subtotal + vat_total)?,
            discount: price(discount)?,
            cart_discount_amount: price(off.cart_rule_amount)?,
            cart_discount_name: off.cart_rule.clone(),
            net_total: price(net_total)?,
            invoice_payable: price(net_total)?,
            paid_amount: price(0.0)?,
            balance: price(net_total)?,
            note: header.note.clone(),
            is_ta_invoice: false,
        })
        .await?;

        let is_till = header.channel == "till";
        let rules = SaleRules {
            branch_id: header.branch_id,
            enforce_lot_stock: is_till,
            allow_negative_stock,
            vat_enabled,
        };
        for line in &lines {
            Box::pin(sell_line(line, &invoice, rules)).await?;
        }

        let customer: Option<Customer> = lazy::one_with_trashed(None, invoice.customer_id).await?;
        apply_vouchers(off.vouchers, off.voucher_total, eligible, &invoice).await?;
        if let Some(customer) = customer.as_ref().filter(|_| off.points > 0.0) {
            Box::pin(loyalty_service::redeem(customer, off.points, Some(&invoice))).await?;
        }
        if !splits.is_empty() {
            refresh(&mut invoice).await?;
            Box::pin(payment_service::settle_invoice(&mut invoice, &splits)).await?;
            refresh(&mut invoice).await?;

            // Only the cash enters the drawer. The splits were taken exactly as they are here.
            let cash = splits
                .iter()
                .filter(|split| split["method"] == PaymentMethod::CASH)
                .map(|split| mixed::float(&split["amount"]))
                .sum();
            cash_movement_service::record_sale_cash(&invoice, cash).await?;
        }

        // The balance is only known now. A refusal rolls back the whole sale.
        if !header.allow_over_credit_limit {
            let balance = php::float(invoice.balance.clone());
            customer_credit_limit_service::assert_within_limit(customer.as_ref(), balance, is_till).await?;
        }
        if let Some(customer) = customer.as_ref().filter(|_| !header.gift_voucher_sale) {
            let saved = Invoice::unscoped().find_or_fail(invoice.id).await?;
            Box::pin(loyalty_service::earn(customer, &saved)).await?;
        }
        Box::pin(invoice_cost_service::capture_net_sales(&mut invoice)).await?;

        audit_log::record(
            "invoice.created",
            &invoice,
            json!({
                "reference": invoice.invoice_number,
                "channel": invoice.channel,
                "customer": customer.map(|customer| customer.business_name),
                "total": php::float_to_string(net_total),
            }),
        )
        .await?;

        Ok(invoice)
    })
    .await
}

async fn priced_lines(
    header: &InvoiceHeader,
    lines: &[Value],
    quoted_prices: Option<&BTreeMap<usize, f64>>,
    allow_negative_stock: bool,
) -> laravel::Result<Vec<SaleLine>> {
    let mut lines: Vec<SaleLine> = lines.iter().map(SaleLine::new).collect();
    for line in &mut lines {
        // Only a quotation marks a line as quoted.
        line.forget(&["_quoted_unit_price"]);
    }
    let rules = LotRules {
        allow_lot_override: header.allow_lot_override,
        allow_negative_stock,
        open_missing_lots: true,
    };
    let mut lines = Box::pin(with_lot_prices(lines, header.branch_id, rules)).await?;
    if let Some(prices) = quoted_prices {
        set_quoted_prices(&mut lines, prices);
    }
    attach_deals(&mut lines, header.offline_sold_at).await?;

    Ok(lines)
}

/// The vouchers, the "Spend & Save" rule and the points of a sale. `eligible` is what the lines
/// leave, with VAT.
async fn bill_discounts(header: &InvoiceHeader, eligible: f64, is_quotation: bool) -> laravel::Result<BillDiscounts> {
    let mut off = BillDiscounts::default();

    let mut codes: Vec<&String> = Vec::new();
    for code in &header.voucher_codes {
        if !php::empty(Some(code)) && !codes.contains(&code) {
            codes.push(code);
        }
    }
    for code in codes {
        let voucher = voucher_service::validate(code, header.customer_id, Some(header.branch_id), eligible).await?;
        off.vouchers.push(voucher);
    }
    if off.vouchers.len() > 1 && off.vouchers.iter().any(|voucher| !voucher.is_stackable) {
        return refuse("Only one non-stackable voucher can be applied per invoice.");
    }
    for voucher in &off.vouchers {
        off.voucher_total += voucher_service::compute_discount(voucher, eligible - off.voucher_total).await?;
    }

    if !is_quotation
        && !header.gift_voucher_sale
        && let Some(rule) = cart_discount_service::best_rule(eligible).await?
    {
        off.cart_rule_amount = cart_discount_service::compute_discount(&rule, eligible).await?;
        off.cart_rule = Some(rule.name);
    }

    if header.redeem_points > 0.0 {
        let Some(program) = loyalty_service::active_program().await? else {
            return refuse("No active loyalty program to redeem points against.");
        };
        let rate = php::float(program.redemption_rate.clone());
        off.points = header.redeem_points;
        off.points_amount = php::round(off.points / rate, 2);
        // Points never pay more than what is still owed, and the rest of them isn't spent.
        let owed = (eligible - header.discount - off.voucher_total - off.cart_rule_amount).max(0.0);
        if off.points_amount > owed + 0.001 {
            off.points_amount = php::round(owed, 2);
            off.points = php::round(off.points_amount * rate, 2);
        }
        if off.points < php::float(program.minimum_points_to_redeem.clone()) {
            off.points = 0.0;
            off.points_amount = 0.0;
        }
    }

    Ok(off)
}

async fn apply_vouchers(
    vouchers: Vec<Voucher>,
    voucher_total: f64,
    eligible: f64,
    invoice: &Invoice,
) -> laravel::Result<()> {
    let mut remaining = voucher_total;
    for mut voucher in vouchers {
        let amount = voucher_service::compute_discount(&voucher, eligible)
            .await?
            .min(remaining);
        if amount > 0.001 {
            Box::pin(voucher_service::apply(&mut voucher, invoice, php::round(amount, 2))).await?;
            remaining -= amount;
        }
    }

    Ok(())
}

/// Goods returned in an exchange pay for the new ones and no more. The till settles the rest of
/// what they are worth.
fn cap_exchange(splits: &mut Vec<Value>, net_total: f64) {
    let is_exchange = |split: &Value| split["method"] == PaymentMethod::EXCHANGE;
    for split in splits.iter_mut().filter(|split| is_exchange(split)) {
        split["amount"] = mixed::float(&split["amount"]).min(php::round(net_total, 2)).into();
    }
    splits.retain(|split| !is_exchange(split) || mixed::float(&split["amount"]) >= 0.01);
}

/// A cent for each line may go to rounding. More is a real change of price.
fn tolerance(line_count: usize) -> f64 {
    0.01 * line_count.max(1) as f64
}

/// Refuses a sale whose total isn't the one that the customer was quoted and paid, instead of
/// booking another amount than their receipt shows.
async fn assert_quoted_total(lines: &[SaleLine], net_total: f64, expected: f64) -> laravel::Result<()> {
    let expected = php::round(expected, 2);
    if (php::round(net_total, 2) - expected).abs() <= tolerance(lines.len()) + 0.0001 {
        return Ok(());
    }

    // What each line would sell at, so that the till can correct its prices.
    let mut current = Vec::with_capacity(lines.len());
    for line in lines {
        let price = if line.has("product_bundle_id") {
            let id = line.id("product_bundle_id");
            php::float(ProductBundle::scoped().await?.find_or_fail(id).await?.sale_price)
        } else {
            line.float("unit_price")
        };
        current.push(json!({ "price": price, "batch_id": line.get("batch_id"), "deal_id": line.get("deal_id") }));
    }

    Err(CheckoutRejected::because(
        CheckoutRejected::PRICE_CHANGED,
        format!(
            "The system total {} differs from the {} quoted at the till.",
            php::number_format(net_total, 2),
            php::number_format(expected, 2)
        ),
    )
    .with_context(json!({
        "server_total": php::round(net_total, 2),
        "expected_total": expected,
        "lines": current,
    }))
    .into())
}

/// The customer paid what they were quoted, which may be some cents from the total. The last
/// payment takes the difference, or it would be refused as too much, or leave a balance that nobody
/// owes. A payment with credit doesn't: it would spend more or less of a credit note.
fn settle_rounding(splits: &mut Vec<Value>, net_total: f64, line_count: usize) {
    let paid: f64 = splits.iter().map(|split| mixed::float(&split["amount"])).sum();
    let gap = php::round(net_total, 2) - php::round(paid, 2);
    if gap.abs() <= 0.0001 || gap.abs() > tolerance(line_count) + 0.0001 {
        return;
    }
    let Some(last) = splits
        .iter()
        .rposition(|split| split["method"] != PaymentMethod::CREDIT)
    else {
        return;
    };

    let adjusted = php::round(mixed::float(&splits[last]["amount"]) + gap, 2);
    if adjusted >= 0.01 {
        splits[last]["amount"] = adjusted.into();
    } else {
        splits.remove(last);
    }
}
