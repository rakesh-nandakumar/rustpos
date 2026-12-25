//! `App\Filament\Resources\StockBatchResource` and its pages.

use admin::prelude::*;
use laravel::db::{self, col};
use laravel::time::ToSpan;

use crate::models::StockMovement;
use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{document_number, filters, statuses};
use crate::services::{audit_log, batch_service, cost_tracking, discount_limits, lot_pricing_service, price_settings};
use crate::support::{clock, quantity, reason_options};

pub struct StockBatchResource;

#[async_trait]
impl Resource for StockBatchResource {
    fn config(&self) -> Config {
        Config {
            model: StockBatch::PHP_CLASS,
            slug: "stock-batches",
            label: "stock batch",
            plural_label: "stock batches",
            module: "inventory_batches",
            record_title: None,
            navigation: Some(Navigation {
                label: "Stock Batches",
                icon: "heroicon-o-cube-transparent",
                group: Some("Inventory"),
                sort: 40,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListStockBatches),
            route("view", "/{record}", &ViewStockBatch),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&StockBatchResource, &cx).await })
            .empty_state_heading("No stock batches yet")
            .empty_state_description("Batches received against GRNs will appear here.")
            .description(table_info_box("One row per lot (batch) of goods received — a lot is one delivery of the same product, and each lot keeps its own quantity, cost, price and expiry. Rows open the lot's full history. Use the filters to find a product or status, search by batch number, export, or deactivate (park), reactivate and recall a lot from its row actions.")?)
            .columns([
                document_number("internal_batch_number").label("Batch #").searchable(),
                TextColumn::make("product.name").searchable(),
                TextColumn::make("branch.name"),
                TextColumn::make("batch_cost").label("Cost Price").numeric().decimal_places(6),
                TextColumn::make("discount_limit_price")
                    .label("Cashier Discount Limit")
                    .numeric().decimal_places(2)
                    .placeholder("Usual share")
                    .toggled_hidden_by_default()
                    .visible_when(|_: Cx| price_settings::cost_calculated()),
                TextColumn::make("min_sale_price")
                    .label("Minimum Selling Price")
                    .numeric().decimal_places(2)
                    .placeholder("Cost + markup")
                    .toggled_hidden_by_default()
                    .visible_when(|_: Cx| price_settings::cost_calculated()),
                TextColumn::make("sale_price").label("Selling Price").numeric().decimal_places(2),
                TextColumn::make("available_quantity").format_state_using(in_the_base_unit),
                TextColumn::make("expiry_date").date().placeholder("—"),
                TextColumn::make("status.name").badge().color(|cx: Cx| {
                    statuses::color_or_gray(cx.related::<Status>("status").and_then(|status| status.color.clone()).as_deref())
                }),
            ])
            .with(["product.baseUnit", "status"])
            .modify_query_using(|_: Cx, query: Builder<StockBatch>| {
                query
                    .order_by(db::raw!("CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END"))
                    .order_by(col("expiry_date").asc())
            })
            .default_sort("created_at")
            .filters([
                filters::text::<StockBatch>("batch_number", "Batch #", &["internal_batch_number"], Some("Batch number")),
                SelectFilter::make("product_id").relationship("product", "name"),
                SelectFilter::make("status_id").label("Status").options(|_: Cx| async {
                    let statuses = statuses::for_context(Status::CTX_STOCK_BATCH).await?;

                    Ok(pairs(statuses.into_iter().map(|status| (status.id, status.name))))
                }),
                filters::branch("branch_id", "branch"),
                SelectFilter::make("expiry")
                    .label("Expiry")
                    .options(pairs([
                        ("expired", "Already expired"),
                        ("soon", "Expires within 30 days"),
                        ("none", "No expiry date"),
                    ]))
                    .query(expiry_of),
                filters::toggle::<StockBatch>("has_stock", "Has stock left", |query| {
                    query.filter(col("available_quantity").gt(0))
                }),
            ])
            .record_actions([
                pricing_action(),
                Action::make("view")
                    .url(|cx: Cx| async move { StockBatchResource.url("view", cx.any_record().as_ref()).await })
                    .visible_when(|cx: Cx| async move {
                        match cx.any_record() {
                            Some(record) => StockBatchResource.can_view(&record).await,
                            None => Ok(false),
                        }
                    }),
                // Active is the only state a lot can be parked from: parking a recalled lot and
                // reactivating it would undo the recall.
                deactivate_action(),
                reactivate_action(),
                recall_action(),
            ]))
    }
}

