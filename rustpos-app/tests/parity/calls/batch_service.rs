use app::models::inventory::StockBatch;
use app::services::batch_service::{self as service, Allocation};
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run(method, args).await)
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    let batch = || args.model::<StockBatch>(0, "batch");
    let quantity = || args.float(1, "quantity");
    let product_id = || args.to::<u64>(0, "productId");
    let branch_id = || args.to::<u64>(1, "branchId");
    let expiry_tracked = || args.to::<Option<bool>>(3, "expiryTracked");

    Ok(match method {
        "createFromGrn" => args::model(&service::create_from_grn(&args.to(0, "data")).await?),
        "updateFromGrn" => args::model(&service::update_from_grn(&mut batch().await?, &args.to(1, "data")).await?),
        "allocate" => allocations(
            service::allocate(product_id(), branch_id(), args.float(2, "quantity"), expiry_tracked()).await?,
        ),
        "allocateUnified" => {
            allocations(service::allocate_unified(product_id(), branch_id(), args.float(2, "quantity")).await?)
        }
        "sellableFor" => {
            let expiry_tracked = args.to(2, "expiryTracked");
            let include_empty = args.to::<Option<bool>>(3, "includeEmpty").unwrap_or(false);

            args::models(&service::sellable_for(product_id(), branch_id(), expiry_tracked, include_empty).await?)
        }
        "frontLotId" => {
            let expiry_tracked = args.to(2, "expiryTracked");
            let include_empty = args.to::<Option<bool>>(3, "includeEmpty").unwrap_or(false);

            value!(service::front_lot_id(product_id(), branch_id(), expiry_tracked, include_empty).await?)
        }
        "priceRangesFor" => {
            let product_ids: Vec<u64> = args.to(0, "productIds");

            value!(service::price_ranges_for(&product_ids, args.to(1, "branchId")).await?)
        }
        "costRangesFor" => {
            let product_ids: Vec<u64> = args.to(0, "productIds");

            value!(service::cost_ranges_for(&product_ids, args.to(1, "branchId")).await?)
        }
        "reserve" => value!(service::reserve(&mut batch().await?, quantity()).await?),
        "release" => value!(service::release(&mut batch().await?, quantity()).await?),
        "consume" => value!(service::consume(&mut batch().await?, quantity()).await?),
        "reverseReceipt" => {
            let total = args.optional_float(2, "receiptTotal");

            value!(service::reverse_receipt(&mut batch().await?, quantity(), total).await?)
        }
        "restock" => {
            let unit_cost = args.optional_float(2, "originalUnitCost");

            value!(service::restock(&mut batch().await?, quantity(), unit_cost).await?)
        }
        "receiveMore" => value!(service::receive_more(&mut batch().await?, quantity()).await?),
        "markDamagedReturn" => value!(service::mark_damaged_return(&mut batch().await?, quantity()).await?),
        "reverseDamagedReturn" => value!(service::reverse_damaged_return(&mut batch().await?, quantity()).await?),
        "findCounterpart" => optional(service::find_counterpart(&batch().await?, branch_id()).await?),
        "transferPortion" => {
            let to = args.to(2, "toBranchId");

            args::model(&service::transfer_portion(&mut batch().await?, quantity(), to).await?)
        }
        "adjust" => value!(service::adjust(&mut batch().await?, args.float(1, "newAvailableQuantity")).await?),
        "markDamaged" => value!(service::mark_damaged(&mut batch().await?, quantity()).await?),
        "reverseDamage" => value!(service::reverse_damage(&mut batch().await?, quantity()).await?),
        "markExpired" => value!(service::mark_expired(&mut batch().await?).await?),
        "recall" => value!(service::recall(&mut batch().await?, &args.text(1, "reason")).await?),
        "deactivate" => {
            let reason = args.to::<Option<String>>(1, "reason");

            value!(service::deactivate(&mut batch().await?, reason.as_deref()).await?)
        }
        "reactivate" => value!(service::reactivate(&mut batch().await?).await?),
        "flagExpiredBatches" => value!(service::flag_expired_batches().await?),
        "reconcileQuantities" => {
            let fix = args.to::<Option<bool>>(0, "fix").unwrap_or(false);

            value!(service::reconcile_quantities(fix).await?)
        }
        "productIsBatchTracked" => value!(service::product_is_batch_tracked(product_id()).await?),
        "unifiedBatchFor" => optional(service::unified_batch_for(product_id(), branch_id()).await?),
        "upsertUnifiedFromGrn" => args::model(&service::upsert_unified_from_grn(&args.to(0, "data")).await?),
        "setUnifiedSalePrice" => {
            let product = args.model(0, "product").await?;

            value!(service::set_unified_sale_price(&product, args.float(1, "price")).await?)
        }
        "setUnifiedSalePriceForBranch" => {
            let product = args.model(0, "product").await?;
            let price = args.float(2, "price");

            value!(service::set_unified_sale_price_for_branch(&product, branch_id(), price).await?)
        }
        "consumeUnified" => {
            optional(service::consume_unified(product_id(), branch_id(), args.float(2, "quantity")).await?)
        }
        "restockUnified" => {
            optional(service::restock_unified(product_id(), branch_id(), args.float(2, "quantity")).await?)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

fn allocations(allocations: Vec<Allocation>) -> Value {
    allocations
        .iter()
        .map(|part| value!({ "batch_id": part.batch_id, "batch": args::model(&part.batch), "quantity": part.quantity }))
        .collect()
}

fn optional(batch: Option<StockBatch>) -> Value {
    batch.as_ref().map_or(Value::Null, args::model)
}
