//! `App\Services\GrnPaymentService`: how a GRN is paid. A draft only keeps the details; confirming
//! the GRN records the supplier payments.

use serde_json::{Map, Value, json};

use crate::models::inventory::Grn;
use crate::models::lookups::PaymentMethod;
use crate::models::purchasing::SupplierPayment;
use crate::supplier_payment_service;
use crate::support::json::{numeric, truthy, values};
use crate::support::{exceptions, mixed, php};
use crate::tenancy::Scoped;

/// The payment methods that a GRN offers.
const METHODS: [&str; 4] = [
    PaymentMethod::CASH,
    PaymentMethod::CARD,
    PaymentMethod::BANK_TRANSFER,
    PaymentMethod::CHEQUE,
];

/// The fields that a split payment's row keeps.
const ROW_FIELDS: [&str; 6] = [
    "method",
    "amount",
    "reference",
    "cheque_number",
    "cheque_bank",
    "cheque_date",
];

const CHEQUE_FIELDS: [&str; 3] = ["cheque_number", "cheque_bank", "cheque_date"];

/// A checked part of the payment.
#[derive(Clone, Debug, PartialEq)]
pub struct Allocation {
    pub method: String,
    pub method_id: u64,
    pub cents: i64,
    pub reference: Option<String>,
    pub cheque_number: Option<String>,
    pub cheque_bank: Option<String>,
    pub cheque_date: Option<String>,
}

impl Allocation {
    /// The amount with two decimals, as PHP's array holds it.
    pub fn amount(&self) -> String {
        fixed(self.cents)
    }
}

/// What a draft stores of the form's payment fields, or `None` without a supplier or a method.
pub fn details_from_form(supplier_id: Option<u64>, data: &Value) -> laravel::Result<Option<Value>> {
    let kind = &data["payment_type"];
    if supplier_id.is_none_or(|id| id == 0) || mixed::blank(kind) {
        return Ok(None);
    }
    if kind == "split" {
        let rows: Vec<Value> = values(&data["payment_allocations"])
            .unwrap_or_default()
            .into_iter()
            .filter_map(Value::as_object)
            .map(|row| {
                row.iter()
                    .filter(|(field, _)| ROW_FIELDS.contains(&field.as_str()))
                    .map(|(field, value)| (field.clone(), value.clone()))
                    .collect::<Map<_, _>>()
                    .into()
            })
            .collect();

        return Ok(Some(json!({ "payment_type": "split", "payment_allocations": rows })));
    }
    let Some(method) = known_method(kind) else {
        return Err(unknown_method());
    };

    let mut details = json!({ "payment_type": method });
    if method == PaymentMethod::CHEQUE {
        for field in CHEQUE_FIELDS {
            if !mixed::blank(&data[field]) {
                details[field] = data[field].clone();
            }
        }
    } else if let Some(reference) = filled(&data["payment_reference"]) {
        details["payment_reference"] = reference.into();
    }

    Ok(Some(details))
}

pub fn form_state(details: Option<&Value>) -> Value {
    details
        .cloned()
        .unwrap_or_else(|| json!({ "payment_type": null, "payment_allocations": [] }))
}

/// The payments to show for a GRN: the recorded ones once it's confirmed, deleted ones included, and
/// what the draft plans before that.
pub async fn display_details(grn: &Grn) -> laravel::Result<Vec<Value>> {
    if grn.confirmed_at.is_some() {
        return recorded_payments(grn).await;
    }
    let details = grn.payment_details.as_ref().map_or(&Value::Null, |details| &details.0);
    if mixed::blank(&details["payment_type"]) {
        return Ok(Vec::new());
    }

    let rows = if details["payment_type"] == "split" {
        values(&details["payment_allocations"])
            .unwrap_or_default()
            .into_iter()
            .cloned()
            .collect()
    } else {
        let credits: f64 = grn
            .prn_credit_details
            .as_ref()
            .and_then(|credits| values(&credits.0))
            .unwrap_or_default()
            .iter()
            .map(|credit| mixed::float(&credit["amount"]))
            .sum();
        let amount = mixed::decimal(&grn.net_total).map(|net_total| (net_total - credits).max(0.0));

        vec![single_row(details, json!(amount))]
    };

    Ok(rows
        .iter()
        .map(|row| {
            let method = match row["method"].as_str() {
                Some(PaymentMethod::CASH) => "Cash",
                Some(PaymentMethod::CARD) => "Card",
                Some(PaymentMethod::BANK_TRANSFER) => "Bank transfer",
                Some(PaymentMethod::CHEQUE) => "Cheque",
                _ => "Unknown payment method",
            };

            json!({
                "method": method,
                "amount": row["amount"],
                "reference": row["reference"],
                "cheque_number": row["cheque_number"],
                "cheque_bank": row["cheque_bank"],
                "cheque_date": row["cheque_date"],
                "payment_number": null,
                "status": "Not posted",
            })
        })
        .collect())
}

