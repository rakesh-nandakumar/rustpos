//! `App\Services\Ai\RecommendationExplainer`: says in plain words why a quantity is recommended.
//! Every sentence quotes a number that
//! [`order_recommendation_engine`](super::order_recommendation_engine) worked out.

use data::support::json::PhpJson;
use data::support::php;
use laravel::time::civil::DateTime;
use serde::{Deserialize, Serialize};
use serde_json::json;

use super::order_recommendation_engine::Recommendation;

/// Why a product is listed. The order is the order of urgency, the most urgent first.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Signal {
    BelowReorderLevel,
    Stockout,
    RunsOutBeforeDelivery,
    TrendingUp,
    Steady,
    NoHistory,
    SlowMoving,
}

impl Signal {
    pub const ALL: [Self; 7] = [
        Self::BelowReorderLevel,
        Self::Stockout,
        Self::RunsOutBeforeDelivery,
        Self::TrendingUp,
        Self::Steady,
        Self::NoHistory,
        Self::SlowMoving,
    ];

    /// The signal as it's stored in `purchase_order_items.ai_reason`.
    pub fn code(self) -> &'static str {
        match self {
            Self::BelowReorderLevel => "below_reorder_level",
            Self::Stockout => "stockout",
            Self::RunsOutBeforeDelivery => "runs_out_before_delivery",
            Self::TrendingUp => "trending_up",
            Self::Steady => "steady",
            Self::NoHistory => "no_history",
            Self::SlowMoving => "slow_moving",
        }
    }

    pub fn from_code(code: &str) -> Option<Self> {
        Self::ALL.into_iter().find(|signal| signal.code() == code)
    }

    /// `SIGNAL_COLORS`.
    pub fn color(self) -> &'static str {
        match self {
            Self::BelowReorderLevel | Self::Stockout => "danger",
            Self::RunsOutBeforeDelivery => "warning",
            Self::TrendingUp => "info",
            Self::Steady | Self::NoHistory | Self::SlowMoving => "gray",
        }
    }

    /// `SIGNAL_LABELS`.
    pub fn label(self) -> &'static str {
        match self {
            Self::BelowReorderLevel => "Below reorder level",
            Self::Stockout => "Out of stock",
            Self::RunsOutBeforeDelivery => "Runs out before delivery",
            Self::TrendingUp => "Trending up",
            Self::Steady => "Steady",
            Self::NoHistory => "No sales history",
            Self::SlowMoving => "Slow moving",
        }
    }
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Trend {
    Rising,
    Falling,
    #[default]
    Steady,
}

/// The numbers behind one product's recommendation.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Metrics {
    pub on_hand: f64,
    pub incoming: f64,
    pub committed: f64,
    pub expiring: f64,
    pub available: f64,
    pub velocity_per_day: f64,
    pub velocity_window_days: i64,
    pub trend: Trend,
    pub days_of_cover: Option<f64>,
    pub lead_time_days: i64,
    pub order_cover_days: i64,
    pub safety_stock_days: i64,
    pub reorder_level: Option<f64>,
    pub reorder_quantity: Option<f64>,
    pub below_reorder_level: bool,
    pub target_quantity: f64,
    pub recommended_quantity: f64,
    pub is_slow_moving: bool,
    pub last_sold_at: Option<DateTime>,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Explanation {
    pub signal: Signal,
    pub reasons: Vec<String>,
}

pub fn explain(metrics: &Metrics) -> Explanation {
    let signal = signal(metrics);

    Explanation {
        signal,
        reasons: reasons(metrics, signal),
    }
}

fn signal(metrics: &Metrics) -> Signal {
    let sells = metrics.velocity_per_day > 0.0;
    let runs_out = metrics
        .days_of_cover
        .is_some_and(|days| days < metrics.lead_time_days as f64);

    if metrics.below_reorder_level {
        Signal::BelowReorderLevel
    } else if metrics.on_hand <= 0.0 && sells {
        Signal::Stockout
    } else if sells && runs_out {
        Signal::RunsOutBeforeDelivery
    } else if metrics.trend == Trend::Rising {
        Signal::TrendingUp
    } else if metrics.velocity_per_day > 0.0001 {
        Signal::Steady
    } else if metrics.is_slow_moving {
        Signal::SlowMoving
    } else {
        Signal::NoHistory
    }
}