async fn expiry_of(cx: Cx, query: Builder<StockBatch>) -> laravel::Result<Builder<StockBatch>> {
    let today = clock::today();

    Ok(match cx.data().at("value").text().as_str() {
        "expired" => query.filter(col("expiry_date").is_not_null() & col("expiry_date").date().lt(today)),
        "soon" => {
            query.filter(col("expiry_date").between(today.to_string(), today.saturating_add(30.days()).to_string()))
        }
        "none" => query.filter(col("expiry_date").is_null()),
        _ => query,
    })
}

/// `Quantity::format($state, $record->product?->baseUnit)`, with the unit that the list loaded.
fn in_the_base_unit(cx: Cx) -> String {
    let unit = cx.any_record().and_then(|record| match record.related("product")? {
        admin::record::Related::One(Some(product)) => match product.related("baseUnit")? {
            admin::record::Related::One(Some(unit)) => unit.model::<UnitOfMeasure>(),
            _ => None,
        },
        _ => None,
    });

    quantity::format(cx.state().float(), unit.as_deref())
}

async fn base_unit_of(product_id: u64) -> laravel::Result<Option<UnitOfMeasure>> {
    let Some(product) = Product::with_trashed().await?.find(product_id).await? else {
        return Ok(None);
    };
    match product.base_unit_id {
        Some(id) => UnitOfMeasure::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

/// `$record->only([..])` of the lot's four prices, as `fillForm` gives them.
fn prices(lot: &StockBatch) -> Value {
    json!({
        "batch_cost": lot.batch_cost,
        "sale_price": lot.sale_price,
        "discount_limit_price": lot.discount_limit_price,
        "min_sale_price": lot.min_sale_price,
    })
}

async fn may_edit_the_lot(cx: Cx) -> laravel::Result<bool> {
    match cx.any_record() {
        Some(record) => StockBatchResource.can_edit(&record).await,
        None => Ok(false),
    }
}

fn pricing_action() -> Action {
    Action::make("editPricing")
        .label("Edit pricing")
        .modal_description("Updates inventory pricing and future sales costs. Existing invoice costs, confirmed GRNs and supplier balances are preserved.")
        .visible_when(may_edit_the_lot)
        .authorize(may_edit_the_lot)
        .fill_form(|cx: Cx| async move { Ok(prices(&cx.record::<StockBatch>())) })
        .schema([
            TextInput::make("batch_cost")
                .label("Cost Price")
                .numeric()
                .min_value(0)
                .step("0.000001")
                .helper_text("Leave blank for unknown cost. Enter 0 for verified zero cost."),
            TextInput::make("sale_price")
                .label("Selling Price")
                .numeric()
                .required()
                .min_value(0.01),
            TextInput::make("discount_limit_price")
                .label("Cashier Discount Limit")
                .numeric()
                .min_value(0)
                .visible_when(|_: Cx| price_settings::cost_calculated())
                .helper_text("The lowest price a cashier may give without a discount authorization code. Leave blank for the workspace's usual share of the room down to the Minimum Selling Price."),
            TextInput::make("min_sale_price")
                .label("Minimum Selling Price")
                .numeric()
                .min_value(0)
                .visible_when(|_: Cx| price_settings::cost_calculated())
                .placeholder("Cost Price + markup")
                .helper_text("The lowest price this lot can be sold at, even with a discount authorization code. Leave blank for the Cost Price + the product's markup."),
        ])
        .action(|cx: Cx| async move {
            let calculated = price_settings::cost_calculated().await?;
            let data = cx.data();
            let lot = cx.record::<StockBatch>();
            lot_pricing_service::update(
                &lot,
                data.at("batch_cost"),
                data.at("sale_price"),
                false,
                calculated.then(|| data.at("discount_limit_price")),
                calculated.then(|| data.at("min_sale_price")),
            )
            .await?;
            Notification::make().title("Pricing updated").success().send(&cx);

            Ok(())
        })
}

fn reason_detail_field() -> Component {
    Textarea::make("reason_detail")
        .label(|cx: Cx| match cx.get("reason") == reason_options::OTHER {
            true => "Describe the reason (required)",
            false => "Details (optional)",
        })
        .max_length(500)
        .visible_when(|cx: Cx| cx.get("reason").blank() || cx.get("reason") == reason_options::OTHER)
        .required_when(|cx: Cx| cx.get("reason") == reason_options::OTHER)
}

async fn may_park(cx: &Cx, parked: bool) -> laravel::Result<bool> {
    if !allows("inventory_batches.deactivate").await? {
        return Ok(false);
    }
    match cx.find_record::<StockBatch>() {
        Some(lot) if parked => lot.is_inactive().await,
        Some(lot) => lot.is_active().await,
        None => Ok(false),
    }
}

fn deactivate_action() -> Action {
    Action::make("deactivate")
        .label("Deactivate")
        .icon("heroicon-o-pause-circle")
        .color("warning")
        .visible_when(|cx: Cx| async move { may_park(&cx, false).await })
        .requires_confirmation()
        .modal_heading("Deactivate this batch?")
        .modal_description("The batch keeps its stock but stops appearing at the POS, on sales orders, and in transfer, adjustment and write-off pickers. Reactivate it any time.")
        .schema([
            Select::make("reason")
                .label("Reason")
                .options(pairs(reason_options::batch_deactivate().iter().copied()))
                .helper_text("Optional — appended to the batch notes.")
                .live(),
            reason_detail_field(),
        ])
        .action(|cx: Cx| async move {
            let data = cx.data();
            let reason = reason_options::combine(
                data.at("reason").filled_text().as_deref(),
                data.at("reason_detail").filled_text().as_deref(),
                reason_options::batch_deactivate(),
            );
            let mut lot = (*cx.record::<StockBatch>()).clone();
            batch_service::deactivate(&mut lot, reason.as_deref()).await?;
            let context = json!({ "internal_batch_number": lot.internal_batch_number, "reason": reason });
            audit_log::record("batch.deactivated", &lot, context).await?;
            Notification::make().title("Batch deactivated.").success().send(&cx);

            Ok(())
        })
}

fn reactivate_action() -> Action {
    Action::make("reactivate")
        .label("Reactivate")
        .icon("heroicon-o-play-circle")
        .color("success")
        .visible_when(|cx: Cx| async move { may_park(&cx, true).await })
        .requires_confirmation()
        .modal_heading("Reactivate this batch?")
        .modal_description("The batch becomes available again everywhere lots are offered. A batch whose expiry passed while it was parked comes back as expired, not active.")
        .action(|cx: Cx| async move {
            let mut lot = (*cx.record::<StockBatch>()).clone();
            batch_service::reactivate(&mut lot).await?;
            let lot = StockBatch::scoped().await?.find_or_fail(lot.id).await?;
            let status = match lot.status_id {
                Some(id) => Status::scoped().await?.find(id).await?.map(|status| status.name),
                None => None,
            };
            let context = json!({ "internal_batch_number": lot.internal_batch_number, "status": status });
            audit_log::record("batch.reactivated", &lot, context).await?;
            Notification::make().title("Batch reactivated.").success().send(&cx);

            Ok(())
        })
}

fn recall_action() -> Action {
    Action::make("recall")
        .visible_when(|cx: Cx| async move {
            if !allows("inventory_batches.recall").await? {
                return Ok(false);
            }
            let Some(lot) = cx.find_record::<StockBatch>() else {
                return Ok(false);
            };
            let status = cx.related::<Status>("status").map(|status| status.code.clone());
            let status = match (status, lot.status_id) {
                (None, Some(id)) => Status::scoped().await?.find(id).await?.map(|status| status.code),
                (status, _) => status,
            };

            Ok(status.as_deref() != Some(Status::BATCH_RECALLED))
        })
        .requires_confirmation()
        .schema([
            Select::make("reason")
                .label("Reason")
                .options(pairs(reason_options::batch_recall().iter().copied()))
                .required()
                .live()
                .helper_text("Why the batch is being recalled — recorded permanently on the batch."),
            reason_detail_field(),
        ])
        .action(|cx: Cx| async move {
            let data = cx.data();
            let reason = reason_options::combine(
                data.at("reason").filled_text().as_deref(),
                data.at("reason_detail").filled_text().as_deref(),
                reason_options::batch_recall(),
            )
            .unwrap_or_default();
            let mut lot = (*cx.record::<StockBatch>()).clone();
            batch_service::recall(&mut lot, &reason).await?;
            let context = json!({
                "internal_batch_number": lot.internal_batch_number,
                "reason": reason,
                "description": format!("Recalled batch {}: {reason}", lot.internal_batch_number),
            });
            audit_log::record("batch.recalled", &lot, context).await?;
            Notification::make().title("Batch recalled.").success().send(&cx);

            Ok(())
        })
}

pub struct ListStockBatches;

#[async_trait]
impl Page for ListStockBatches {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockBatchResource)
    }
}

