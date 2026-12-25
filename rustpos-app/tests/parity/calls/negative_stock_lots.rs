use app::models::inventory::StockBatch;
use app::services::negative_stock_lots as service;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run(method, args).await)
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "productsWithoutLots" => {
            let product_ids: Vec<u64> = args.to(0, "productIds");

            value!(service::products_without_lots(&product_ids, args.to(1, "branchId")).await?)
        }
        "prices" => value!(service::prices(&args.to::<Vec<u64>>(0, "productIds")).await?),
        "lotFor" => {
            let fallback_price = args.optional_float(3, "fallbackPrice");
            let (product_id, branch_id) = (args.to(0, "productId"), args.to(1, "branchId"));

            match service::lot_for(product_id, branch_id, args.to(2, "open"), fallback_price).await? {
                Some(draft) if draft.id == 0 => unsaved(&draft),
                Some(lot) => args::model(&lot),
                None => Value::Null,
            }
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

/// A lot that isn't saved. It has no key to look its columns up with, so a later step reads them
/// here. PHP's decimals are texts with the column's scale.
pub fn unsaved(lot: &StockBatch) -> Value {
    value!({
        "$model": "App\\Models\\Inventory\\StockBatch",
        "relations": {
            "branch_id": lot.branch_id,
            "product_id": lot.product_id,
            "received_quantity": lot.received_quantity.with_scale(4).to_string(),
            "available_quantity": lot.available_quantity.with_scale(4).to_string(),
            "sale_price": lot.sale_price.as_ref().map(|price| price.with_scale(2).to_string()),
            "discount_limit_price": lot.discount_limit_price.as_ref().map(|price| price.with_scale(2).to_string()),
            "status_id": lot.status_id,
            "notes": lot.notes,
        },
    })
}
