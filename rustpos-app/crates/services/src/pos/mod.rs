//! `App\Services\Pos`: selling at the till.

pub mod checkout;
pub mod checkout_rejected;
pub mod discount_limit_check;
pub mod queued_sales;
pub mod resolution_overrides;
pub mod sale_response;
pub mod terminal_changes;

pub use checkout::{CheckoutContext, authorize_discounts, checkout};
pub use checkout_rejected::CheckoutRejected;
pub use discount_limit_check::DiscountLimitCheck;
pub use resolution_overrides::ResolutionOverrides;

use laravel::model::ModelNotFound;

use crate::customer_credit_limit_service::CREDIT_LIMIT_EXCEEDED;
use crate::stock_exceptions::{InsufficientStockException, StockReferenceException};
use crate::support::exceptions::Exception;

/// What a refusal says, when PHP's `catch (RuntimeException $e)` would catch it. PHP's covers a row
/// that isn't found too.
pub fn refusal(error: &laravel::Error) -> Option<String> {
    let rejected = error.downcast_ref::<CheckoutRejected>().map(ToString::to_string);
    let stock = || {
        error
            .downcast_ref::<InsufficientStockException>()
            .map(ToString::to_string)
    };
    let reference = || error.downcast_ref::<StockReferenceException>().map(ToString::to_string);
    let missing = || error.downcast_ref::<ModelNotFound>().map(ToString::to_string);
    let other = || {
        error
            .downcast_ref::<Exception>()
            .filter(|exception| ["RuntimeException", CREDIT_LIMIT_EXCEEDED].contains(&exception.class))
            .map(|exception| exception.message.clone())
    };

    rejected
        .or_else(stock)
        .or_else(reference)
        .or_else(missing)
        .or_else(other)
}

/// For `map_err`: files a refusal of another service under `reason`, with its own message.
fn rejected_as(reason: &'static str) -> impl Fn(laravel::Error) -> laravel::Error {
    move |error| match refusal(&error) {
        Some(message) => CheckoutRejected::because(reason, message).into(),
        None => error,
    }
}