pub struct ViewStockBatch;

#[async_trait]
impl Page for ViewStockBatch {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockBatchResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![pricing_action()])
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(Schema::components([
            Section::make(())
                .schema(
                    [
                        TextEntry::make("internal_batch_number"),
                        TextEntry::make("product.name"),
                        TextEntry::make("branch.name"),
                        TextEntry::make("batch_cost")
                            .label("Cost Price")
                            .numeric()
                            .decimal_places(6),
                        TextEntry::make("minimum_selling_price")
                            .label("Minimum Selling Price")
                            .state(|cx: Cx| async move {
                                Ok(discount_limits::for_lot(&cx.record::<StockBatch>()).await?.minimum)
                            })
                            .numeric()
                            .decimal_places(2)
                            .placeholder("Cost unknown")
                            .visible_when(|_: Cx| async {
                                Ok(cost_tracking::enabled().await? && price_settings::cost_calculated().await?)
                            }),
                        TextEntry::make("cashier_discount_limit")
                            .label("Cashier Discount Limit")
                            .state(|cx: Cx| async move {
                                Ok(discount_limits::for_lot(&cx.record::<StockBatch>()).await?.limit)
                            })
                            .numeric()
                            .decimal_places(2)
                            .placeholder("None")
                            .visible_when(|_: Cx| price_settings::cost_calculated()),
                        TextEntry::make("sale_price")
                            .label("Selling Price")
                            .numeric()
                            .decimal_places(2),
                        TextEntry::make("available_quantity").format_state_using(|cx: Cx| async move {
                            let unit = base_unit_of(cx.record::<StockBatch>().product_id).await?;

                            Ok(quantity::format(cx.state().float(), unit.as_ref()))
                        }),
                        TextEntry::make("expiry_date").date().placeholder("—"),
                        TextEntry::make("status.name").badge().color(|cx: Cx| async move {
                            let status = match cx.record::<StockBatch>().status_id {
                                Some(id) => Status::scoped().await?.find(id).await?,
                                None => None,
                            };

                            Ok(status
                                .and_then(|status| status.color)
                                .unwrap_or_else(|| "gray".to_owned()))
                        }),
                    ],
                )
                .columns(3),
            Section::make("Movement History").schema([RepeatableEntry::make("movements")
                .state(|cx: Cx| async move { movements(cx.record::<StockBatch>().id).await })
                .schema([
                    TextEntry::make("movementType.name").label("Type"),
                    TextEntry::make("quantity_change"),
                    TextEntry::make("created_at").date_time(),
                ])
                .columns(3)
                .column_span_full()]),
        ])))
    }
}

/// The lot's movements, newest first, with each quantity written in its unit.
async fn movements(lot_id: u64) -> laravel::Result<Value> {
    let movements = StockMovement::scoped()
        .await?
        .filter(StockMovement::stock_batch_id.eq(lot_id))
        .with((StockMovement::unit, StockMovement::movement_type))
        .order_by(StockMovement::created_at.desc())
        .get()
        .await?;

    Ok(movements
        .into_iter()
        .map(|movement| {
            let amount = crate::support::php::float(movement.quantity_change.clone());
            json!({
                "movementType": { "name": movement.movement_type.as_ref().map(|kind| kind.name.clone()) },
                "quantity_change": quantity::format(amount, movement.unit.as_ref()),
                "created_at": movement.created_at.to_string(),
            })
        })
        .collect())
}
