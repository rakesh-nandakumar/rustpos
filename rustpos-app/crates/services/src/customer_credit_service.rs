//! `App\Services\CustomerCreditService`: the only code that changes `customer_credit_balances`.
//!
//! [`credit`] raises the customer's balance (credit that we issue them), [`debit`] lowers it (they
//! draw on it to settle an invoice). A debit never takes the balance below zero.

use laravel::model::{create, update};

use crate::models::customers::{Customer, CustomerCreditBalance, CustomerCreditLedger};
use crate::support::reference::Reference;
use crate::support::{clock, exceptions, php, shared};
use crate::tenancy::{Scoped, context};

/// Adds to the customer's credit. Pass the row it comes from as `reference`: `&credit_note`,
/// `Some(&invoice)` or [`Reference::NONE`].
pub async fn credit(
    customer: &Customer,
    amount: f64,
    reference: impl Into<Reference>,
    note: Option<&str>,
) -> laravel::Result<CustomerCreditLedger> {
    let reference = reference.into();
    if amount <= 0.0 {
        return Err(exceptions::runtime("Credit amount must be positive."));
    }

    shared::transaction(async |_| {
        let mut row = match locked_balance(customer).await? {
            Some(row) => row,
            None => {
                create!(CustomerCreditBalance {
                    customer_id: customer.id,
                    balance: php::decimal(0.0)?,
                })
                .await?
            }
        };

        let balance = php::float(row.balance.clone()) + amount;
        update!(row {
            balance: php::decimal(balance)?.round(2),
        })
        .await?;

        write_ledger(customer, "credit_in", amount, reference, balance, note).await
    })
    .await
}

/// Takes from the customer's credit, and fails when they have less than `amount`.
pub async fn debit(
    customer: &Customer,
    amount: f64,
    reference: impl Into<Reference>,
    note: Option<&str>,
) -> laravel::Result<CustomerCreditLedger> {
    let reference = reference.into();
    if amount <= 0.0 {
        return Err(exceptions::runtime("Debit amount must be positive."));
    }

    shared::transaction(async |_| {
        let row = locked_balance(customer).await?;
        let current = row.as_ref().map_or(0.0, |row| php::float(row.balance.clone()));
        if amount > current + 0.001 {
            return Err(exceptions::runtime(format!(
                "Insufficient credit (have {}, requested {}).",
                php::float_to_string(current),
                php::float_to_string(amount)
            )));
        }

        let balance = current - amount;
        if let Some(mut row) = row {
            update!(row {
                balance: php::decimal(balance)?.round(2),
            })
            .await?;
        }

        write_ledger(customer, "credit_out", amount, reference, balance, note).await
    })
    .await
}

/// The customer's credit.
pub async fn balance(customer: &Customer) -> laravel::Result<f64> {
    let balance = CustomerCreditBalance::scoped()
        .await?
        .filter(CustomerCreditBalance::customer_id.eq(customer.id))
        .value(CustomerCreditBalance::balance)
        .await?;

    Ok(balance.map_or(0.0, php::float))
}

async fn locked_balance(customer: &Customer) -> laravel::Result<Option<CustomerCreditBalance>> {
    CustomerCreditBalance::scoped()
        .await?
        .filter(CustomerCreditBalance::customer_id.eq(customer.id))
        .lock_for_update()
        .first()
        .await
}

async fn write_ledger(
    customer: &Customer,
    kind: &str,
    amount: f64,
    reference: Reference,
    balance_after: f64,
    note: Option<&str>,
) -> laravel::Result<CustomerCreditLedger> {
    create!(CustomerCreditLedger {
        customer_id: customer.id,
        r#type: kind,
        amount: php::decimal(amount)?.round(2),
        reference_type: reference.class.map(str::to_owned),
        reference_id: reference.id,
        balance_after: php::decimal(balance_after)?.round(2),
        note: note.map(str::to_owned),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await
}
