//! `ProductOpeningStock`: stock already on hand, received while the product is created.

use admin::prelude::*;

use super::form::unit;
use crate::models::Branch;
use crate::panels::app::support::{currency_symbol, selects};
use crate::services::product_tracking_settings::{self as tracking, TrackingFlags};
use crate::support::quantity;
use crate::tenancy::context;

const PATH: &str = "/data.add_opening_stock";

/// `canAddOpeningStock()`: whoever may both make and confirm a GRN.
pub async fn is_allowed() -> laravel::Result<bool> {
    Ok(allows("isms_grn.create").await? && allows("isms_grn.confirm").await?)
}

fn is_on(cx: Cx) -> bool {
    cx.get(PATH).truthy()
}

pub fn section() -> Component {
    Section::make("Opening stock")
        .description("Add stock already on hand while creating this product. Saving receives it immediately, with the same costs, selling prices and tracking details as a confirmed GRN. With a Supplier chosen under Details, it is received from that supplier and recorded against their account, just like a GRN from them.")
        .visible_when(|cx: Cx| async move { Ok(cx.operation() == "create" && is_allowed().await?) })
        .schema([
            Toggle::make("add_opening_stock")
                .label("Add opening stock")
                .default(|_: Cx| is_allowed())
                .helper_text("On by default. Enter the opening quantity and prices below, or switch it off to create this product without stock."),
            Group::make([
                selects::record_picker_from("branch_id", "name", |_: Cx, query: Builder<Branch>| async move {
                    Ok(query.filter(Branch::is_active.eq(true)))
                })
                .label("Branch")
                .required_when(is_on)
                .default(|_: Cx| async {
                    let current = context::current();

                    match current.sole_branch_id().await? {
                        Some(id) => Ok(Some(id)),
                        None => current.branch_id().await,
                    }
                })
                .disabled_when(|_: Cx| async { Ok(context::current().sole_branch_id().await?.is_some()) })
                .dehydrated()
                .helper_text("The branch holding this opening stock."),
                TextInput::make("reference")
                    .label("Reference")
                    .max_length(100)
                    .helper_text("Leave blank to generate a reference."),
                Textarea::make("note").max_length(500),
                items(),
            ])
            .state_path("opening_stock")
            .visible_js("$wire.data.add_opening_stock")
            .columns(2)
            .column_span_full(),
        ])
        .column_span_full()
}

fn items() -> Component {
    Repeater::make("items")
        .label(|cx: Cx| async move {
            Ok(match tracks(&cx).await?.is_batch_tracked {
                true => "Opening lots",
                false => "Opening quantity & prices",
            })
        })
        // The rows keep their keys, so that a refused one is named by the row on the screen.
        .mutate_dehydrated_state_using(|cx: Cx| async move {
            Ok(match cx.state() {
                Value::Null => json!([]),
                rows => rows,
            })
        })
        .schema([
            TextInput::make("quantity")
                .numeric()
                .required_when(is_on)
                .min_value(0.0001)
                .step(|cx: Cx| async move { Ok(if is_fractional(&cx).await? { "0.0001" } else { "1" }) })
                .rules(|cx: Cx| async move {
                    Ok(if is_fractional(&cx).await? {
                        "decimal:0,4"
                    } else {
                        "integer"
                    })
                })
                .live_on_blur()
                .suffix(|cx: Cx| async move {
                    let unit = unit(cx.get("/data.base_unit_id").id()).await?;

                    Ok(quantity::unit_label(unit.as_ref()).map(str::to_owned))
                })
                .helper_text("Quantity already on hand, in the product's base unit."),
            TextInput::make("unit_cost")
                .label("Cost Price")
                .numeric()
                .min_value(0)
                .prefix(|_: Cx| currency_symbol())
                .helper_text("Cost per unit. Leave blank if unknown."),
            TextInput::make("sale_price")
                .label("Selling Price")
                .numeric()
                .required_when(is_on)
                .min_value(0.01)
                .prefix(|_: Cx| currency_symbol())
                .helper_text("Selling price per unit for this stock."),
            DatePicker::make("expiry_date")
                .visible_when(|cx: Cx| async move { Ok(tracks(&cx).await?.is_expiry_tracked) })
                .required_when(|cx: Cx| async move { Ok(tracks(&cx).await?.is_expiry_tracked && is_on(cx)) }),
            DatePicker::make("manufacture_date")
                .visible_when(|cx: Cx| async move { Ok(tracks(&cx).await?.is_expiry_tracked) }),
            TextInput::make("batch_cost")
                .label("Batch Cost")
                .numeric()
                .min_value(0)
                .prefix(|_: Cx| currency_symbol())
                .visible_when(|cx: Cx| async move { Ok(tracks(&cx).await?.is_batch_tracked) })
                .helper_text("Optional cost per unit for this lot; overrides Cost Price for stock valuation."),
            Repeater::make("serial_numbers")
                .label("Serial numbers")
                .simple()
                .schema([TextInput::make("serial")
                    .required_when(is_on)
                    .max_length(150)
                    .extra_input_attributes(json!({ "data-scan-ignore": true }))])
                .visible_when(|cx: Cx| async move { Ok(tracks(&cx).await?.is_serial_tracked) })
                .min_items(|cx: Cx| async move { Ok(serials(&cx).await?.unwrap_or(0)) })
                .max_items(|cx: Cx| async move { serials(&cx).await })
                .default_items(0)
                .add_action_label("Add serial number")
                .helper_text("Enter one unique serial number for every unit.")
                .column_span_full(),
        ])
        .columns(2)
        .default_items(1)
        .min_items(|cx: Cx| i64::from(is_on(cx)))
        .max_items(|cx: Cx| async move { Ok((!tracks(&cx).await?.is_batch_tracked).then_some(1)) })
        .add_action_label("Add opening lot")
        .reorderable_when(false)
        .column_span_full()
}

/// How many serial numbers a row needs, for a product that has them.
async fn serials(cx: &Cx) -> laravel::Result<Option<i64>> {
    let has_serials = tracks(cx).await?.is_serial_tracked;

    Ok(has_serials.then(|| cx.get("quantity").int().max(0)))
}

async fn is_fractional(cx: &Cx) -> laravel::Result<bool> {
    let unit = unit(cx.get("/data.base_unit_id").id()).await?;

    Ok(!tracks(cx).await?.is_serial_tracked && unit.is_some_and(|unit| unit.is_fractional))
}

/// How the product will be tracked once it's saved.
async fn tracks(cx: &Cx) -> laravel::Result<TrackingFlags> {
    if let Some(forced) = tracking::forced_flags().await? {
        return Ok(forced);
    }
    let is_on = |flag: &str| cx.get(&format!("/data.{flag}")).truthy();
    let batch = is_on("is_batch_tracked");
    let serial = batch && is_on("is_serial_tracked");
    let expiry = batch && is_on("is_expiry_tracked");
    if !tracking::is_unrestricted().await?
        && let Some(chosen) = tracking::fixed_flags(&cx.get("/data.tracking_profile").text())
    {
        return Ok(chosen);
    }
    let nearest = tracking::nearest_allowed(batch, serial, expiry).await?;

    Ok(tracking::fixed_flags(nearest).unwrap_or_default())
}
