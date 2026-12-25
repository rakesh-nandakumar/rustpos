//! The product's lots: the "Pricing & lots" table, the one price of stock that is a single pool,
//! and what the edit page does with both.

use std::collections::HashMap;

use admin::prelude::*;
use laravel::numeric::Decimal;
use laravel::validation::InvalidInput;

use super::ProductResource;
use crate::models::catalog::Product;
use crate::models::inventory::{Grn, StockBatch};
use crate::models::lookups::Status;
use crate::panels::app::support::statuses::color_or_gray;
use crate::services::new_lot_adjustment::{self, NewLotData};
use crate::services::product_tracking_settings::forced_flags;
use crate::services::{audit_log, batch_service, cost_tracking, discount_limits, lot_pricing_service, price_settings};
use crate::support::{exceptions, json, php};
use crate::tenancy::context;

async fn of(product: &Product) -> laravel::Result<Builder<StockBatch>> {
    Ok(StockBatch::scoped()
        .await?
        .filter(StockBatch::product_id.eq(product.id)))
}

/// The lots that the table lists: active and parked ones, since a parked lot can be reactivated
/// there. The one that expires first comes first.
async fn listed(product: &Product) -> laravel::Result<Vec<StockBatch>> {
    let shown = StockBatch::with_status([Status::BATCH_ACTIVE, Status::BATCH_INACTIVE]).await?;

    StockBatch::fefo_order(of(product).await?.filter(shown)).get().await
}

/// The lots that carry the one price of a product without batches: its pool in each branch that the
/// user sees. Batches each have their own price on purpose, so such a product has none of these.
/// A parked or expired lot sells nothing, so its price doesn't matter.
pub async fn unified(product: &Product) -> laravel::Result<Vec<StockBatch>> {
    if product.tracks_batches().await? {
        return Ok(Vec::new());
    }

    of(product)
        .await?
        .filter(StockBatch::active().await?)
        .order_by(StockBatch::created_at.desc())
        .get()
        .await
}

pub async fn has_unified(product: Option<&Product>) -> laravel::Result<bool> {
    let Some(product) = product else {
        return Ok(false);
    };
    if product.tracks_batches().await? {
        return Ok(false);
    }

    of(product).await?.filter(StockBatch::active().await?).exists().await
}

/// The table's boxes as the form's state, by `l<lot id>`. `off` is the Max. Cashier Discount: the
/// Selling Price less the Last Price, which may be typed either way.
pub async fn rows(product: &Product) -> laravel::Result<Value> {
    let has_costs = cost_tracking::enabled().await?;
    let mut rows = serde_json::Map::new();
    for lot in listed(product).await? {
        let off = match (&lot.sale_price, &lot.discount_limit_price) {
            (Some(price), Some(limit)) => {
                let off = php::float(price.clone()) - php::float(limit.clone());
                json!(php::round(off.max(0.0), 2))
            }
            _ => json!(""),
        };
        rows.insert(
            format!("l{}", lot.id),
            json!({
                "cost": lot.batch_cost.as_ref().filter(|_| has_costs).map(Decimal::to_string),
                "price": lot.sale_price.as_ref().map(Decimal::to_string),
                "limit": lot.discount_limit_price.as_ref().map(Decimal::to_string),
                "minimum": lot.min_sale_price.as_ref().map(Decimal::to_string),
                "off": off,
            }),
        );
    }

    Ok(if rows.is_empty() { json!([]) } else { rows.into() })
}

