//! `App\Services\DamageService`: stock that is written off because it's damaged.

use data::models::catalog::Product;
use data::models::inventory::{Damage, Grn, GrnItem, ProductSerial, StockBatch};
use data::models::lookups::{DamageReason, GrnStatus, MovementType, ReturnReason};
use data::models::returns::ReturnItem;
use data::services::{audit_log, document_number_service};
use data::support::{exceptions, lazy, php, serial_input, shared};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::model::{Relation, create};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::stock_columns::{cost, price, quantity as units};
use crate::stock_exceptions::StockReferenceException;
use crate::{batch_service, serial_service, stock_movement_service, unit_conversion_service};

/// A damage entry from its form: PHP's `$data` array.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct DamageData {
    pub branch_id: u64,
    pub product_id: u64,
    pub damage_reason_code: Option<String>,
    pub quantity: f64,
    pub unit_cost: Option<f64>,
    pub unit_id: Option<u64>,
    pub note: Option<String>,
    pub stock_batch_id: Option<u64>,
    /// As the form gives them. See [`serial_input::ids`].
    pub serial_ids: Value,
}

/// Records damage that somebody entered, and takes it out of the stock.
///
/// It must name the lot. With serials it writes one [`Damage`] per serial instead, whatever
/// `quantity` says, and returns the last.
pub async fn record_manual(data: &DamageData) -> laravel::Result<Damage> {
    shared::transaction(async |_| {
        let product = Product::scoped().await?.find(data.product_id).await?;

        let mut last = None;
        for serial_id in serial_input::ids(&data.serial_ids) {
            let serial = ProductSerial::scoped().await?.find_or_fail(serial_id).await?;
            last = Some(record_one(data, 1.0, serial.stock_batch_id, Some(serial_id)).await?);
        }
        if let Some(last) = last {
            return Ok(last);
        }

        let Some(stock_batch_id) = data.stock_batch_id.filter(|id| *id != 0) else {
            let name = product.map_or_else(|| format!("Product #{}", data.product_id), |product| product.name);

            return Err(StockReferenceException::lot(
                Some(data.product_id),
                format!("{name} has no lot selected — pick the consignment being written off."),
            )
            .into());
        };

        record_one(data, data.quantity, Some(stock_batch_id), None).await
    })
    .await
}

