//! `App\Services\Ai\DemandForecaster`: what a demand forecast says about a product.
//!
//! PHP has an interface here, so that another forecast can take the place of
//! [`rule_based_demand_forecaster`](super::rule_based_demand_forecaster), the only one there is.

use laravel::time::civil::DateTime;

/// What a product sold at a branch in the last 7, 30 and 90 days.
#[derive(Clone, Copy, Debug, Default, PartialEq)]
pub struct DemandSignal {
    pub sold_7: f64,
    pub sold_30: f64,
    pub sold_90: f64,
    pub last_sold_at: Option<DateTime>,
    /// The product's first stock movement of any kind at the branch.
    pub first_seen_at: Option<DateTime>,
}
