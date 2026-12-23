//! `App\Services\NewLotAdjustment`: adds a new lot with its stock to a product at a branch.
//!
//! The lot starts empty, and a stock adjustment takes it to the quantity entered. So the Stock
//! Adjustments list shows where the stock came from, and deleting the adjustment takes it away.

use data::models::catalog::Product;
use data::models::inventory::StockAdjustment;
use data::models::lookups::{AdjustmentReason, MovementType};
use data::services::{audit_log, cost_tracking};
use data::support::{exceptions, json as php_json, mixed, php, serial_input, shared};
use data::tenancy::{Scoped, context};
use laravel::model::{create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime};
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::batch_service::{self, BatchData};
use crate::stock_columns::quantity as units;
use crate::{discount_limits, stock_movement_service};

/// The new lot as its form gives it. A blank box may be `null` or `""`.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct NewLotData {
    pub quantity: Value,
    pub sale_price: Value,
    pub batch_cost: Value,
    pub expiry_date: Value,
    pub manufacture_date: Value,
    pub adjustment_reason_id: Value,
    pub note: Value,
}

/// Whether new lots can be added to the product here. Only a product with batch tracking has lots,
/// and one with serials needs a number per unit, which an adjustment can't take.
pub async fn allowed_for(product: Option<&Product>) -> laravel::Result<bool> {
    let Some(product) = product else {
        return Ok(false);
    };
    let tracking = product.tracking().await?;

    Ok(tracking.is_batch_tracked && !tracking.is_serial_tracked)
}

pub async fn add(product: &Product, branch_id: u64, data: &NewLotData) -> laravel::Result<StockAdjustment> {
    if !allowed_for(Some(product)).await? {
        return Err(exceptions::invalid(
            "quantity",
            format!(
                "“{}” does not take new lots here: it is not batch-tracked, or its units carry serial numbers.",
                product.name
            ),
        ));
    }
    laravel::abort_unless(context::current().can_access_branch(branch_id).await?, 403)?;

    let clean = validate(data, product.tracks_expiry().await?)?;
    let cost = cost_tracking::validate_receipt(&blank_as_null(&data.batch_cost)).await?;
    let quantity = php::round(clean.quantity, 4);
    let sale_price = clean.sale_price;

    // The new lot goes on sale under the limits that the product already has at the branch.
    let limited = discount_limits::enabled().await?;
    let limit = if limited {
        discount_limits::shelf_limit(product.id, branch_id).await?
    } else {
        None
    };
    let minimum = if limited {
        discount_limits::shelf_minimum(product.id, branch_id).await?
    } else {
        None
    };
    let reason_id = reason_id(&data.adjustment_reason_id).await?;

    shared::transaction(async |_| {
        let note = clean.note.as_deref().unwrap_or("New lot added");
        let mut lot = batch_service::create_from_grn(&BatchData {
            branch_id,
            product_id: product.id,
            manufacture_date: clean.manufacture_date,
            expiry_date: clean.expiry_date,
            received_quantity: 0.0,
            batch_cost: cost,
            sale_price: Some(sale_price),
            discount_limit_price: limit.map(|limit| limit.min(sale_price)),
            min_sale_price: minimum.map(|minimum| minimum.min(sale_price)),
            grn_item_id: None,
            grn_id: None,
            notes: Some(note.to_owned()),
        })
        .await?;

        let adjustment = create!(StockAdjustment {
            branch_id,
            product_id: product.id,
            adjustment_reason_id: reason_id,
            stock_batch_id: lot.id,
            before_stock: Decimal::from(0),
            new_stock: units(quantity)?,
            diff: units(quantity)?,
            note,
        })
        .await?;

        stock_movement_service::record(
            branch_id,
            product.id,
            MovementType::ADJUSTMENT,
            quantity,
            cost,
            Some(StockAdjustment::PHP_CLASS),
            Some(adjustment.id),
            None,
            Some(note),
            None,
            None,
            Some(lot.id),
            false,
        )
        .await?;

        batch_service::adjust(&mut lot, quantity).await?;
        update!(lot {
            received_quantity: units(quantity)?
        })
        .await?;

        audit_log::record(
            "batch.added_by_adjustment",
            &lot,
            json!({
                "branch_id": branch_id,
                "product": product.name,
                "new_lot": lot.internal_batch_number,
                "before_stock": 0,
                "new_stock": quantity,
                "diff": quantity,
                "note": note,
            }),
        )
        .await?;

        Ok(adjustment)
    })
    .await
}

