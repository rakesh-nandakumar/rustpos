//! `App\Services\CustomerCreditLimitService`: whether a sale may leave something unpaid on a
//! customer's account. Every checkout asks it.
//!
//! At the till the business must also sell on credit at all (Master Control → POS → "Allow credit
//! sales", which is off by default), and a walk-in has no account to leave anything on.

use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};

use crate::models::customers::Customer;
use crate::models::sales::{Invoice, SalesOrder};
use crate::pos_settings;
use crate::support::{exceptions, php};
use crate::tenancy::Scoped;

/// The class of the exception that [`assert_within_limit`] throws.
pub const CREDIT_LIMIT_EXCEEDED: &str = "App\\Exceptions\\CreditLimitExceededException";

/// What the till tells the cashier about a customer's credit. `limit` and `available` are `None`
/// when the customer has no credit limit.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct TillCredit {
    pub enabled: bool,
    pub allowed: bool,
    pub limit: Option<f64>,
    pub outstanding: Option<f64>,
    pub available: Option<f64>,
}

/// Checks that this document, an invoice or an order, may leave `resulting_balance` unpaid.
///
/// Without a customer it's a walk-in sale, which is allowed except at the till. `at_till` also
/// holds the sale to the tenant's credit-sales switch.
pub async fn assert_within_limit(
    customer: Option<&Customer>,
    resulting_balance: f64,
    at_till: bool,
) -> laravel::Result<()> {
    // A document that is paid in full gives no new credit.
    if resulting_balance <= 0.001 {
        return Ok(());
    }

    if at_till {
        assert_till_may_leave_balance(customer, resulting_balance).await?;
    }
    let Some(customer) = customer else {
        return Ok(());
    };
    if !customer.allow_credit {
        return refuse(format!(
            "{} is not approved for credit purchases — this sale must be paid in full.",
            customer.business_name
        ));
    }

    // As with a supplier's credit limit, 0 or less means no limit.
    let limit = php::float(customer.credit_limit.clone());
    if limit <= 0.0 {
        return Ok(());
    }
    let outstanding = outstanding_balance(customer).await?;
    if outstanding > limit + 0.001 {
        return refuse(format!(
            "{} would owe Rs. {}, over their credit limit of Rs. {}.",
            customer.business_name,
            php::number_format(outstanding, 2),
            php::number_format(limit, 2)
        ));
    }

    Ok(())
}

/// What the till tells the cashier before they complete a sale: whether it may leave a balance,
/// and how much. [`assert_within_limit`] still decides at checkout.
pub async fn till_credit_for(customer: Option<&Customer>) -> laravel::Result<TillCredit> {
    let enabled = pos_settings::credit_sales_enabled().await?;
    let mut credit = TillCredit {
        enabled,
        ..TillCredit::default()
    };
    let Some(customer) = customer.filter(|customer| enabled && customer.allow_credit) else {
        return Ok(credit);
    };
    credit.allowed = true;

    let limit = php::float(customer.credit_limit.clone());
    if limit > 0.0 {
        let outstanding = php::round(outstanding_balance(customer).await?, 2);
        credit.limit = Some(limit);
        credit.outstanding = Some(outstanding);
        credit.available = Some(php::round((limit - outstanding).max(0.0), 2));
    }

    Ok(credit)
}

async fn assert_till_may_leave_balance(customer: Option<&Customer>, resulting_balance: f64) -> laravel::Result<()> {
    let owing = php::number_format(resulting_balance, 2);
    if !pos_settings::credit_sales_enabled().await? {
        return refuse(format!(
            "Credit sales are not allowed at this point of sale — take the full amount (Rs. {owing} is still owed)."
        ));
    }
    if customer.is_none() {
        return refuse(format!(
            "A walk-in sale has to be paid in full — select a customer to leave Rs. {owing} on their account."
        ));
    }

    Ok(())
}

/// Everything the customer owes now: their invoices' balances, and those of the sales orders that
/// aren't invoices yet. A converted order's balance is in its invoice.
async fn outstanding_balance(customer: &Customer) -> laravel::Result<f64> {
    let invoices: Option<Decimal> = Invoice::scoped()
        .await?
        .filter(Invoice::customer_id.eq(customer.id))
        .sum(Invoice::balance)
        .await?;
    let orders: Option<Decimal> = SalesOrder::scoped()
        .await?
        .filter(SalesOrder::customer_id.eq(customer.id))
        .filter(SalesOrder::converted_invoice_id.is_null())
        .sum(SalesOrder::balance)
        .await?;

    Ok(invoices.map_or(0.0, php::float) + orders.map_or(0.0, php::float))
}

fn refuse<T>(message: String) -> laravel::Result<T> {
    Err(exceptions::exception(CREDIT_LIMIT_EXCEEDED, message))
}
