//! The services that write stock off, take it out or add it: damage, withdrawals and new lots.

use app::models::catalog::Product;
use app::models::returns::ReturnItem;
use app::services::stock_adjustment_service::{self, Correction};
use app::services::{damage_service, new_lot_adjustment, stock_withdrawal_service};
use app::support::{mixed, serial_input};
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn damage(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let recorded = match method {
        "recordManual" => damage_service::record_manual(&args.to(0, "data")).await,
        "recordFromReturn" => match args.model::<ReturnItem>(0, "line").await {
            Ok(line) => damage_service::record_from_return(&line, args.to(1, "branchId")).await,
            Err(error) => Err(error),
        },
        _ => return None,
    };

    json(recorded.map(|damage| args::model(&damage)))
}

pub async fn withdrawal(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "create" {
        return None;
    }
    let (reason, note) = (args.text(2, "reason"), args.to::<Option<String>>(4, "note"));
    let items: Vec<stock_withdrawal_service::WithdrawalLine> = args.to(3, "items");
    let (branch_id, recipient_id) = (args.to(0, "branchId"), args.to(1, "recipientUserId"));
    let created = stock_withdrawal_service::create(branch_id, recipient_id, &reason, &items, note.as_deref()).await;

    json(created.map(|withdrawal| args::model(&withdrawal)))
}

pub async fn new_lot(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(match method {
        "allowedFor" => match args.optional_model::<Product>(0, "product").await {
            Ok(product) => new_lot_adjustment::allowed_for(product.as_ref()).await.map(Value::from),
            Err(error) => Err(error),
        },
        "add" => add_lot(args).await,
        _ => return None,
    })
}

async fn add_lot(args: &Args) -> laravel::Result<Value> {
    let product = args.model::<Product>(0, "product").await?;
    let adjustment = new_lot_adjustment::add(&product, args.to(1, "branchId"), &args.to(2, "data")).await?;

    Ok(args::model(&adjustment))
}

pub async fn serials(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let raw = args.get(0, "raw");

    json(Ok(match method {
        "numbers" => value!(serial_input::numbers(raw)),
        "ids" => value!(serial_input::ids(raw)),
        _ => return None,
    }))
}

pub async fn corrections(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(
        async {
            Ok(match method {
                "apply" => {
                    let data = args.get(0, "data");
                    let correction = Correction {
                        branch_id: mixed::id(&data["branch_id"]).unwrap_or_default(),
                        product_id: mixed::id(&data["product_id"]).unwrap_or_default(),
                        unit_id: mixed::id(&data["unit_id"]),
                        stock_batch_id: mixed::id(&data["stock_batch_id"]),
                        new_stock: mixed::float(&data["new_stock"]),
                        adjustment_reason_id: mixed::id(&data["adjustment_reason_id"]),
                        note: data["note"].as_str().map(str::to_owned),
                    };

                    args::model(&stock_adjustment_service::apply(&correction).await?)
                }
                "reverse" => {
                    stock_adjustment_service::reverse(&args.model(0, "adjustment").await?).await?;

                    Value::Null
                }
                method => panic!("StockAdjustmentResource has no {method}"),
            })
        }
        .await,
    )
}