fn reasons(metrics: &Metrics, signal: Signal) -> Vec<String> {
    if signal == Signal::NoHistory {
        return vec![
            "No sales recorded yet at this branch — nothing for Vellix AI to base a recommendation on.".to_owned(),
        ];
    }
    if signal == Signal::SlowMoving {
        return vec![match metrics.last_sold_at {
            Some(sold_at) => format!(
                "No sales since {} — Vellix AI does not recommend reordering this.",
                sold_at.strftime("%-d %b %Y")
            ),
            None => "No recorded sales — Vellix AI does not recommend reordering this.".to_owned(),
        }];
    }

    let mut reasons = Vec::new();
    if metrics.velocity_per_day > 0.0 {
        let trend = match metrics.trend {
            Trend::Rising => ", trending up over the last 7 days",
            Trend::Falling => ", trending down over the last 7 days",
            Trend::Steady => "",
        };
        reasons.push(format!(
            "Sells ~{}/day (Vellix AI {}-day velocity){trend}.",
            trim_number(metrics.velocity_per_day),
            metrics.velocity_window_days,
        ));
    }

    if metrics.below_reorder_level {
        reasons.push(format!(
            "{} on hand (plus {} incoming) is at or below the reorder level of {}.",
            trim_number(metrics.on_hand),
            trim_number(metrics.incoming),
            trim_number(metrics.reorder_level.unwrap_or(0.0)),
        ));
    } else if signal == Signal::RunsOutBeforeDelivery {
        reasons.push(format!(
            "{} available is {} day(s) of cover — less than the supplier's {}-day lead time.",
            trim_number(metrics.available),
            trim_number(metrics.days_of_cover.unwrap_or(0.0)),
            metrics.lead_time_days,
        ));
    } else if signal == Signal::Stockout {
        reasons.push("Currently out of stock at this branch.".to_owned());
    }

    if metrics.incoming > 0.0 {
        reasons.push(format!(
            "{} unit(s) already incoming on open purchase orders have been deducted from this recommendation.",
            trim_number(metrics.incoming),
        ));
    }
    if metrics.expiring > 0.0 {
        reasons.push(format!(
            "{} unit(s) expire before they would sell and were excluded from available stock.",
            trim_number(metrics.expiring),
        ));
    }
    if metrics.recommended_quantity > 0.0 && metrics.velocity_per_day > 0.0 {
        reasons.push(format!(
            "Target covers the {}-day lead time + {}-day order cover + {}-day safety stock.",
            metrics.lead_time_days, metrics.order_cover_days, metrics.safety_stock_days,
        ));
    }
    if reasons.is_empty() {
        reasons.push("Stock cover looks healthy — no order needed right now.".to_owned());
    }

    reasons
}

/// Two decimals at most, without zeros at the end.
fn trim_number(value: f64) -> String {
    let text = php::number_format(value, 2);

    text.trim_end_matches('0').trim_end_matches('.').to_owned()
}

/// What `purchase_order_items.ai_reason` keeps of a recommendation, so that a later review sees
/// why it was made.
pub fn to_stored_reason(row: &Recommendation) -> PhpJson {
    let metrics = &row.metrics;

    PhpJson(json!({
        "signal": row.signal,
        "reasons": row.reasons,
        "metrics": {
            "on_hand": metrics.on_hand,
            "incoming": metrics.incoming,
            "committed": metrics.committed,
            "expiring": metrics.expiring,
            "velocity": metrics.velocity_per_day,
            "velocity_window_days": metrics.velocity_window_days,
            "days_of_cover": metrics.days_of_cover,
            "lead_time_days": metrics.lead_time_days,
            "reorder_level": metrics.reorder_level,
            "target": metrics.target_quantity,
        },
    }))
}