async fn record_one(
    data: &DamageData,
    quantity: f64,
    stock_batch_id: Option<u64>,
    product_serial_id: Option<u64>,
) -> laravel::Result<Damage> {
    let reason = match &data.damage_reason_code {
        Some(code) => DamageReason::find_by_code(code).await?,
        None => None,
    };
    let unit_cost = match data.unit_cost {
        Some(unit_cost) => unit_cost,
        None => latest_purchase_cost(data.product_id).await?.unwrap_or(0.0),
    };
    let total = quantity * unit_cost;

    let damage = create!(Damage {
        damage_number: document_number_service::next("damage").await?,
        branch_id: data.branch_id,
        product_id: data.product_id,
        unit_id: data.unit_id,
        stock_batch_id,
        product_serial_id,
        damage_reason_id: reason.map(|reason| reason.id),
        quantity_damaged: units(quantity)?,
        unit_cost: cost(unit_cost)?,
        total_damage_cost: price(total)?,
        source_type: "manual",
        note: data.note.clone(),
        recorded_by: context::current().user_id(),
    })
    .await?;

    let product = Product::scoped().await?.find(data.product_id).await?;
    let base_quantity = match (product, data.unit_id.filter(|id| *id != 0)) {
        (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?,
        _ => quantity,
    };

    stock_movement_service::record(
        data.branch_id,
        data.product_id,
        MovementType::DAMAGE,
        -base_quantity,
        Some(unit_cost),
        Some(Damage::PHP_CLASS),
        Some(damage.id),
        Some(&damage.damage_number),
        data.note.as_deref(),
        None,
        None,
        stock_batch_id,
        false,
    )
    .await?;

    if let Some(stock_batch_id) = stock_batch_id.filter(|id| *id != 0) {
        let mut batch = StockBatch::scoped().await?.find_or_fail(stock_batch_id).await?;
        batch_service::mark_damaged(&mut batch, base_quantity).await?;
    }
    if let Some(product_serial_id) = product_serial_id {
        let mut serial = ProductSerial::scoped().await?.find_or_fail(product_serial_id).await?;
        serial_service::mark_damaged(&mut serial, data.note.as_deref().unwrap_or("")).await?;
    }

    audit_log::record(
        "damage.recorded",
        &damage,
        json!({
            "reference": damage.damage_number,
            "cost": php::float_to_string(total),
        }),
    )
    .await?;

    Ok(damage)
}

/// Writes off what a customer returned damaged. The return has recorded the units as returned
/// already, so that they never become stock to sell. `branch_id` 0 moves no stock.
pub async fn record_from_return(line: &ReturnItem, branch_id: u64) -> laravel::Result<Damage> {
    shared::transaction(async |_| {
        let returned_for = lazy::one(line.reason.try_loaded(), line.return_reason_id).await?;
        let reason_code = match returned_for.as_ref().map(|reason: &ReturnReason| reason.code.as_str()) {
            Some(ReturnReason::DAMAGE_TRANSIT) => DamageReason::TRANSIT,
            Some(ReturnReason::DAMAGE_WAREHOUSE) => DamageReason::WAREHOUSE,
            Some(ReturnReason::DAMAGE_CUSTOMER) => DamageReason::CUSTOMER,
            _ => DamageReason::OTHER,
        };
        let reason = DamageReason::find_by_code(reason_code).await?;

        let quantity = php::float(line.quantity.clone());
        let source = lazy::one(line.invoice_item.try_loaded(), line.invoice_item_id).await?;
        let unit_cost = source.and_then(|source| {
            let cogs_total = php::float(source.cogs_total?);

            Some(cogs_total / php::float(source.quantity).max(0.000001))
        });
        let total = unit_cost.map(|unit_cost| quantity * unit_cost);
        let product = lazy::one_with_trashed(line.product.try_loaded(), line.product_id).await?;
        let base_quantity = match (product, line.unit_id) {
            (Some(product), Some(unit_id)) => {
                unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?
            }
            _ => quantity,
        };

        let damage = create!(Damage {
            damage_number: document_number_service::next("damage").await?,
            branch_id,
            product_id: line.product_id,
            unit_id: line.unit_id,
            damage_reason_id: reason.map(|reason| reason.id),
            stock_batch_id: line.stock_batch_id,
            product_serial_id: line.product_serial_id,
            quantity_damaged: line.quantity.clone(),
            unit_cost: unit_cost.map(cost).transpose()?,
            total_damage_cost: total.map(price).transpose()?,
            source_type: "return_item",
            source_id: line.id,
            recorded_by: context::current().user_id(),
        })
        .await?;

        if branch_id > 0 {
            stock_movement_service::record(
                branch_id,
                line.product_id.unwrap_or(0),
                MovementType::DAMAGE,
                -base_quantity,
                total.map(|total| total / base_quantity.max(0.000001)),
                Some(Damage::PHP_CLASS),
                Some(damage.id),
                Some(&damage.damage_number),
                None,
                None,
                None,
                line.stock_batch_id,
                false,
            )
            .await?;

            // The units left `available_quantity` when they were sold, so only the damaged ones
            // are counted here.
            if line.stock_batch_id.is_some() {
                let Some(mut batch) = lazy::one(line.stock_batch.try_loaded(), line.stock_batch_id).await? else {
                    return Err(null_argument("BatchService::markDamagedReturn", "batch", "StockBatch"));
                };
                batch_service::mark_damaged_return(&mut batch, base_quantity).await?;
            }
            if let Some(serial_id) = line.product_serial_id {
                let serial = match line.serial.try_loaded() {
                    Some(serial) => serial.clone(),
                    None => {
                        // A sold serial has no branch, and the return itself says that it may be used.
                        let without = Without {
                            branch: true,
                            soft_deletes: true,
                            ..Without::default()
                        };

                        ProductSerial::scoped_without(without).await?.find(serial_id).await?
                    }
                };
                let Some(mut serial) = serial else {
                    return Err(null_argument("SerialService::receiveReturn", "serial", "ProductSerial"));
                };
                serial_service::receive_return(&mut serial, line.return_id, branch_id, true).await?;
            }
        }

        audit_log::record(
            "damage.from_return",
            &damage,
            json!({
                "return_item_id": line.id,
                "cost": total.map_or_else(String::new, php::float_to_string),
            }),
        )
        .await?;

        Ok(damage)
    })
    .await
}

/// The cost of the product's last receipt. A deleted GRN keeps its lines, so its status says it.
async fn latest_purchase_cost(product_id: u64) -> laravel::Result<Option<f64>> {
    let cost = GrnItem::scoped()
        .await?
        .filter(GrnItem::product_id.eq(product_id))
        .filter(GrnItem::unit_cost.is_not_null())
        .filter(GrnItem::grn.exists_where(Grn::visible().await? & Grn::grn_status_id.ne(GrnStatus::DELETED as u16)))
        .order_by(GrnItem::id.desc())
        .value(GrnItem::unit_cost)
        .await?;

    Ok(cost.flatten().map(php::float))
}

/// PHP passes the null of a lot or serial that is gone to a method that needs one.
fn null_argument(method: &str, name: &str, class: &str) -> laravel::Error {
    exceptions::exception(
        "TypeError",
        format!(
            "App\\Services\\{method}(): Argument #1 (${name}) must be of type App\\Models\\Inventory\\{class}, null given"
        ),
    )
}
