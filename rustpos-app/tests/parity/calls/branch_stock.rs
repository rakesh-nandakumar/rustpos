use app::models::BranchStock;
use serde_json::Value;

use super::json;
use crate::args::Args;

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "quantityFor" => json(BranchStock::quantity_for(args.to(0, "branchId"), args.to(1, "productId")).await),
        "totalFor" => json(BranchStock::total_for(args.to(0, "productId")).await),
        _ => None,
    }
}
