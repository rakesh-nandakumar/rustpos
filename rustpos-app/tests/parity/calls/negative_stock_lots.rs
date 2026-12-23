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
                // A draft has no key to look its columns up with, so a later step reads them here. PHP's
                // decimals are texts with the column's scale.
                Some(draft) if draft.id == 0 => {
                    let zero = [
                        ("received_quantity", draft.received_quantity),
                        ("available_quantity", draft.available_quantity),
                    ];
                    assert!(zero.iter().all(|(_, quantity)| *quantity == 0.into()));

                    value!({
                        "$model": "App\\Models\\Inventory\\StockBatch",
                        "relations": {
                            "branch_id": draft.branch_id,
                            "product_id": draft.product_id,
                            "sale_price": draft.sale_price.map(|price| price.with_scale(2).to_string()),
                            "discount_limit_price": draft.discount_limit_price.map(|price| price.with_scale(2).to_string()),
                            "status_id": draft.status_id,
                            "notes": draft.notes,
                        },
                    })
                }
                Some(lot) => args::model(&lot),
                None => Value::Null,
            }
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}
