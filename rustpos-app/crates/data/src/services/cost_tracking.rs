//! `App\Services\CostTracking`: whether the workspace records what its goods cost.

use laravel::db::IntoExpr;
use laravel::model::{Changes, Column, Draft};
use serde_json::Value;

use crate::support::{exceptions, json};
use crate::tenancy::context;

/// `disabled`, `optional` or `required`.
pub async fn mode() -> laravel::Result<String> {
    let settings = context::current().settings().await?;

    Ok(settings.map_or_else(|| "optional".to_owned(), |settings| settings.cost_tracking_mode.clone()))
}

pub async fn enabled() -> laravel::Result<bool> {
    Ok(mode().await? != "disabled")
}

/// The purchase cost to record for received goods, from what a form or a row gives. `None` when
/// it's unknown, or when the workspace doesn't track costs.
pub async fn validate_receipt(cost: &Value) -> laravel::Result<Option<f64>> {
    let mode = mode().await?;
    if mode == "disabled" {
        return Ok(None);
    }
    if cost.is_null() || cost == "" {
        if mode == "required" {
            return Err(exceptions::invalid(
                "unit_cost",
                "A purchase cost is required. Enter 0 for verified zero cost.",
            ));
        }

        return Ok(None);
    }

    json::numeric(cost)
        .filter(|cost| cost.is_finite() && *cost >= 0.0)
        .map(Some)
        .ok_or_else(|| exceptions::invalid("unit_cost", "Purchase cost must be a valid non-negative number."))
}

/// `guard()` for a new row, in its `creating` hook: without cost tracking, no cost is stored.
pub async fn guard_new<M, T>(draft: &mut Draft<M>, columns: &[Column<M, Option<T>>]) -> laravel::Result<()>
where
    Option<T>: IntoExpr + Clone + Send + Sync + 'static,
{
    if !enabled().await? {
        for column in columns {
            draft.set(*column, None);
        }
    }

    Ok(())
}

/// `guard()` for one column of a changed row, in its `updating` hook: without cost tracking, the
/// column keeps its stored value.
///
/// ```ignore
/// cost_tracking::guard_changed(&mut self.batch_cost, changes, Self::batch_cost).await?;
/// ```
pub async fn guard_changed<M, T: Clone + 'static>(
    field: &mut T,
    changes: &Changes<M>,
    column: Column<M, T>,
) -> laravel::Result<()> {
    if changes.has(column) && !enabled().await? {
        *field = changes.old(column).clone();
    }

    Ok(())
}