/// What the table's view shows.
pub async fn table(cx: &Cx) -> laravel::Result<Value> {
    let Some(product) = cx.find_record::<Product>() else {
        return Ok(Value::Null);
    };
    let lots = listed(&product).await?;
    let has_costs = cost_tracking::enabled().await?;
    let has_levels = price_settings::cost_calculated().await?;
    let mut levels = serde_json::Map::new();
    if has_levels {
        for (id, level) in discount_limits::for_lots(&lots).await? {
            levels.insert(
                id.to_string(),
                json!({ "limit": level.limit, "minimum": level.minimum }),
            );
        }
    }
    let statuses = Status::scoped()
        .await?
        .filter(Status::id.is_in(lots.iter().filter_map(|lot| lot.status_id)))
        .get()
        .await?;
    let statuses: HashMap<u64, Status> = statuses.into_iter().map(|status| (status.id, status)).collect();
    let grns = Grn::scoped()
        .await?
        .filter(Grn::id.is_in(lots.iter().filter_map(|lot| lot.grn_id)))
        .get()
        .await?;
    let numbers: HashMap<u64, String> = grns.into_iter().map(|grn| (grn.id, grn.grn_number)).collect();

    let is_edit = cx.operation() == "edit" && can_edit(&product).await?;
    let current = context::current();
    let branches = current.branches().await?;
    let default_branch = match current.sole_branch_id().await? {
        Some(id) => Some(id),
        None => current.branch_id().await?,
    };
    let tracks_expiry = match forced_flags().await? {
        Some(forced) => forced.is_expiry_tracked,
        None => product.is_expiry_tracked,
    };
    let unit = super::form::unit(product.base_unit_id).await?;

    Ok(json!({
        "lots": lots.iter().map(|lot| {
            let status = lot.status_id.and_then(|id| statuses.get(&id));
            let is = |code: &str| status.is_some_and(|status| status.code == code);

            json!({
                "id": lot.id,
                "internal_batch_number": lot.internal_batch_number,
                "batch_cost": lot.batch_cost.as_ref().map(Decimal::to_string),
                "sale_price": lot.sale_price.as_ref().map(Decimal::to_string),
                "discount_limit_price": lot.discount_limit_price.as_ref().map(Decimal::to_string),
                "min_sale_price": lot.min_sale_price.as_ref().map(Decimal::to_string),
                "expiry_date": lot.expiry_date.map(|date| date.to_string()),
                "available_quantity": lot.available_quantity.to_string(),
                "status": status.map(|status| json!({ "name": status.name })),
                "status_lookup_color_of_status_status": color_or_gray(status.and_then(|status| status.color.as_deref())),
                "grn": lot.grn_id.and_then(|id| numbers.get(&id)).map(|number| json!({ "grn_number": number })),
                "is_active": is(Status::BATCH_ACTIVE),
                "is_inactive": is(Status::BATCH_INACTIVE),
                "has_available_stock": lot.has_available_stock(),
            })
        }).collect::<Vec<_>>(),
        "levels": levels,
        // Price levels come with calculated costs. With entered ones there's a Last Price, where the
        // business uses approval passwords.
        "limits": has_levels,
        "last_prices": price_settings::last_prices().await?,
        "product": { "baseUnit": unit },
        "can_toggle": allows("inventory_batches.deactivate").await?,
        "can_price": is_edit,
        // A new lot is stock that comes in with an adjustment, so it needs that permission too.
        "can_add_lot": is_edit
            && allows("isms_stock_adjustment.create").await?
            && new_lot_adjustment::allowed_for(Some(&product)).await?,
        "tracks_expiry": tracks_expiry,
        "cost_tracked": has_costs,
        "cost_tracking_enabled": has_costs,
        "branch_options": branches.iter().map(|branch| json!({ "id": branch.id, "name": branch.name })).collect::<Vec<_>>(),
        "default_branch_id": default_branch,
    }))
}

async fn can_edit(product: &Product) -> laravel::Result<bool> {
    ProductResource.can_edit(&Record::new(product.clone())).await
}

/// Writes the boxes to the lots that they change, by the same rules as the lot's own screen.
pub async fn save_rows(cx: &Cx, product: &Product, rows: &Value) -> laravel::Result<()> {
    let rows: HashMap<String, Value> = admin::value::entries(rows).into_iter().collect();
    if rows.is_empty() {
        return Ok(());
    }
    laravel::abort_unless(can_edit(product).await?, 403)?;

    let has_costs = cost_tracking::enabled().await?;
    let has_minimum = price_settings::cost_calculated().await?;
    let has_limit = has_minimum || price_settings::last_prices().await?;
    let ids: Vec<u64> = rows.keys().filter_map(|key| key.get(1..)?.parse().ok()).collect();
    let mut changed = 0;
    for lot in of(product).await?.filter(StockBatch::id.is_in(ids)).get().await? {
        let Some(row) = rows.get(&format!("l{}", lot.id)).filter(|row| row.is_object()) else {
            continue;
        };
        let is_same = same(&row["price"], &lot.sale_price)
            && (!has_costs || same(&row["cost"], &lot.batch_cost))
            && (!has_limit || same(&row["limit"], &lot.discount_limit_price))
            && (!has_minimum || same(&row["minimum"], &lot.min_sale_price));
        if is_same {
            continue;
        }

        let [cost, limit, minimum] = ["cost", "limit", "minimum"].map(|name| cleared(&row[name]));
        let saved = lot_pricing_service::update(
            &lot,
            &cost,
            &row["price"],
            true,
            has_limit.then_some(&limit),
            has_minimum.then_some(&minimum),
        );
        saved
            .await
            .map_err(|error| on_field(error, "data.lot_rows", &format!("Lot {}", lot.internal_batch_number)))?;
        changed += 1;
    }

    if changed > 0 {
        let title = match changed {
            1 => "Lot pricing updated".to_owned(),
            changed => format!("{changed} lots repriced"),
        };
        Notification::make().title(title).success().send(cx);
    }

    Ok(())
}

/// Whether a box still has the lot's own value. A database holds six decimals of it.
fn same(typed: &Value, stored: &Option<Decimal>) -> bool {
    let typed = json::numeric(typed).map(|typed| php::round(typed, 6));
    let stored = stored.clone().map(|stored| php::round(php::float(stored), 6));

    typed == stored
}

