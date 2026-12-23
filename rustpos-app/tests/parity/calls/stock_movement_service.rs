use app::services::stock_movement_service as service;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "record" => json(record(args).await),
        _ => None,
    }
}

async fn record(args: &Args) -> laravel::Result<Value> {
    // PHP takes a class name or a model as the reference.
    let reference = args.get(5, "referenceType");
    let reference_type = reference["$model"].as_str().or(reference.as_str());
    let reference_id = args.to::<Option<u64>>(6, "referenceId").or(reference["key"].as_u64());
    let text = |index, name| args.to::<Option<String>>(index, name);

    let movement = service::record(
        args.to(0, "branchId"),
        args.to(1, "productId"),
        &args.text(2, "movementTypeCode"),
        args.float(3, "quantityChange"),
        args.optional_float(4, "unitCost"),
        reference_type,
        reference_id,
        text(7, "referenceNumber").as_deref(),
        text(8, "note").as_deref(),
        text(9, "productName").as_deref(),
        text(10, "branchName").as_deref(),
        args.to(11, "stockBatchId"),
        args.to::<Option<bool>>(12, "allowNegativeStock").unwrap_or(false),
    )
    .await?;

    Ok(args::model(&movement))
}
