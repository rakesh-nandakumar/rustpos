//! `App\Exceptions\CheckoutRejected`: a till sale that the server refuses, with a code for the
//! reason, so that a screen can act on it. Catch it with `error.downcast_ref::<CheckoutRejected>()`.
//!
//! In PHP it's a `RuntimeException`, so its callers show its messages like any other refusal.

use serde_json::{Value, json};

#[derive(Clone, Debug, PartialEq, thiserror::Error)]
#[error("{}", .errors.first().map_or("The sale could not be completed.", String::as_str))]
pub struct CheckoutRejected {
    /// Every message, for the cashier to read.
    pub errors: Vec<String>,
    /// One of the constants below.
    pub reason: &'static str,
    /// Facts that belong to the reason, such as both totals of a changed price.
    pub context: Value,
}

impl CheckoutRejected {
    pub const PHP_CLASS: &'static str = "App\\Exceptions\\CheckoutRejected";

    /// The branch, or the lot, doesn't have enough stock.
    pub const STOCK: &'static str = "stock";
    /// The lot is gone, inactive, without a price, or not the next one to sell.
    pub const LOT: &'static str = "lot";
    /// A serial number of the sale isn't available any more.
    pub const SERIAL: &'static str = "serial";
    /// The system's total isn't the one that the cashier quoted.
    pub const PRICE_CHANGED: &'static str = "price_changed";
    /// The sale's till shift is closed, or belongs to another branch.
    pub const SESSION: &'static str = "session";
    /// The cashier wasn't allowed to do something that the sale contains.
    pub const PERMISSION: &'static str = "permission";
    /// A changed unit price needs an approval password for price changes.
    pub const PRICE_CHANGE_APPROVAL: &'static str = "price_change_approval";
    /// Cash back on an exchange needs approval, or isn't the amount that was approved.
    pub const EXCHANGE_CASH_BACK: &'static str = "exchange_cash_back";
    /// What was sent is malformed or breaks a rule.
    pub const VALIDATION: &'static str = "validation";
    /// A voucher of the sale isn't valid any more.
    pub const VOUCHER: &'static str = "voucher";
    /// The customer doesn't have the points that the sale redeemed any more.
    pub const LOYALTY: &'static str = "loyalty";
    /// The customer's credit no longer covers what the receipt says it paid.
    pub const CREDIT: &'static str = "credit";
    /// The balance would break the customer's credit limit.
    pub const CREDIT_LIMIT: &'static str = "credit_limit";
    /// A manual discount or price goes below what the cashier, or anyone, may give.
    pub const DISCOUNT_LIMIT: &'static str = "discount_limit";
    /// Anything else: the message says what happened.
    pub const OTHER: &'static str = "other";

    pub fn new(errors: Vec<String>, reason: &'static str, context: Value) -> Self {
        Self {
            errors,
            reason,
            context,
        }
    }

    /// With one message, and no facts.
    pub fn because(reason: &'static str, message: impl Into<String>) -> Self {
        Self::new(vec![message.into()], reason, json!({}))
    }

    pub fn with_context(self, context: Value) -> Self {
        Self { context, ..self }
    }
}