/// The reason that was picked, or "Found", or the first one.
async fn reason_id(picked: &Value) -> laravel::Result<Option<u64>> {
    if !mixed::blank(picked) {
        return Ok(u64::try_from(serial_input::int(picked)).ok());
    }
    let found = AdjustmentReason::scoped()
        .await?
        .filter(AdjustmentReason::code.eq(AdjustmentReason::FOUND))
        .value(AdjustmentReason::id)
        .await?;
    if found.is_some() {
        return Ok(found);
    }

    AdjustmentReason::scoped()
        .await?
        .order_by(AdjustmentReason::sort_order)
        .value(AdjustmentReason::id)
        .await
}

/// The new lot, checked.
struct Clean {
    quantity: f64,
    sale_price: f64,
    expiry_date: Option<Date>,
    manufacture_date: Option<Date>,
    note: Option<String>,
}

fn validate(data: &NewLotData, tracks_expiry: bool) -> laravel::Result<Clean> {
    let mut errors = InvalidInput::new();

    let quantity = &data.quantity;
    if required(
        &mut errors,
        "quantity",
        quantity,
        "Enter how many units the new lot holds.",
    ) {
        let number = php_json::numeric(quantity);
        if number.is_none() {
            errors.add("quantity", "The quantity field must be a number.");
        }
        if number.is_none_or(|number| number <= 0.0) {
            errors.add("quantity", "The new lot needs a quantity above zero.");
        }
        if size(quantity) > 99_999_999.99 {
            errors.add("quantity", "The quantity field must not be greater than 99999999.99.");
        }
    }

    let sale_price = &data.sale_price;
    if required(
        &mut errors,
        "sale_price",
        sale_price,
        "Enter the selling price of the new lot.",
    ) {
        if php_json::numeric(sale_price).is_none() {
            errors.add("sale_price", "The sale price field must be a number.");
        }
        if size(sale_price) < 0.01 {
            errors.add("sale_price", "The selling price of the new lot must be above zero.");
        }
        if size(sale_price) > 9_999_999_999.99 {
            errors.add(
                "sale_price",
                "The sale price field must not be greater than 9999999999.99.",
            );
        }
    }

    let missing = "This product expires: enter the expiry date of the new lot.";
    let mut expiry_date = None;
    if !tracks_expiry || required(&mut errors, "expiry_date", &data.expiry_date, missing) {
        expiry_date = date(&mut errors, "expiry_date", &data.expiry_date);
    }
    let manufacture_date = date(&mut errors, "manufacture_date", &data.manufacture_date);

    let note = blank_as_null(&data.note);
    if !note.is_null() && !note.is_string() {
        errors.add("note", "The note field must be a string.");
    }
    if note.as_str().is_some_and(|note| note.chars().count() > 500) {
        errors.add("note", "The note field must not be greater than 500 characters.");
    }

    if !errors.is_empty() {
        return Err(errors.into());
    }

    Ok(Clean {
        quantity: mixed::float(quantity),
        sale_price: mixed::float(sale_price),
        expiry_date,
        manufacture_date,
        note: note.as_str().filter(|note| php::filled(Some(note))).map(str::to_owned),
    })
}

/// `$value === '' ? null : $value`: a date column would take `''` as now.
fn blank_as_null(value: &Value) -> Value {
    if value == "" { Value::Null } else { value.clone() }
}

/// Laravel's `required`. Its other rules don't run for a field that has no value.
fn required(errors: &mut InvalidInput, field: &str, value: &Value, message: &str) -> bool {
    let missing = mixed::blank(value);
    if missing {
        errors.add(field, message);
    }

    !missing
}

/// `nullable|date`, for the forms a date field submits: `2027-05-01`, with or without a time.
fn date(errors: &mut InvalidInput, field: &str, value: &Value) -> Option<Date> {
    let value = blank_as_null(value);
    if mixed::blank(&value) {
        return None;
    }
    let text = mixed::text(&value);
    let text = php::trim(&text);
    let date = text
        .parse::<Date>()
        .or_else(|_| text.parse::<DateTime>().map(|time| time.date()));
    if date.is_err() {
        let name = field.replace('_', " ");
        errors.add(field, format!("The {name} field must be a valid date."));
    }

    date.ok()
}

/// What Laravel compares with a limit: the number, or the length of a text that isn't one.
fn size(value: &Value) -> f64 {
    php_json::numeric(value).unwrap_or_else(|| mixed::text(value).chars().count() as f64)
}