fn cleared(typed: &Value) -> Value {
    match typed {
        Value::Null => json!(""),
        typed => typed.clone(),
    }
}

/// The messages of a refused lot, below the table that it's in.
fn on_field(error: laravel::Error, field: &str, name: &str) -> laravel::Error {
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return error;
    };
    let messages: Vec<&str> = invalid.errors().values().flatten().map(String::as_str).collect();

    exceptions::invalid(field, format!("{name}: {}", messages.join(" ")))
}

/// Each lot added below the table is a stock adjustment, which makes the lot and puts its stock in.
pub async fn add_new(cx: &Cx, product: &Product, lots: &[Value]) -> laravel::Result<()> {
    if lots.is_empty() {
        return Ok(());
    }
    let allowed = can_edit(product).await? && allows("isms_stock_adjustment.create").await?;
    laravel::abort_unless(allowed, 403)?;

    let current = context::current();
    for (index, lot) in lots.iter().enumerate() {
        // A row left empty isn't a lot.
        if lot["quantity"].blank() && lot["sale_price"].blank() {
            continue;
        }
        let branch_id = match lot["branch_id"].id() {
            Some(id) => id,
            None => match current.sole_branch_id().await? {
                Some(id) => id,
                None => current.branch_id().await?.unwrap_or_default(),
            },
        };
        let data = NewLotData {
            quantity: lot["quantity"].clone(),
            sale_price: lot["sale_price"].clone(),
            batch_cost: lot["batch_cost"].clone(),
            expiry_date: lot["expiry_date"].clone(),
            manufacture_date: lot["manufacture_date"].clone(),
            note: lot["note"].clone(),
            ..NewLotData::default()
        };
        new_lot_adjustment::add(product, branch_id, &data)
            .await
            .map_err(|error| on_field(error, "data.new_lots", &format!("New lot {}", index + 1)))?;
        Notification::make()
            .title("New lot added")
            .body("Recorded as a stock adjustment.".to_owned())
            .success()
            .send(cx);
    }

    Ok(())
}

/// Puts the "Selling price" on the product's pools: what the till reads, and what every GRN
/// overwrites. The next GRN does so again, so nothing marks the price as typed.
pub async fn save_unified_price(cx: &Cx, product: &Product, price: Option<f64>) -> laravel::Result<()> {
    // By the product as it was just saved: a save that switched batches on must keep their prices.
    let Some(price) = price else { return Ok(()) };
    let lots = unified(product).await?;
    let Some(newest) = lots.first() else { return Ok(()) };

    let previous = newest.sale_price.clone().map(php::float);
    // Every lot counts, not only the newest: this is how branches with different prices get squared.
    let has_price = |lot: &StockBatch| {
        let stored = lot.sale_price.clone().map(php::float);

        stored.is_some_and(|stored| (stored - price).abs() < 0.005)
    };
    if lots.iter().all(has_price) {
        return Ok(());
    }

    let repriced = batch_service::set_unified_sale_price(product, price).await?;
    let context = json!({
        "name": product.name,
        "code": product.sku,
        "from": previous,
        "to": price,
        "lots_repriced": repriced,
    });
    audit_log::record("product.price_updated", product, context).await?;
    Notification::make()
        .title("Selling price updated")
        .body("The next GRN received for this product will overwrite it with the price on that receipt.".to_owned())
        .success()
        .send(cx);

    Ok(())
}

/// Parks a lot, or puts it back on sale. The button is there only for a lot with stock, and only for
/// who may press it, but its request comes straight here.
pub async fn toggle_status(cx: &Cx, product: &Product, lot_id: Option<u64>) -> laravel::Result<()> {
    laravel::abort_unless(allows("inventory_batches.deactivate").await?, 403)?;
    let lot = match lot_id {
        Some(id) => of(product).await?.filter(StockBatch::id.eq(id)).first().await?,
        None => None,
    };
    let mut lot = lot.ok_or_else(|| laravel::abort(404))?;
    if !lot.has_available_stock() {
        Notification::make()
            .title("This batch has no available stock to sell")
            .warning()
            .send(cx);

        return Ok(());
    }

    if lot.is_active().await? {
        batch_service::deactivate(&mut lot, None).await?;
        let context = json!({ "internal_batch_number": lot.internal_batch_number });
        audit_log::record("batch.deactivated", &lot, context).await?;
        Notification::make().title("Batch deactivated.").success().send(cx);
    } else if lot.is_inactive().await? {
        batch_service::reactivate(&mut lot).await?;
        let status = match lot.status_id {
            Some(id) => Status::scoped().await?.find(id).await?,
            None => None,
        };
        let context = json!({
            "internal_batch_number": lot.internal_batch_number,
            "status": status.map(|status| status.name),
        });
        audit_log::record("batch.reactivated", &lot, context).await?;
        Notification::make().title("Batch reactivated.").success().send(cx);
    }

    Ok(())
}
