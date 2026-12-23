use app::services::cart_discount_service as service;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "activeRules" => Some(service::active_rules().await.map(|rules| args::models(&rules))),
        "bestRule" => Some(
            service::best_rule(args.float(0, "cartValue"))
                .await
                .map(|rule| rule.as_ref().map_or(Value::Null, args::model)),
        ),
        "computeDiscount" => json(
            async {
                let rule = args.model(0, "rule").await?;

                service::compute_discount(&rule, args.float(1, "cartValue")).await
            }
            .await,
        ),
        _ => None,
    }
}
