//! The order recommendations.

use app::services::ai::order_recommendation_engine::{self as engine, Recommendation};
use app::services::ai::recommendation_explainer::{self as explainer, Metrics};
use app::services::ai::rule_based_demand_forecaster as forecaster;
use app::support::clock;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::Args;

pub async fn recommend(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "recommend" {
        return None;
    }
    let result = engine::recommend(&args.to(0, "request")).await;

    json(result.map(|result| {
        let rows: Vec<Value> = result.recommendations.iter().map(row).collect();

        value!({ "meta": result.meta, "recommendations": rows })
    }))
}

/// A row with its date as PHP's runner writes dates.
fn row(row: &Recommendation) -> Value {
    let mut fields = value!(row);
    fields["last_sold_at"] = value!(row.metrics.last_sold_at.map(clock::format));

    fields
}

pub async fn explain(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "explain" => json(Ok(explainer::explain(&args.to::<Metrics>(0, "metrics")))),
        "toStoredReason" => json(Ok(explainer::to_stored_reason(&args.to(0, "row")))),
        _ => None,
    }
}

pub async fn forecast(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "forecast" {
        return None;
    }
    let ids: Vec<u64> = args.to(1, "productIds");
    let result = forecaster::forecast(args.to(0, "branchId"), &ids, args.time(2, "asOf")).await;
    let date = |at: Option<DateTime>| at.map(clock::format);

    json(result.map(|signals| {
        signals
            .iter()
            .map(|(product_id, signal)| {
                let fields = value!({
                    "sold_7": signal.sold_7,
                    "sold_30": signal.sold_30,
                    "sold_90": signal.sold_90,
                    "last_sold_at": date(signal.last_sold_at),
                    "first_seen_at": date(signal.first_seen_at),
                });

                (product_id.to_string(), fields)
            })
            .collect::<Map<_, _>>()
    }))
}
