//! `App\Services\StockMovementService`: the only code that changes `branch_stock.quantity`.
//!
//! [`record`] locks the row of the branch and product, checks and changes its quantity, and writes
//! the movement and an audit log entry, all in one transaction.

use data::models::catalog::Product;
use data::models::lookups::MovementType;
use data::models::{BranchStock, StockMovement};
use data::services::audit_log;
use data::support::{clock, exceptions, php, shared};
use data::tenancy::{Scoped, context};
use laravel::model::{create, update};
use serde_json::json;

use crate::stock_columns::{cost, quantity};
use crate::stock_exceptions::InsufficientStockException;

/// Records a stock movement. A positive `quantity_change` comes in, a negative one goes out.
///
/// Where PHP takes a model as `$referenceType`, pass its class and id: `Some(Damage::PHP_CLASS)`
/// and `Some(damage.id)`. `stock_batch_id` names the lot that the units belong to.
///
/// Outgoing stock fails with an [`InsufficientStockException`] when it would leave less than
/// nothing, unless `allow_negative_stock`. Incoming stock may reduce a deficit.
#[allow(clippy::too_many_arguments)]
pub async fn record(
    branch_id: u64,
    product_id: u64,
    movement_type_code: &str,
    quantity_change: f64,
    unit_cost: Option<f64>,
    reference_type: Option<&str>,
    reference_id: Option<u64>,
    reference_number: Option<&str>,
    note: Option<&str>,
    product_name: Option<&str>,
    branch_name: Option<&str>,
    stock_batch_id: Option<u64>,
    allow_negative_stock: bool,
) -> laravel::Result<StockMovement> {
    let Some(movement_type_id) = MovementType::id_of(movement_type_code).await? else {
        return Err(exceptions::invalid_argument(format!(
            "Unknown movement type code: {movement_type_code}"
        )));
    };

    shared::transaction(async |_| {
        // The branch may be another one than the user's (a transfer's destination), so the branch
        // scope is off.
        let stock = BranchStock::everywhere()
            .await?
            .filter(BranchStock::branch_id.eq(branch_id))
            .filter(BranchStock::product_id.eq(product_id))
            .lock_for_update()
            .first()
            .await?;

        let before = stock.as_ref().map_or(0.0, |stock| php::float(stock.quantity.clone()));
        let after = before + quantity_change;
        if !allow_negative_stock && after < 0.0 && !(before < 0.0 && quantity_change > 0.0) {
            return Err(InsufficientStockException::new(branch_id, product_id, before, quantity_change.abs()).into());
        }

        match stock {
            Some(mut stock) => {
                update!(stock {
                    quantity: quantity(after)?
                })
                .await?
            }
            None => {
                create!(BranchStock {
                    branch_id,
                    product_id,
                    quantity: quantity(after)?,
                })
                .await?;
            }
        }

        // The product's base unit at the time of the movement.
        let unit_id = Product::scoped()
            .await?
            .find(product_id)
            .await?
            .and_then(|product| product.base_unit_id);

        let movement = create!(StockMovement {
            branch_id,
            product_id,
            stock_batch_id,
            movement_type_id,
            reference_type: reference_type.map(str::to_owned),
            reference_id,
            reference_number: reference_number.map(str::to_owned),
            quantity_before: quantity(before)?,
            quantity_change: quantity(quantity_change)?,
            quantity_after: quantity(after)?,
            unit_id,
            unit_cost: unit_cost.map(cost).transpose()?,
            note: note.map(str::to_owned),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;

        let movement_type = MovementType::scoped().await?.find(movement_type_id).await?;
        let (type_name, type_code) = movement_type.map_or(
            (movement_type_code.to_owned(), movement_type_code.to_owned()),
            |found| (found.name, found.code),
        );
        audit_log::record(
            "stock.movement",
            &movement,
            json!({
                "product": product_name.map_or_else(|| format!("Product#{product_id}"), str::to_owned),
                "branch": branch_name.map_or_else(|| format!("Branch#{branch_id}"), str::to_owned),
                "movement_type": type_name,
                "movement_code": type_code,
                "quantity_before": before,
                "quantity_change": quantity_change,
                "quantity_after": after,
                "reference_number": reference_number,
                "note": note,
            }),
        )
        .await?;

        Ok(movement)
    })
    .await
}
