//! `App\Services\CartDiscountService`: the cart-value promotions ("Cart Discounts", spend and
//! save).
//!
//! An order-level rule: when the checkout's cart value clears a rule's threshold, that rule's
//! discount is applied to the whole cart, not to individual lines. The POS payload, the credit
//! estimate, the held-sale summary and the invoice itself all resolve "which rule is live right
//! now and what does it take off" here, so the screen never shows a discount that the invoice
//! wouldn't apply.

use crate::models::lookups::DiscountType;
use crate::models::promotions::CartDiscount;
use crate::support::{clock, lazy, php};
use crate::tenancy::Scoped;

/// All rules currently live: switched on, and inside their validity window. The highest
/// threshold comes first.
pub async fn active_rules() -> laravel::Result<Vec<CartDiscount>> {
    let now = clock::now();

    CartDiscount::scoped()
        .await?
        .with(CartDiscount::discount_type)
        .filter(CartDiscount::is_active.eq(true))
        .filter(CartDiscount::starts_at.is_null() | CartDiscount::starts_at.le(now))
        .filter(CartDiscount::ends_at.is_null() | CartDiscount::ends_at.ge(now))
        .order_by(CartDiscount::min_cart_value.desc())
        .order_by(CartDiscount::id)
        .get()
        .await
}

/// The rule that applies to a cart of the given value: the highest threshold that the cart
/// clears, and the lowest id among equals.
pub async fn best_rule(cart_value: f64) -> laravel::Result<Option<CartDiscount>> {
    Ok(active_rules()
        .await?
        .into_iter()
        .find(|rule| cart_value >= php::float(rule.min_cart_value.clone())))
}

/// The amount a rule takes off a cart of the given value: a percentage of it, or a flat
/// cart-level amount. Never more than the cart, nor than the rule's own ceiling.
pub async fn compute_discount(rule: &CartDiscount, cart_value: f64) -> laravel::Result<f64> {
    let value = php::float(rule.discount_value.clone());
    if cart_value <= 0.0 || value <= 0.0 {
        return Ok(0.0);
    }

    let kind: Option<DiscountType> = lazy::one(rule.discount_type.try_loaded(), rule.discount_type_id).await?;
    let discount = if kind.is_some_and(|kind| kind.code == DiscountType::PERCENTAGE) {
        cart_value * (value / 100.0)
    } else {
        value
    };
    let discount = discount.max(0.0).min(cart_value);
    let ceiling = rule
        .max_discount_amount
        .clone()
        .map(php::float)
        .filter(|ceiling| *ceiling > 0.0);

    Ok(php::round(ceiling.map_or(discount, |ceiling| discount.min(ceiling)), 2))
}
