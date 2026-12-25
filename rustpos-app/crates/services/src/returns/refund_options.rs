//! `App\Support\Returns\RefundOptions`: how a return may be refunded. Every screen that offers the
//! choice reads this rule, and the return service checks it again.
//!
//! Money goes back the way the business takes it, so each of its payment methods is a refund too. A
//! credit note is not a payment method: it needs a named customer to hold it, and a business that
//! keeps customer accounts.

use data::models::lookups::PaymentMethod;
use data::models::returns::RefundMethod;
use data::services::pos_settings;
use data::tenancy::Scoped;
use laravel::db;
use serde::Serialize;

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RefundOption {
    pub code: String,
    pub name: String,
    pub is_credit_note: bool,
}

/// Every refund this return may use, in the order of a till: cash, the other payment methods, then
/// the credit note.
pub async fn all(has_customer: bool) -> laravel::Result<Vec<RefundOption>> {
    let cash = PaymentMethod::CASH;
    let methods = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::is_active.eq(true))
        .filter(!PaymentMethod::code.is_in(PaymentMethod::SYSTEM.iter().copied()))
        .order_by(db::raw!("CASE WHEN code = {cash} THEN 0 ELSE 1 END"))
        .order_by(PaymentMethod::sort_order)
        .get()
        .await?;
    let mut options: Vec<_> = methods
        .into_iter()
        .map(|method| RefundOption {
            code: method.code,
            name: method.name,
            is_credit_note: false,
        })
        .collect();
    if credit_note_allowed(has_customer).await? {
        options.push(RefundOption {
            code: RefundMethod::CREDIT_NOTE.to_owned(),
            name: "Credit Note".to_owned(),
            is_credit_note: true,
        });
    }

    Ok(options)
}

/// [`all`] as pairs of a code and a name, for a select.
pub async fn select_options(has_customer: bool) -> laravel::Result<Vec<(String, String)>> {
    let options = all(has_customer).await?;

    Ok(options.into_iter().map(|option| (option.code, option.name)).collect())
}

pub async fn credit_note_allowed(has_customer: bool) -> laravel::Result<bool> {
    Ok(has_customer && !pos_settings::walkin_only().await?)
}

pub async fn allows(code: &str, has_customer: bool) -> laravel::Result<bool> {
    Ok(all(has_customer).await?.iter().any(|option| option.code == code))
}

/// Why this refund can't be used, for the operator to read.
pub async fn refusal(code: &str, has_customer: bool) -> laravel::Result<Option<&'static str>> {
    if allows(code, has_customer).await? {
        return Ok(None);
    }

    Ok(Some(match (code, has_customer) {
        (RefundMethod::CREDIT_NOTE, true) => {
            "Credit notes are switched off for this business — refund a tender instead."
        }
        (RefundMethod::CREDIT_NOTE, false) => {
            "A credit note has to belong to somebody. Add a customer to this sale, or refund cash."
        }
        _ => "That refund method is not one this business accepts.",
    }))
}

/// What a screen opens on: cash where the business takes it, else its first refund.
pub async fn default(has_customer: bool) -> laravel::Result<Option<String>> {
    let options = all(has_customer).await?;
    let cash = options.iter().find(|option| option.code == PaymentMethod::CASH);

    Ok(cash.or(options.first()).map(|option| option.code.clone()))
}
