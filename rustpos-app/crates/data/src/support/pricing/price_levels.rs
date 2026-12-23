//! `App\Support\Pricing\PriceLevels`: the price levels of one unit of stock, highest first.
//!
//! - Selling Price: what the customer is asked for.
//! - Cashier Discount Limit: the lowest price a cashier may give on their own.
//! - Minimum Selling Price: cost price + the product's markup, or the price entered for it. The
//!   lowest price anyone may sell at, and only with a discount authorization code.
//!
//! PHP takes `mixed` prices and treats one that isn't numeric as unknown. Here that's `None`;
//! read a value of a form or a JSON payload with [`json::numeric`](crate::support::json::numeric).

use serde::{Deserialize, Serialize};

use crate::support::php;

/// Once resolved, always `minimum <= limit <= selling`. A price with neither a minimum nor a
/// limit isn't governed at all.
#[derive(Clone, Copy, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct PriceLevels {
    pub selling: Option<f64>,
    pub limit: Option<f64>,
    pub minimum: Option<f64>,
}

impl PriceLevels {
    /// Share of the room between selling and minimum a cashier has by default.
    pub const DEFAULT_CASHIER_SHARE: f64 = 50.0;

    /// Cost price + markup, where no markup counts as 0%. `None` only when the cost is unknown.
    pub fn minimum_price(cost: Option<f64>, markup: Option<f64>) -> Option<f64> {
        let cost = cost.filter(|cost| *cost >= 0.0)?;

        Some(php::round(cost * (1.0 + Self::markup(markup) / 100.0), 2))
    }

    /// The markup percentage to work with: none set is 0.
    pub fn markup(markup: Option<f64>) -> f64 {
        markup.unwrap_or(0.0)
    }

    /// `cost` is in the same unit as `selling`, and `limit` is the Cashier Discount Limit entered
    /// for it. Without one, the cashier may give `cashier_share` percent of the room between
    /// selling and minimum. An entered `minimum` replaces cost + markup.
    pub fn resolve(
        selling: Option<f64>,
        cost: Option<f64>,
        markup: Option<f64>,
        limit: Option<f64>,
        cashier_share: f64,
        minimum: Option<f64>,
    ) -> Self {
        let minimum = match minimum.filter(|minimum| *minimum >= 0.0) {
            Some(minimum) => Some(php::round(minimum, 2)),
            None => Self::minimum_price(cost, markup),
        };
        let Some(selling) = selling else {
            return Self {
                selling: None,
                limit,
                minimum,
            };
        };

        // Priced below cost + markup already: there is nothing left to give away.
        let floor = minimum.map(|minimum| minimum.min(selling));
        let share = cashier_share.clamp(0.0, 100.0);
        let limit = limit
            .or_else(|| floor.map(|floor| php::round(selling - (selling - floor) * share / 100.0, 2)))
            .map(|limit| php::round(selling.min(limit.max(floor.unwrap_or(0.0))), 2));

        Self {
            selling: Some(php::round(selling, 2)),
            limit,
            minimum: floor,
        }
    }

    /// Whether discounting this price is restricted at all.
    pub fn governed(&self) -> bool {
        self.limit.is_some()
    }
}
