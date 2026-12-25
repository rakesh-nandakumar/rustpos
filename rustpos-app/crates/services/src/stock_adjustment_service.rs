//! The stock count corrections of PHP's `StockAdjustmentResource`: `apply()` and `reverse()`.

use laravel::model::create;
use serde_json::json;

use crate::models::inventory::{StockAdjustment, StockBatch};
use crate::models::lookups::MovementType;
use crate::stock_columns::quantity as units;
use crate::support::{exceptions, php, shared};
use crate::tenancy::Scoped;
use crate::{audit_log, batch_service, stock_movement_service};

/// A lot's count, corrected.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Correction {
    pub branch_id: u64,
    pub product_id: u64,
    pub unit_id: Option<u64>,
    pub stock_batch_id: Option<u64>,
    pub new_stock: f64,
    pub adjustment_reason_id: Option<u64>,
    pub note: Option<String>,
}

/// Records the correction, and sets the lot and the branch's stock to the new count.
pub async fn apply(correction: &Correction) -> laravel::Result<StockAdjustment> {
    let refuse = |message: &str| Err(exceptions::invalid("stock_batch_id", message));

    shared::transaction(async |_| {
        let Some(batch_id) = correction.stock_batch_id else {
            return refuse("Select which lot you are adjusting — stock is corrected lot by lot.");
        };
        // The caller names the branch, which may be another one than the user's.
        let Some(mut batch) = StockBatch::everywhere().await?.find(batch_id).await? else {
            return refuse("The selected batch could not be found.");
        };
        if batch.branch_id != correction.branch_id {
            return refuse("The selected batch does not belong to the chosen branch.");
        }
        if batch.product_id != correction.product_id {
            return refuse("The selected batch does not belong to the chosen product.");
        }
        // The lot picker hides these, but a form may have loaded before the lot was deactivated.
        if batch.is_inactive().await? {
            return refuse("This lot is deactivated. Reactivate it from Stock Batches before correcting its count.");
        }

        let before = php::float(batch.available_quantity.clone());
        let difference = correction.new_stock - before;
        let adjustment = create!(StockAdjustment {
            branch_id: correction.branch_id,
            product_id: correction.product_id,
            unit_id: correction.unit_id,
            adjustment_reason_id: correction.adjustment_reason_id,
            stock_batch_id: batch.id,
            before_stock: units(before)?,
            new_stock: units(correction.new_stock)?,
            diff: units(difference)?,
            note: correction.note.clone(),
        })
        .await?;

        if difference != 0.0 {
            let note = correction.note.as_deref();
            move_stock(&adjustment, MovementType::ADJUSTMENT, difference, note).await?;
            batch_service::adjust(&mut batch, correction.new_stock).await?;
        }

        Ok(adjustment)
    })
    .await
}

/// Undoes a correction that is about to be deleted.
pub async fn reverse(adjustment: &StockAdjustment) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let difference = php::float(adjustment.diff.clone());
        if difference != 0.0 {
            let note = Some("Adjustment deletion reversal");
            move_stock(adjustment, MovementType::ADJUSTMENT_REVERSAL, -difference, note).await?;

            if let Some(batch_id) = adjustment.stock_batch_id
                && let Some(mut batch) = StockBatch::everywhere().await?.find(batch_id).await?
            {
                batch_service::adjust(&mut batch, php::float(adjustment.before_stock.clone())).await?;
            }
        }

        let context = json!({
            "branch_id": adjustment.branch_id,
            "product_id": adjustment.product_id,
            "diff_reversed": php::float_to_string(difference),
        });
        audit_log::record("stock_adjustment.deleted", adjustment, context).await?;

        Ok(())
    })
    .await
}

async fn move_stock(adjustment: &StockAdjustment, kind: &str, change: f64, note: Option<&str>) -> laravel::Result<()> {
    stock_movement_service::record(
        adjustment.branch_id,
        adjustment.product_id.unwrap_or_default(),
        kind,
        change,
        None,
        Some(StockAdjustment::PHP_CLASS),
        Some(adjustment.id),
        None,
        note,
        None,
        None,
        adjustment.stock_batch_id,
        false,
    )
    .await?;

    Ok(())
}
