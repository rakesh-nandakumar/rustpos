//! `App\Filament\Resources\StockAdjustmentResource` and its pages.

use admin::prelude::*;
use laravel::db::col;
use laravel::validation::InvalidInput;

use crate::models::catalog::Product;
use crate::models::inventory::{ProductSerial, StockAdjustment, StockBatch};
use crate::models::lookups::{AdjustmentReason, UnitOfMeasure};
use crate::models::{Branch, BranchStock};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_symbol, filters, selects};
use crate::services::new_lot_adjustment::{self, NewLotData};
use crate::services::stock_adjustment_service::{self, Correction};
use crate::services::stock_exceptions::InsufficientStockException;
use crate::services::{audit_log, cost_tracking};
use crate::support::{exceptions, php, quantity, shared};
use crate::tenancy::context;

pub struct StockAdjustmentResource;

#[async_trait]
impl Resource for StockAdjustmentResource {
    fn config(&self) -> Config {
        Config {
            model: StockAdjustment::PHP_CLASS,
            slug: "stock-adjustments",
            label: "stock adjustment",
            plural_label: "stock adjustments",
            module: "isms_stock_adjustment",
            record_title: None,
            navigation: Some(Navigation {
                label: "Stock Adjustments",
                icon: "heroicon-o-adjustments-horizontal",
                group: Some("Inventory"),
                sort: 20,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListStockAdjustments),
            route("create", "/create", &CreateStockAdjustment),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make(())
            .description("An adjustment corrects the stock count of one lot at one branch — for found stock, breakage, count errors or spoilage already noticed. It records what the count was, what it is now, and the difference; deleting an adjustment puts the stock back.")
            .schema(form_fields())
            .columns(2)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["branch", "product", "reason", "unit"])
            .record_url(|cx: Cx| async move { standard_record_url(&StockAdjustmentResource, &cx).await })
            .empty_state_heading("No stock adjustments yet")
            .empty_state_description("Count corrections and adjustments will appear here.")
            .description(table_info_box("Every stock count correction is listed here — what the count was, what it is now and the difference, for the lot and branch it was corrected on. Adjustments are point-in-time records: delete one and the correction is reversed. Filter by branch or date, search by product, or export.")?)
            .columns([
                TextColumn::make("branch.name"),
                TextColumn::make("product.name").searchable(),
                TextColumn::make("reason.name"),
                TextColumn::make("before_stock").format_state_using(in_the_unit),
                TextColumn::make("new_stock").format_state_using(in_the_unit),
                TextColumn::make("diff").format_state_using(in_the_unit).color(|cx: Cx| {
                    match php::float(cx.record::<StockAdjustment>().diff.clone()) >= 0.0 {
                        true => "success",
                        false => "danger",
                    }
                }),
                TextColumn::make("created_at").date_time().sortable(),
            ])
            .default_sort_desc("created_at")
            .filters([
                SelectFilter::make("branch_id").relationship("branch", "name"),
                Filter::make("date_from")
                    .schema([DatePicker::make("date_from")])
                    .query(|cx: Cx, query: Builder<StockAdjustment>| async move {
                        filters::days(query, "created_at", cx.data().at("date_from"), &Value::Null)
                    }),
                Filter::make("date_to")
                    .schema([DatePicker::make("date_to")])
                    .query(|cx: Cx, query: Builder<StockAdjustment>| async move {
                        filters::days(query, "created_at", &Value::Null, cx.data().at("date_to"))
                    }),
                filters::product("product_id", "product"),
                SelectFilter::make("reason_id")
                    .label("Reason")
                    .relationship("reason", "name")
                    .searchable()
                    .preload(),
                filters::user("adjusted_by", "adjustedBy", "Adjusted by"),
            ])
            .record_actions([DeleteAction::make().before(delete_reverses)]))
    }
}

/// `Quantity::format($state, $record->unit)`.
fn in_the_unit(cx: Cx) -> String {
    quantity::format(cx.state().float(), cx.related::<UnitOfMeasure>("unit").as_deref())
}

fn is_new_lot(cx: &Cx) -> bool {
    cx.get("new_lot").truthy()
}

