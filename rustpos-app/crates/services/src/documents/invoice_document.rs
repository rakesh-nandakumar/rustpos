//! Port of `App\Support\Invoice\InvoiceDocument`: a printable invoice in the one shape that both
//! paper layouts render from.
//!
//! Money is read from the stored invoice, not recalculated: VAT is fixed on the line totals
//! before the invoice-level discount is taken off.

use serde::{Deserialize, Serialize};
use laravel::time::civil::DateTime;
use serde_json::{Value, json};

use super::invoice_barcode;
use super::invoice_business::{BranchRow, InvoiceBusiness};
use super::invoice_document_line::{self as document_line, InvoiceDocumentLine, trimmed_number};
use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::customers::{Customer, DeliveryAddress};
use crate::models::geo::City;
use crate::models::lookups::{LoyaltyTransactionType, PaymentMethod, Status};
use crate::models::loyalty::{CustomerLoyaltyBalance, LoyaltyPointTransaction, LoyaltyProgram, LoyaltyTier};
use crate::models::people::Employee;
use crate::models::returns::{ReturnDoc, ReturnItem};
use crate::models::sales::{Invoice, InvoiceItem, Till, Transaction, TransactionClaim};
use crate::models::vouchers::{Voucher, VoucherRedemption};
use crate::support::{clock, json as php_json, php, shared};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;