async fn recorded_payments(grn: &Grn) -> laravel::Result<Vec<Value>> {
    let payments = SupplierPayment::with_trashed()
        .await?
        .filter(SupplierPayment::grn_id.eq(grn.id))
        .with(SupplierPayment::payment_method)
        .order_by(SupplierPayment::id.asc())
        .get()
        .await?;

    Ok(payments
        .iter()
        .map(|payment| {
            let status = if payment.deleted_at.is_some() {
                "Deleted"
            } else {
                SupplierPayment::STATUSES
                    .iter()
                    .find(|(status, _)| *status == payment.status)
                    .map_or(payment.status.as_str(), |(_, label)| label)
            };
            let method = payment.payment_method.as_ref();

            json!({
                "method": method.map_or("Unknown payment method", |method| &method.name),
                "amount": php::number_format_with(php::float(payment.amount.clone()), 2, ".", ""),
                "reference": payment.reference,
                "cheque_number": payment.cheque_number,
                "cheque_bank": payment.cheque_bank,
                "cheque_date": payment.cheque_date.map(|date| date.to_string()),
                "payment_number": payment.payment_number,
                "status": status,
            })
        })
        .collect())
}

/// Checks the payment of a GRN that is being confirmed. It must come to exactly what the supplier is
/// owed after `credit_cents` of purchase returns.
pub async fn allocations_for_confirmation(grn: &Grn, credit_cents: i64) -> laravel::Result<Vec<Allocation>> {
    let details = grn.payment_details.as_ref().map_or(&Value::Null, |details| &details.0);
    let kind = &details["payment_type"];
    if mixed::blank(kind) {
        return Ok(Vec::new());
    }
    if grn.supplier_id.is_none() {
        return Err(exceptions::invalid(
            "payment_type",
            "A supplier is required to record GRN payments.",
        ));
    }
    let is_split = kind == "split";
    if !is_split && known_method(kind).is_none() {
        return Err(unknown_method());
    }

    let total_cents = grn.supplier_payable_cents() - credit_cents;
    if total_cents == 0 {
        if is_split && truthy(&details["payment_allocations"]) {
            return Err(refused("No payment is needed when PRN credits cover the GRN total."));
        }

        return Ok(Vec::new());
    }
    if total_cents < 1 {
        return Err(exceptions::invalid(
            "payment_type",
            "The GRN must have a positive net purchase total before recording a payment.",
        ));
    }

    let rows = if is_split {
        let rows = values(&details["payment_allocations"]).unwrap_or_default();
        if rows.is_empty() {
            return Err(refused("Add at least one payment allocation."));
        }

        rows.into_iter().cloned().collect()
    } else {
        vec![single_row(details, fixed(total_cents).into())]
    };

    let mut allocations = Vec::with_capacity(rows.len());
    for row in &rows {
        allocations.push(allocation(row).await?);
    }
    if allocations.iter().map(|allocation| allocation.cents).sum::<i64>() != total_cents {
        return Err(refused(
            "Payment amounts must exactly equal the GRN total after PRN credits.",
        ));
    }

    Ok(allocations)
}