async fn chosen_product(cx: &Cx) -> laravel::Result<Option<Product>> {
    match cx.get("product_id").id() {
        Some(id) => Product::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

async fn base_unit(product: Option<&Product>) -> laravel::Result<Option<UnitOfMeasure>> {
    match product.and_then(|product| product.base_unit_id) {
        Some(id) => UnitOfMeasure::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

/// A new lot of a product whose lots have expiry dates.
async fn new_lot_expires(cx: Cx) -> laravel::Result<bool> {
    if !is_new_lot(&cx) {
        return Ok(false);
    }
    match chosen_product(&cx).await? {
        Some(product) => product.tracks_expiry().await,
        None => Ok(false),
    }
}

fn form_fields() -> Vec<Component> {
    vec![
        selects::branch_select("branch_id", "branch")
            .relationship_query::<Branch, _>(|_: Cx, query: Builder<Branch>| query.filter(Branch::is_active.eq(true)))
            .label("Branch")
            .helper_text("The branch whose stock is being corrected.")
            .live()
            .after_state_updated(|cx: Cx| async move {
                cx.set("stock_batch_id", Value::Null);
                Ok(())
            }),
        selects::product_select_from("product_id", "product", |_, query: Builder<Product>| async move {
            Ok(query.filter(Product::is_active.eq(true)))
        })
        .label("Product")
        .required()
        .helper_text("The product whose count is wrong. Only one lot is corrected at a time.")
        .live()
        .after_state_updated(|cx: Cx| async move {
            cx.set("stock_batch_id", Value::Null);
            cx.set("new_lot", false);
            Ok(())
        }),
        // A lot that doesn't exist yet: stock that arrived outside a GRN.
        Toggle::make("new_lot")
            .label("Add a new lot")
            .helper_text("Turn on to create a new lot for this product and put the stock below into it, instead of correcting a lot that exists. Its selling price (and cost, expiry) is entered here.")
            .live()
            .default(false)
            .after_state_updated(|cx: Cx| async move {
                cx.set("stock_batch_id", Value::Null);
                Ok(())
            })
            .visible_when(|cx: Cx| async move {
                if cx.get("product_id").blank() {
                    return Ok(false);
                }
                new_lot_adjustment::allowed_for(chosen_product(&cx).await?.as_ref()).await
            }),
        selects::relation_select("adjustment_reason_id", "reason", "name")
            .label("Reason")
            .required()
            .live()
            .helper_text("Why the count differs from the system (count error, breakage, found stock). This is recorded with the adjustment. Picking Other asks you to describe it."),
        lot_field(),
        TextInput::make("new_stock")
            .label(|cx: Cx| match is_new_lot(&cx) {
                true => "Quantity in the new lot",
                false => "New Stock",
            })
            .numeric()
            .required()
            .min_value(|cx: Cx| if is_new_lot(&cx) { 0.0001 } else { 0.0 })
            .max_value(1_000_000)
            .helper_text(|cx: Cx| match is_new_lot(&cx) {
                true => "How many units the new lot holds. They are added to the branch stock.",
                false => "The real count after counting. The system works out the difference and moves exactly that much stock.",
            })
            .suffix(|cx: Cx| async move {
                let unit = base_unit(chosen_product(&cx).await?.as_ref()).await?;

                Ok(quantity::unit_label(unit.as_ref()).map(str::to_owned))
            }),
        TextInput::make("new_lot_sale_price")
            .label("Selling Price")
            .numeric()
            .min_value(0.01)
            .required_when(|cx: Cx| is_new_lot(&cx))
            .prefix(|_: Cx| currency_symbol())
            .helper_text("What this lot sells at.")
            .visible_when(|cx: Cx| is_new_lot(&cx)),
        TextInput::make("new_lot_cost")
            .label("Cost Price")
            .numeric()
            .min_value(0)
            .prefix(|_: Cx| currency_symbol())
            .helper_text("Cost per unit. Leave blank if unknown.")
            .visible_when(|cx: Cx| async move { Ok(is_new_lot(&cx) && cost_tracking::enabled().await?) }),
        DatePicker::make("new_lot_expiry_date")
            .label("Expiry date")
            .required_when(new_lot_expires)
            .visible_when(new_lot_expires),
        DatePicker::make("new_lot_manufacture_date")
            .label("Manufacture date")
            .visible_when(new_lot_expires),
        TextEntry::make("current_stock")
            .visible_when(|cx: Cx| !is_new_lot(&cx))
            .label("Current Active Stock")
            .state(current_stock)
            .helper_text("The count New Stock is measured against — the selected lot's available quantity (every adjustment corrects one lot).")
            .live()
            .column_span_full(),
        Textarea::make("note")
            .max_length(500)
            .column_span_full()
            .label(|cx: Cx| async move {
                Ok(match reason_needs_note(&cx).await? {
                    true => "Describe the reason (required)",
                    false => "Note",
                })
            })
            .required_when(|cx: Cx| async move { reason_needs_note(&cx).await }),
    ]
}

/// `reasonNeedsNote()`: the reason is "Other".
async fn reason_needs_note(cx: &Cx) -> laravel::Result<bool> {
    let Some(id) = cx.get("adjustment_reason_id").id() else {
        return Ok(false);
    };

    AdjustmentReason::scoped()
        .await?
        .filter(AdjustmentReason::id.eq(id) & AdjustmentReason::code.eq(AdjustmentReason::OTHER))
        .exists()
        .await
}

/// The lot whose count is corrected. Parked lots aren't offered; expired and recalled ones are.
fn lot_field() -> Component {
    selects::record_picker_over::<StockBatch, _, _>("stock_batch_id", "internal_batch_number", |cx: Cx| async move {
        // The branch is the form's, which may not be the one the user works in.
        let mut query = StockBatch::everywhere()
            .await?
            .filter(col("stock_batches.product_id").eq(cx.get("product_id").id()))
            .filter(StockBatch::not_deactivated().await?);
        if !cx.get("branch_id").blank() {
            query = query.filter(col("stock_batches.branch_id").eq(cx.get("branch_id").id()));
        }

        Ok(query)
    })
    .label("Lot")
    .helper_text("Which consignment the count is wrong for — stock is corrected lot by lot, so pick the exact lot. Lots that carry serials cannot be adjusted here; mark those serials individually instead.")
    .live()
    .rule(|cx: Cx| async move {
        let Some(id) = cx.state().id() else {
            return Ok(None);
        };
        let has_serials = ProductSerial::scoped()
            .await?
            .filter(ProductSerial::stock_batch_id.eq(Some(id)))
            .filter(ProductSerial::available().await?)
            .exists()
            .await?;

        Ok(has_serials.then(|| {
            "This lot carries serials — bulk-adjusting it would desync the serial ledger. Mark individual serials lost/damaged/written-off from the Serial Numbers page instead.".to_owned()
        }))
    })
    .visible_when(|cx: Cx| !cx.get("product_id").blank() && !is_new_lot(&cx))
    .required_when(|cx: Cx| !cx.get("product_id").blank() && !is_new_lot(&cx))
}

/// What New Stock is measured against.
async fn current_stock(cx: Cx) -> laravel::Result<String> {
    let product = chosen_product(&cx).await?;
    let Some(product) = product else {
        return Ok("Select a product to see its current active stock.".to_owned());
    };
    let count = match (cx.get("stock_batch_id").id(), cx.get("branch_id").id()) {
        (Some(lot), _) => {
            let lot = StockBatch::everywhere().await?.find(lot).await?;

            lot.map_or(0.0, |lot| php::float(lot.available_quantity))
        }
        (None, Some(branch)) => BranchStock::quantity_for(branch, product.id).await?,
        (None, None) => 0.0,
    };
    let unit = base_unit(Some(&product)).await?;

    Ok(quantity::format(count, unit.as_ref()))
}

/// The messages of a refused new lot, on this form's own fields.
fn on_form_fields(error: laravel::Error) -> laravel::Error {
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return error;
    };
    let mut mapped = InvalidInput::new();
    for (key, messages) in invalid.errors() {
        let field = match key.as_str() {
            "quantity" => "new_stock",
            "sale_price" => "new_lot_sale_price",
            "expiry_date" => "new_lot_expiry_date",
            "unit_cost" | "batch_cost" => "new_lot_cost",
            key => key,
        };
        for message in messages {
            mapped.add(format!("data.{field}"), message.clone());
        }
    }

    mapped.into()
}

/// `StockAdjustmentResource::apply($data)`.
async fn apply(data: &Value) -> laravel::Result<StockAdjustment> {
    shared::transaction(async |_| {
        let branch_id = data["branch_id"].id().unwrap_or_default();
        let product_id = data["product_id"].id().unwrap_or_default();
        let new_stock = data["new_stock"].float();

        // A new lot: the adjustment is what creates it and puts the stock in.
        if data["new_lot"].truthy() {
            let product = Product::scoped().await?.find_or_fail(product_id).await?;
            let lot = NewLotData {
                quantity: json!(new_stock),
                sale_price: data["new_lot_sale_price"].clone(),
                batch_cost: data["new_lot_cost"].clone(),
                expiry_date: data["new_lot_expiry_date"].clone(),
                manufacture_date: data["new_lot_manufacture_date"].clone(),
                adjustment_reason_id: data["adjustment_reason_id"].clone(),
                note: data["note"].clone(),
            };

            return new_lot_adjustment::add(&product, branch_id, &lot)
                .await
                .map_err(on_form_fields);
        }

        stock_adjustment_service::apply(&Correction {
            branch_id,
            product_id,
            unit_id: data["unit_id"].id(),
            stock_batch_id: data["stock_batch_id"].id(),
            new_stock,
            adjustment_reason_id: data["adjustment_reason_id"].id(),
            note: data["note"].filled_text(),
        })
        .await
    })
    .await
}

/// `ReportsStockShortfall`: names what was short, on the field that the user can change.
async fn shortfall(short: &InsufficientStockException, field: &str) -> laravel::Result<laravel::Error> {
    let product = Product::scoped().await?.find(short.product_id).await?;
    let unit = base_unit(product.as_ref()).await?;
    let branch = Branch::scoped().await?.find(short.branch_id).await?;
    let message = format!(
        "{} has only {} at {}, but this needs {}.",
        product.map_or_else(|| "This product".to_owned(), |product| product.name),
        quantity::format(short.available, unit.as_ref()),
        branch.map_or_else(|| "that branch".to_owned(), |branch| branch.name),
        quantity::format(short.requested, unit.as_ref()),
    );

    Ok(exceptions::invalid(field, message))
}

async fn audit_created(adjustment: &StockAdjustment) -> laravel::Result<()> {
    let branch = Branch::scoped().await?.find(adjustment.branch_id).await?;
    let product = match adjustment.product_id {
        Some(id) => Product::with_trashed().await?.find(id).await?,
        None => None,
    };
    let reason = match adjustment.adjustment_reason_id {
        Some(id) => AdjustmentReason::scoped().await?.find(id).await?,
        None => None,
    };
    let context = json!({
        "branch": branch.map(|branch| branch.name),
        "product": product.map(|product| product.name),
        "reason": reason.map(|reason| reason.name),
        "before_stock": adjustment.before_stock.to_string(),
        "new_stock": adjustment.new_stock.to_string(),
        "diff": adjustment.diff.to_string(),
        "note": adjustment.note,
    });
    audit_log::record("stock_adjustment.created", adjustment, context).await?;

    Ok(())
}

/// Before the row is deleted: the correction is undone.
async fn delete_reverses(cx: Cx) -> laravel::Result<()> {
    if let Err(error) = stock_adjustment_service::reverse(&cx.record::<StockAdjustment>()).await {
        Notification::make().title(error.to_string()).danger().send(&cx);

        return Err(cx.cancel());
    }

    Ok(())
}

pub struct ListStockAdjustments;

#[async_trait]
impl Page for ListStockAdjustments {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockAdjustmentResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateStockAdjustment;

#[async_trait]
impl Page for CreateStockAdjustment {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockAdjustmentResource)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let branch = data["branch_id"].id().unwrap_or_default();
        if !context::current().can_access_branch(branch).await? {
            return Err(laravel::abort_with(403, "You do not have access to this branch."));
        }

        let adjustment = match apply(data).await {
            Ok(adjustment) => adjustment,
            Err(error) => {
                // Correcting a lot downwards moves the branch total as much, which may have drifted
                // below its lots.
                if let Some(short) = error.downcast_ref::<InsufficientStockException>() {
                    return Err(shortfall(short, "data.new_stock").await?);
                }
                if exceptions::is(&error, "InvalidArgumentException") {
                    return Err(exceptions::invalid("data.stock_batch_id", error.to_string()));
                }

                return Err(error);
            }
        };
        audit_created(&adjustment).await?;

        Ok(Some(Record::new(adjustment)))
    }
}