/// The printed customer. A walk-in has only a name and `isRegistered`.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct CustomerBlock {
    pub name: Option<String>,
    pub phone: Option<String>,
    pub email: Option<String>,
    pub nic: Option<String>,
    pub address: Option<String>,
    pub delivery_address: Option<String>,
    pub is_registered: bool,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct MetaBlock {
    pub branch: Option<String>,
    pub branch_address: Option<String>,
    pub branch_phone: Option<String>,
    pub channel: Option<String>,
    pub till: Option<String>,
    pub rep: Option<String>,
    pub offline_reference: Option<String>,
    pub offline_sold_at: Option<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct VatGroup {
    pub rate: f64,
    pub base: f64,
    pub vat: f64,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct DiscountRow {
    pub label: String,
    pub amount: f64,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct PaymentRow {
    pub method: String,
    pub reference: Option<String>,
    pub amount: f64,
    pub status: Option<String>,
    pub pending: bool,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct LoyaltyBlock {
    pub earned: f64,
    pub balance: Option<f64>,
    pub tier: Option<String>,
    /// As `Y-m-d H:i:s`.
    pub expires_at: Option<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct EmployeeRow {
    pub name: String,
    /// The employee's number, or `0` for "General".
    pub id: Value,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct ExchangeItem {
    pub name: String,
    pub quantity: f64,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct ExchangeBlock {
    pub original_invoice: Option<String>,
    pub return_number: String,
    pub returned: Vec<ExchangeItem>,
    pub replacement: Vec<ExchangeItem>,
    pub amount: f64,
    pub replacement_total: f64,
    pub payable: f64,
    pub cash_back: f64,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct LineGroup {
    pub bundle: Option<String>,
    pub lines: Vec<InvoiceDocumentLine>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct DiscountDetail {
    pub name: String,
    pub discount_amount: f64,
    pub before_discount: f64,
    pub after_discount: f64,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct InvoiceDocument {
    pub business: InvoiceBusiness,
    pub number: String,
    pub physical_reference: Option<String>,
    pub issued_at: String,
    pub customer: CustomerBlock,
    pub meta: MetaBlock,
    pub lines: Vec<InvoiceDocumentLine>,
    pub vat_breakdown: Vec<VatGroup>,
    pub discount_breakdown: Vec<DiscountRow>,
    pub payments: Vec<PaymentRow>,
    pub gross_subtotal: f64,
    pub line_discount_total: f64,
    pub invoice_discount_total: f64,
    pub vat_total: f64,
    pub net_total: f64,
    pub paid_amount: f64,
    pub balance: f64,
    /// Cash handed over and returned, only on a cash overpayment.
    pub tendered_amount: Option<f64>,
    pub change_amount: Option<f64>,
    pub currency_symbol: String,
    pub note: Option<String>,
    pub is_sample: bool,
    pub payment_status: Option<String>,
    pub order_status: Option<String>,
    pub amended_from: Option<String>,
    pub loyalty: Option<LoyaltyBlock>,
    pub employees: Option<Vec<EmployeeRow>>,
    /// A till exchange. `None` for every other invoice.
    pub exchange: Option<ExchangeBlock>,
}

/// Build from a stored invoice. Relations are read with the scopes PHP applies to them.
pub async fn from_invoice(
    invoice: &Invoice,
    business: &InvoiceBusiness,
    currency_symbol: &str,
) -> laravel::Result<InvoiceDocument> {
    let mut lines = Vec::new();
    for item in InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await?
    {
        lines.push(document_line::from_item(&item).await?);
    }

    let gross_subtotal = php::float(invoice.subtotal.clone());
    let mut line_discount_total = 0.0;
    for line in &lines {
        line_discount_total += line.discount_amount;
    }

    // `invoices.discount` includes the line discounts, which each row already shows.
    let invoice_discount_total = php::round(php::float(invoice.discount.clone()) - line_discount_total, 2);
    let customer = match invoice.customer_id {
        Some(id) => Customer::with_trashed().await?.find(id).await?,
        None => None,
    };
    let loyalty_transactions = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::invoice_id.eq(invoice.id))
        .get()
        .await?;
    let amended_from = match invoice.amended_from_invoice_id {
        Some(id) => Invoice::with_trashed().await?.find(id).await?,
        None => None,
    };

    Ok(InvoiceDocument {
        business: business.clone(),
        number: invoice.invoice_number.clone(),
        physical_reference: invoice.physical_reference.clone(),
        issued_at: issued_at(invoice),
        customer: customer_block(invoice, customer.as_ref()).await?,
        meta: meta_block(invoice).await?,
        vat_breakdown: vat_breakdown(&lines),
        discount_breakdown: discount_breakdown(invoice, invoice_discount_total, &loyalty_transactions).await?,
        payments: payments(invoice).await?,
        gross_subtotal,
        line_discount_total: php::round(line_discount_total, 2),
        invoice_discount_total: invoice_discount_total.max(0.0),
        vat_total: php::float(invoice.vat_total.clone()),
        net_total: php::float(invoice.net_total.clone()),
        paid_amount: php::float(invoice.paid_amount.clone()),
        balance: php::float(invoice.balance.clone()),
        tendered_amount: invoice
            .tendered_amount
            .as_ref()
            .map(|amount| php::float(amount.clone())),
        change_amount: invoice.change_amount.as_ref().map(|amount| php::float(amount.clone())),
        currency_symbol: currency_symbol.to_owned(),
        note: invoice.note.clone(),
        is_sample: false,
        payment_status: status_name(invoice.payment_status_id).await?,
        order_status: status_name(invoice.order_status_id).await?,
        amended_from: amended_from.map(|invoice| invoice.invoice_number),
        loyalty: loyalty_block(customer.as_ref(), &loyalty_transactions).await?,
        employees: employee_block(invoice).await?,
        exchange: exchange_block(invoice, &lines).await,
        lines,
    })
}

async fn status_name(id: u64) -> laravel::Result<Option<String>> {
    Ok(Status::scoped().await?.find(id).await?.map(|status| status.name))
}

/// The exchange this sale was paid towards, from the return the checkout booked with it.
async fn exchange_block(invoice: &Invoice, lines: &[InvoiceDocumentLine]) -> Option<ExchangeBlock> {
    // A print must never be the thing that fails at the counter.
    read_exchange(invoice, lines).await.unwrap_or_default()
}

async fn read_exchange(invoice: &Invoice, lines: &[InvoiceDocumentLine]) -> laravel::Result<Option<ExchangeBlock>> {
    let found = ReturnDoc::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(ReturnDoc::exchange_invoice_id.eq(invoice.id))
    .first()
    .await?;
    let Some(found) = found else {
        return Ok(None);
    };

    let items = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::return_id.eq(found.id))
        .get()
        .await?;
    let mut original_invoice = None;
    if let Some(id) = items.first().and_then(|item| item.invoice_id) {
        original_invoice = Invoice::scoped()
            .await?
            .find(id)
            .await?
            .map(|invoice| invoice.invoice_number);
    }

    let mut returned = Vec::new();
    for item in &items {
        let sold = match item.invoice_item_id {
            Some(id) => InvoiceItem::scoped().await?.find(id).await?,
            None => None,
        };
        let name = match sold
            .map(|sold| sold.product_name)
            .filter(|name| !php::empty(Some(name)))
        {
            Some(name) => name,
            None => {
                let product = match item.product_id {
                    Some(id) => Product::with_trashed().await?.find(id).await?,
                    None => None,
                };
                product.map_or_else(|| "Item".into(), |product| product.name)
            }
        };
        returned.push(ExchangeItem {
            name,
            quantity: php::float(item.quantity.clone()),
        });
    }

    let amount = php::round(php::float(found.refund_amount.clone()), 2);
    let replacement_total = php::round(php::float(invoice.net_total.clone()), 2);

    Ok(Some(ExchangeBlock {
        original_invoice,
        return_number: found.return_number,
        returned,
        replacement: lines
            .iter()
            .map(|line| ExchangeItem {
                name: line.name.clone(),
                quantity: line.quantity,
            })
            .collect(),
        amount,
        replacement_total,
        payable: php::round((replacement_total - amount).max(0.0), 2),
        // What the replacement did not cover, given back in cash.
        cash_back: php::round(
            found
                .exchange_cash_back
                .as_ref()
                .map_or(0.0, |cash| php::float(cash.clone())),
            2,
        ),
    }))
}

/// Quantity as printed: no trailing zeros ("2", "1.5").
pub fn quantity_text(quantity: f64) -> String {
    trimmed_number(quantity, 3)
}

/// When the invoice was issued. A legacy invoice keyed in without a time prints the date alone.
pub fn issued_at(invoice: &Invoice) -> String {
    let Some(at) = invoice.created_at else {
        return String::new();
    };
    if invoice.is_legacy && at.strftime("%H:%M:%S").to_string() == "00:00:00" {
        return at.strftime("%d/%m/%Y").to_string();
    }

    at.strftime("%d/%m/%Y %H:%M").to_string()
}

async fn customer_block(invoice: &Invoice, customer: Option<&Customer>) -> laravel::Result<CustomerBlock> {
    let Some(customer) = customer else {
        return Ok(CustomerBlock {
            name: Some("Walk-in customer".into()),
            ..CustomerBlock::default()
        });
    };

    let city = match customer.city_id {
        Some(id) => City::scoped().await?.find(id).await?,
        None => None,
    };
    let address = [
        customer.street_line1.clone(),
        customer.street_line2.clone(),
        city.map(|city| city.name).or_else(|| customer.legacy_city.clone()),
    ]
    .into_iter()
    .flatten()
    .filter(|part| php::filled(Some(part)))
    .collect::<Vec<_>>()
    .join(", ");
    let delivery = match invoice.delivery_address_id {
        Some(id) => DeliveryAddress::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(CustomerBlock {
        name: Some(customer.business_name.clone()),
        phone: Some(customer.phone.clone()),
        email: customer.email.clone(),
        nic: customer.nic.clone(),
        address: (!address.is_empty()).then_some(address),
        delivery_address: delivery
            .map(|delivery| delivery.street_line1.clone())
            .and_then(Into::into),
        is_registered: true,
    })
}

async fn meta_block(invoice: &Invoice) -> laravel::Result<MetaBlock> {
    let branch = match invoice.branch_id {
        Some(id) => Branch::with_trashed().await?.find(id).await?,
        None => None,
    };
    let till = match invoice.till_id {
        Some(id) => Till::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(MetaBlock {
        branch: branch.as_ref().map(|branch| branch.name.clone()),
        branch_address: branch.as_ref().and_then(|branch| branch.address.clone()),
        branch_phone: branch.and_then(|branch| branch.phone),
        channel: Some(invoice.channel.clone()),
        till: till.map(|till| till.name),
        // PHP reads `rep->name`, a column that sales reps don't have.
        rep: None,
        // Only a sale that reached the server late carries these.
        offline_reference: invoice.offline_reference.clone(),
        offline_sold_at: invoice
            .offline_sold_at
            .map(|at| at.strftime("%d/%m/%Y %H:%M").to_string()),
    })
}

/// Tax grouped by rate, as a VAT invoice with more than one rate has to show it.
pub(super) fn vat_breakdown(lines: &[InvoiceDocumentLine]) -> Vec<VatGroup> {
    let mut groups: Vec<(String, VatGroup)> = Vec::new();
    for line in lines {
        let key = php::number_format_with(line.vat_rate, 2, ".", "");
        let index = groups.iter().position(|(known, _)| *known == key).unwrap_or_else(|| {
            groups.push((
                key,
                VatGroup {
                    rate: line.vat_rate,
                    base: 0.0,
                    vat: 0.0,
                },
            ));
            groups.len() - 1
        });
        groups[index].1.base += line.line_total;
        groups[index].1.vat += line.vat_amount;
    }

    let mut groups: Vec<VatGroup> = groups
        .into_iter()
        .map(|(_, group)| VatGroup {
            rate: group.rate,
            base: php::round(group.base, 2),
            vat: php::round(group.vat, 2),
        })
        .collect();
    groups.sort_by(|a, b| a.rate.total_cmp(&b.rate));

    groups
}

/// The single `discount` column split back into its sources.
async fn discount_breakdown(
    invoice: &Invoice,
    invoice_discount_total: f64,
    loyalty_transactions: &[LoyaltyPointTransaction],
) -> laravel::Result<Vec<DiscountRow>> {
    if invoice_discount_total <= 0.0 {
        return Ok(Vec::new());
    }

    let mut rows = Vec::new();
    let mut accounted = 0.0;

    let redemptions = VoucherRedemption::scoped()
        .await?
        .filter(VoucherRedemption::invoice_id.eq(invoice.id))
        .get()
        .await?;
    for redemption in redemptions {
        if redemption.is_reversed {
            continue;
        }
        let amount = php::float(redemption.redeemed_amount.clone());
        accounted += amount;
        let voucher = Voucher::scoped().await?.find(redemption.voucher_id).await?;
        rows.push(DiscountRow {
            label: format!("Voucher {}", voucher.map(|voucher| voucher.code).unwrap_or_default()),
            amount,
        });
    }

    for transaction in loyalty_transactions {
        // Redemptions are the negative rows; clawbacks are negative too but aren't discounts.
        if transaction.is_reversed || php::float(transaction.points.clone()) >= 0.0 {
            continue;
        }
        if type_code(transaction).await?.as_deref() == Some("clawback") {
            continue;
        }

        let points = php::float(transaction.points.clone()).abs();
        let program = LoyaltyProgram::scoped().await?.find(transaction.program_id).await?;
        let rate = program.map_or(0.0, |program| php::float(program.redemption_rate.clone()));
        // The ledger stores points, so the money is derived as the sale derived it.
        let amount = if rate > 0.0 { php::round(points / rate, 2) } else { 0.0 };
        if amount <= 0.0 {
            continue;
        }

        accounted += amount;
        rows.push(DiscountRow {
            label: format!("Loyalty points redeemed ({} pts)", trimmed_number(points, 2)),
            amount,
        });
    }

    // The cart-value rule's amounts are snapshots on the invoice.
    let cart_discount = php::float(invoice.cart_discount_amount.clone());
    if cart_discount > 0.0 {
        accounted += cart_discount;
        let name = invoice
            .cart_discount_name
            .as_deref()
            .filter(|name| !php::empty(Some(name)));
        rows.push(DiscountRow {
            label: format!(
                "Cart discount{}",
                name.map(|name| format!(" ({name})")).unwrap_or_default()
            ),
            amount: cart_discount,
        });
    }

    let remainder = php::round(invoice_discount_total - accounted, 2);
    if remainder > 0.0 {
        rows.push(DiscountRow {
            label: "Invoice discount".into(),
            amount: remainder,
        });
    }

    Ok(rows)
}

async fn type_code(transaction: &LoyaltyPointTransaction) -> laravel::Result<Option<String>> {
    let kind = LoyaltyTransactionType::scoped()
        .await?
        .find(transaction.loyalty_transaction_type_id)
        .await?;

    Ok(kind.map(|kind| kind.code))
}

async fn payments(invoice: &Invoice) -> laravel::Result<Vec<PaymentRow>> {
    let mut rows = Vec::new();
    let claims = TransactionClaim::scoped()
        .await?
        .filter(TransactionClaim::invoice_id.eq(invoice.id))
        .get()
        .await?;

    for claim in claims {
        // A transaction of another branch reads as none.
        let Some(transaction) = Transaction::with_trashed().await?.find(claim.transaction_id).await? else {
            continue;
        };

        let status = status_name(transaction.status_id).await?;
        let card = transaction
            .custom_fields
            .as_ref()
            .and_then(|fields| match fields.get("card_number")? {
                Value::String(text) => Some(text.clone()),
                Value::Number(number) => Some(number.to_string()),
                _ => None,
            });
        let reference = [
            transaction.reference.clone(),
            transaction
                .cheque_number
                .as_ref()
                .map(|number| format!("Cheque {number}")),
            transaction.cheque_bank.clone(),
            card.filter(|card| php::filled(Some(card)))
                .map(|card| format!("Card ****{card}")),
        ]
        .into_iter()
        .flatten()
        .filter(|part| php::filled(Some(part)))
        .collect::<Vec<_>>()
        .join(" · ");
        let method = PaymentMethod::scoped()
            .await?
            .find(transaction.payment_method_id)
            .await?;

        rows.push(PaymentRow {
            method: method.map_or_else(|| "Payment".into(), |method| method.name),
            reference: (!reference.is_empty()).then_some(reference),
            amount: php::float(claim.amount.clone()),
            // A cheque stays pending, and off the balance, until it clears.
            pending: status
                .as_ref()
                .is_some_and(|status| !["approved", "utilized"].contains(&status.to_ascii_lowercase().as_str())),
            status,
        });
    }

    Ok(rows)
}

/// Points earned, balance, tier and expiry, for a receipt.
async fn loyalty_block(
    customer: Option<&Customer>,
    transactions: &[LoyaltyPointTransaction],
) -> laravel::Result<Option<LoyaltyBlock>> {
    let Some(customer) = customer else {
        return Ok(None);
    };

    let mut earned_rows = Vec::new();
    for transaction in transactions {
        if !transaction.is_reversed
            && php::float(transaction.points.clone()) > 0.0
            && type_code(transaction).await?.as_deref() == Some(LoyaltyTransactionType::EARN)
        {
            earned_rows.push(transaction);
        }
    }
    if earned_rows.is_empty() {
        return Ok(None);
    }

    let mut block = LoyaltyBlock::default();
    for row in &earned_rows {
        block.earned += php::float(row.points.clone());
    }

    let balance = CustomerLoyaltyBalance::scoped()
        .await?
        .filter(CustomerLoyaltyBalance::customer_id.eq(customer.id))
        .first()
        .await?;
    if let Some(balance) = balance {
        block.balance = Some(php::float(balance.points_balance.clone()));
        if let Some(id) = balance.tier_id {
            block.tier = LoyaltyTier::scoped().await?.find(id).await?.map(|tier| tier.name);
        }
    }
    block.expires_at = earned_rows
        .iter()
        .filter_map(|row| row.expires_at)
        .min()
        .map(|date| format!("{} 00:00:00", date.strftime("%Y-%m-%d")));

    Ok(Some(block))
}

/// The employees who made the sale.
async fn employee_block(invoice: &Invoice) -> laravel::Result<Option<Vec<EmployeeRow>>> {
    let ids: Vec<u64> = shared::table("invoice_employees")
        .filter(laravel::db::col("invoice_id").eq(invoice.id))
        .pluck("employee_id")
        .await?;
    let found = Employee::scoped()
        .await?
        .filter(Employee::id.is_in(ids.clone()))
        .get()
        .await?;
    let employees: Vec<&Employee> = ids
        .iter()
        .filter_map(|id| found.iter().find(|employee| employee.id == *id))
        .collect();
    let commission_enabled = crate::pos_settings::employee_commission_enabled().await?;

    if employees.is_empty() {
        return Ok(commission_enabled.then(|| {
            vec![EmployeeRow {
                name: "General".into(),
                id: json!(0),
            }]
        }));
    }

    Ok(Some(
        employees
            .into_iter()
            .map(|employee| EmployeeRow {
                name: full_name(employee),
                id: json!(employee.employee_id),
            })
            .collect(),
    ))
}

/// `Employee::getFullNameAttribute()`.
fn full_name(employee: &Employee) -> String {
    [
        Some(&employee.first_name),
        employee.middle_name.as_ref(),
        employee.last_name.as_ref(),
    ]
    .into_iter()
    .flatten()
    .filter(|part| !php::empty(Some(part)))
    .map(String::as_str)
    .collect::<Vec<_>>()
    .join(" ")
    .trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
    .to_owned()
}

fn spell(number: i64) -> String {
    const UNITS: [&str; 20] = [
        "",
        "one",
        "two",
        "three",
        "four",
        "five",
        "six",
        "seven",
        "eight",
        "nine",
        "ten",
        "eleven",
        "twelve",
        "thirteen",
        "fourteen",
        "fifteen",
        "sixteen",
        "seventeen",
        "eighteen",
        "nineteen",
    ];
    const TENS: [&str; 10] = [
        "", "", "twenty", "thirty", "forty", "fifty", "sixty", "seventy", "eighty", "ninety",
    ];
    // Indian numbering: amounts in Sri Lanka are read in lakhs and crores.
    const SCALES: [(i64, &str); 4] = [
        (10_000_000, "crore"),
        (100_000, "lakh"),
        (1000, "thousand"),
        (100, "hundred"),
    ];

    if number == 0 {
        return "zero".into();
    }
    for (value, name) in SCALES {
        if number >= value {
            let remainder = number % value;
            let rest = if remainder > 0 {
                format!(" {}", spell(remainder))
            } else {
                String::new()
            };

            return format!("{} {name}{rest}", spell(number / value));
        }
    }
    // A negative total isn't a thing a sale can have; PHP has no word for it either.
    let Ok(number) = usize::try_from(number) else {
        return String::new();
    };
    if number < 20 {
        return UNITS[number].into();
    }
    let remainder = number % 10;
    let rest = if remainder > 0 {
        format!("-{}", UNITS[remainder])
    } else {
        String::new()
    };

    format!("{}{rest}", TENS.get(number / 10).copied().unwrap_or_default())
}

impl LoyaltyBlock {
    /// `json_encode($doc->loyalty)`, which some layouts print as it is. PHP writes the date as a
    /// moment in UTC there.
    fn to_json(&self) -> String {
        let mut shown = json!(self);
        let expires_at = self
            .expires_at
            .as_deref()
            .and_then(|at| at.parse::<DateTime>().ok())
            .map(clock::instant);
        shown["expires_at"] = json!(expires_at.map(|at| at.strftime("%Y-%m-%dT%H:%M:%S.000000Z").to_string()));

        php_json::encode(&shown)
    }
}

impl InvoiceDocument {
    /// What the print views read: `doc` with the answers of its methods in it, `groups`,
    /// `voucher_discounts`, `barcode`, and the letterhead's `contacts` and `reg`istration.
    pub fn view_data(&self) -> Value {
        let line = |line: &InvoiceDocumentLine| {
            let mut shown = json!(line);
            shown["discount_label"] = json!(line.discount_label());
            shown["has_discount"] = json!(line.has_discount());
            shown["quantity_label"] = json!(line.quantity_label());
            shown["trace_lines"] = json!(line.trace_lines());
            shown
        };
        let mut doc = json!(self);
        doc["lines"] = self.lines.iter().map(line).collect();
        doc["title"] = json!(self.title());
        doc["amount_in_words"] = json!(self.amount_in_words());
        doc["is_fully_paid"] = json!(self.is_fully_paid());
        doc["has_vat_breakdown"] = json!(self.has_vat_breakdown());
        doc["has_change_returned"] = json!(self.has_change_returned());
        doc["has_pending_tender"] = json!(self.has_pending_tender());
        doc["net_subtotal"] = json!(self.net_subtotal());
        doc["printed_branches"] = json!(self.printed_branches());
        doc["loyalty_json"] = json!(self.loyalty.as_ref().map(LoyaltyBlock::to_json));
        doc["business"]["display_name"] = json!(self.business.display_name(None));
        doc["business"]["monogram"] = json!(self.business.monogram(None));
        for side in ["returned", "replacement"] {
            let items = doc["exchange"].get_mut(side).and_then(Value::as_array_mut);
            for item in items.into_iter().flatten() {
                let quantity = item["quantity"].as_f64().unwrap_or_default();
                item["invoice_document_quantity_text"] = json!(quantity_text(quantity));
            }
        }
        let groups: Vec<Value> = self
            .grouped_lines()
            .iter()
            .map(|group| json!({ "bundle": group.bundle, "lines": group.lines.iter().map(line).collect::<Vec<_>>() }))
            .collect();

        let vouchers: Vec<&DiscountRow> = self
            .discount_breakdown
            .iter()
            .filter(|discount| discount.label.starts_with("Voucher "))
            .collect();

        json!({
            "doc": doc,
            "groups": groups,
            "voucher_discounts": vouchers,
            "barcode": self.barcode_svg(),
            "contacts": self.business.contact_lines(),
            "reg": self.business.registration_lines(),
        })
    }

    pub fn money(&self, amount: f64) -> String {
        format!("{} {}", self.currency_symbol, php::number_format(amount, 2))
    }

    /// The net total written out in words.
    pub fn amount_in_words(&self) -> String {
        let rupees = self.net_total.floor() as i64;
        let cents = php::round((self.net_total - rupees as f64) * 100.0, 0) as i64;

        let mut words = spell(rupees);
        if let Some(first) = words.get(..1) {
            words = first.to_ascii_uppercase() + &words[1..];
        }
        if cents > 0 {
            words.push_str(&format!(" and {} cents", spell(cents)));
        }

        words + " only"
    }

    /// Lines regrouped so that a bundle's parts print under one heading.
    pub fn grouped_lines(&self) -> Vec<LineGroup> {
        let mut groups: Vec<(String, LineGroup)> = Vec::new();
        for line in &self.lines {
            let key = line
                .bundle_group_key
                .clone()
                .unwrap_or_else(|| format!("line-{}", groups.len()));
            let index = groups.iter().position(|(known, _)| *known == key).unwrap_or_else(|| {
                let bundle = line.bundle_group_key.as_ref().and(line.bundle_name.clone());
                groups.push((
                    key,
                    LineGroup {
                        bundle,
                        lines: Vec::new(),
                    },
                ));
                groups.len() - 1
            });
            groups[index].1.lines.push(line.clone());
        }

        groups.into_iter().map(|(_, group)| group).collect()
    }

    pub fn net_subtotal(&self) -> f64 {
        php::round(self.gross_subtotal - self.line_discount_total, 2)
    }

    pub fn total_discount(&self) -> f64 {
        php::round(self.line_discount_total + self.invoice_discount_total, 2)
    }

    /// The lines that have a discount, before and after it.
    pub fn discount_details(&self) -> Vec<DiscountDetail> {
        self.lines
            .iter()
            .filter(|line| line.discount_amount > 0.001)
            .map(|line| DiscountDetail {
                name: line.name.clone(),
                discount_amount: line.discount_amount,
                before_discount: line.gross_total,
                after_discount: line.line_total,
            })
            .collect()
    }

    pub fn has_vat_breakdown(&self) -> bool {
        self.business.vat_enabled && !self.vat_breakdown.is_empty() && self.vat_total > 0.0
    }

    pub fn has_pending_tender(&self) -> bool {
        self.payments.iter().any(|payment| payment.pending)
    }

    /// Whether cash change was handed back.
    pub fn has_change_returned(&self) -> bool {
        self.change_amount.is_some_and(|change| change > 0.005)
    }

    pub fn is_fully_paid(&self) -> bool {
        self.balance <= 0.001
    }

    /// The letterhead's branch row for this invoice: only the branch the sale was made from.
    pub fn printed_branches(&self) -> Vec<BranchRow> {
        let Some(name) = self.meta.branch.as_ref().filter(|name| !name.is_empty()) else {
            return Vec::new();
        };
        let needle = |text: &str| {
            text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
                .to_ascii_lowercase()
        };
        let matches: Vec<BranchRow> = self
            .business
            .branches
            .iter()
            .filter(|branch| needle(branch.label.as_deref().unwrap_or_default()) == needle(name))
            .cloned()
            .collect();
        if !matches.is_empty() {
            return matches;
        }

        vec![BranchRow {
            label: Some(name.clone()),
            address: self.meta.branch_address.clone(),
            phone: self.meta.branch_phone.clone(),
        }]
    }

    /// A VAT-registered seller must head the document "Tax Invoice".
    pub fn title(&self) -> String {
        if self.business.vat_enabled && self.business.tax_registration_no.is_some() {
            "Tax Invoice".into()
        } else {
            "Invoice".into()
        }
    }

    /// The barcode of the invoice number, drawn inline.
    pub fn barcode_svg(&self) -> String {
        if php::blank(Some(&self.number)) {
            return String::new();
        }

        invoice_barcode::svg(Some(&self.number))
    }
}