async fn allocation(row: &Value) -> laravel::Result<Allocation> {
    let Some(code) = known_method(&row["method"]) else {
        return Err(refused("Each payment allocation needs a valid payment method."));
    };
    let Some(amount) = numeric(&row["amount"]).filter(|amount| *amount > 0.0) else {
        return Err(refused("Each payment allocation must have a positive amount."));
    };
    let cents = php::round(amount * 100.0, 0);
    if (amount * 100.0 - cents).abs() > 0.0001 {
        return Err(refused("Payment allocations can have no more than two decimal places."));
    }

    let method = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::code.eq(code))
        .filter(PaymentMethod::is_active.eq(true))
        .first()
        .await?;
    let Some(method) = method else {
        return Err(refused("A selected payment method is no longer enabled."));
    };
    let reference = filled(&row["reference"]);
    if method.requires_reference && reference.is_none() {
        return Err(refused("A transaction reference is required for this payment method."));
    }

    Ok(Allocation {
        method: method.code,
        method_id: method.id,
        cents: cents as i64,
        reference,
        cheque_number: filled(&row["cheque_number"]),
        cheque_bank: filled(&row["cheque_bank"]),
        cheque_date: Some(&row["cheque_date"])
            .filter(|date| !mixed::blank(date))
            .map(mixed::text),
    })
}

/// What is paid already on receipt. A cheque isn't until it's cleared.
pub fn settled_amount(allocations: &[Allocation]) -> f64 {
    let cents: i64 = allocations
        .iter()
        .filter(|allocation| allocation.method != PaymentMethod::CHEQUE)
        .map(|allocation| allocation.cents)
        .sum();

    cents as f64 / 100.0
}

/// Records the checked payments of a GRN that was just confirmed, dated on the day of the GRN.
pub async fn create_for_confirmed_grn(grn: &Grn, allocations: &[Allocation]) -> laravel::Result<()> {
    if allocations.is_empty() {
        return Ok(());
    }
    if !grn.is_confirmed() || grn.supplier_id.is_none() {
        return Err(refused(
            "Payments can only be recorded for a confirmed GRN with a supplier.",
        ));
    }
    let Some(date) = grn.grn_date else {
        return Err(exceptions::exception(
            "Error",
            "Call to a member function toDateString() on null",
        ));
    };

    for allocation in allocations {
        let is_cheque = allocation.method == PaymentMethod::CHEQUE;
        let data = json!({
            "supplier_id": grn.supplier_id,
            "branch_id": grn.branch_id,
            "payment_method_id": allocation.method_id,
            "amount": allocation.amount(),
            "payment_date": date.to_string(),
            "status": if is_cheque { "pending" } else { "paid" },
            "settled_date": (!is_cheque).then(|| date.to_string()),
            "reference": allocation.reference,
            "invoice_reference": grn.grn_number,
            "cheque_number": allocation.cheque_number,
            "cheque_bank": allocation.cheque_bank,
            "cheque_date": allocation.cheque_date,
            "notes": format!("Recorded from GRN {}.", grn.grn_number),
        });
        supplier_payment_service::create_from_grn(grn, &data).await?;
    }

    Ok(())
}

/// The one row of a payment that isn't split.
fn single_row(details: &Value, amount: Value) -> Value {
    json!({
        "method": details["payment_type"],
        "amount": amount,
        "reference": details["payment_reference"],
        "cheque_number": details["cheque_number"],
        "cheque_bank": details["cheque_bank"],
        "cheque_date": details["cheque_date"],
    })
}

fn known_method(method: &Value) -> Option<&'static str> {
    METHODS.into_iter().find(|known| method == known)
}

/// The trimmed text of a field that has one.
fn filled(value: &Value) -> Option<String> {
    (!mixed::blank(value)).then(|| php::trim(&mixed::text(value)).to_owned())
}

fn fixed(cents: i64) -> String {
    php::number_format_with(cents as f64 / 100.0, 2, ".", "")
}

fn unknown_method() -> laravel::Error {
    exceptions::invalid("payment_type", "Choose a valid GRN payment method.")
}

fn refused(message: &str) -> laravel::Error {
    exceptions::invalid("payment_allocations", message)
}
