//! `App\Http\Controllers\Concerns\AppliesCheckoutCredit`: paying with credit notes, the same way at
//! the till, on a sales order and on an invoice.
//!
//! A credit note is a way of paying, not a discount: it settles part of what is owed, and the sale
//! is still worth what it rang up to. A note can be spent over several invoices until nothing is
//! left on it. The customer's credit is one pool that the issued notes feed, so what a sale can
//! take is limited by what it needs, by what the chosen notes still hold and by what the pool holds.

use serde_json::{Value, json};

use crate::customer_credit_service;
use crate::models::customers::Customer;
use crate::models::lookups::PaymentMethod;
use crate::models::returns::CreditNote;
use crate::support::php;
use crate::tenancy::Scoped;

/// What the chosen credit notes pay.
#[derive(Default)]
pub struct CheckoutCredit {
    pub notes: Vec<CreditNote>,
    /// What the customer's credit holds.
    pub available: f64,
    /// What the notes still hold between them.
    pub spendable: f64,
    pub applied: f64,
    /// One payment for each note, so that each is drawn down by exactly what it gave.
    pub splits: Vec<Value>,
}

/// How much of `owed` the notes can pay. `requested` asks for less than the most that they could.
pub async fn resolve(
    customer_id: Option<u64>,
    credit_note_ids: &[u64],
    owed: f64,
    requested: Option<f64>,
) -> laravel::Result<CheckoutCredit> {
    let Some(customer_id) = customer_id.filter(|_| !credit_note_ids.is_empty()) else {
        return Ok(CheckoutCredit::default());
    };

    // In the order of their ids, so the same choice always draws down the same notes first.
    let notes = CreditNote::scoped()
        .await?
        .filter(CreditNote::id.is_in(credit_note_ids.iter().copied()))
        .filter(CreditNote::customer_id.eq(customer_id))
        .filter(CreditNote::spendable())
        .order_by(CreditNote::id)
        .get()
        .await?;
    if notes.is_empty() {
        return Ok(CheckoutCredit::default());
    }

    let spendable = php::round(notes.iter().map(CreditNote::remaining_amount).sum(), 2);
    let customer = Customer::scoped().await?.find_or_fail(customer_id).await?;
    let available = customer_credit_service::balance(&customer).await?;
    let most = php::round(spendable.min(owed.max(0.0)).min(available), 2);
    let applied = requested.map_or(most, |amount| php::round(amount.min(most).max(0.0), 2));

    Ok(CheckoutCredit {
        splits: splits(&notes, applied),
        notes,
        available,
        spendable,
        applied,
    })
}

/// Uses up each note before the next one.
fn splits(notes: &[CreditNote], applied: f64) -> Vec<Value> {
    let mut splits = Vec::new();
    let mut left = php::round(applied, 2);
    for note in notes {
        if left <= 0.001 {
            break;
        }
        let part = php::round(note.remaining_amount().min(left), 2);
        if part <= 0.001 {
            continue;
        }
        splits.push(json!({
            "method": PaymentMethod::CREDIT,
            "amount": part,
            "credit_note_id": note.id,
        }));
        left = php::round(left - part, 2);
    }

    splits
}
