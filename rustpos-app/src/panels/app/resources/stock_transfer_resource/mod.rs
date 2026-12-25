//! `App\Filament\Resources\StockTransferResource` and its pages.

mod create;

use admin::prelude::*;
use laravel::model::Relation;

use crate::models::Branch;
use crate::models::inventory::StockTransfer;
use crate::models::lookups::{StockTransferReason, UnitOfMeasure};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::filters;
use crate::panels::app::support::selects::relation_select;
use crate::services::stock_transfer_service;
use crate::support::quantity;
use crate::tenancy::context;
use crate::tenancy::scope::Without;

use create::CreateStockTransfer;

pub struct StockTransferResource;

const DIRECTIONS: [(&str, &str); 2] = [("outward", "Outward"), ("inward", "Inward")];
const TYPES: [(&str, &str); 2] = [("internal", "Internal"), ("external", "External")];

#[async_trait]
impl Resource for StockTransferResource {
    fn config(&self) -> Config {
        Config {
            model: StockTransfer::PHP_CLASS,
            slug: "stock-transfers",
            label: "stock transfer",
            plural_label: "stock transfers",
            module: "isms_stock_transfer",
            record_title: None,
            navigation: Some(Navigation {
                label: "Stock Transfers",
                icon: "heroicon-o-arrows-right-left",
                group: Some("Inventory"),
                sort: 10,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListStockTransfers),
            route("create", "/create", &CreateStockTransfer),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("")
            .column_span_full()
            .columns(2)
            .schema([
                Select::make("direction")
                    .label("Direction")
                    .options(|_: Cx| async { allowed_directions().await.map(pairs) })
                    .default("outward")
                    .selectable_placeholder_when(false)
                    .required()
                    .live()
                    .after_state_updated(|cx: Cx| async move {
                        let direction = cx.state().text();
                        let kind = allowed_types(&direction).await?.first().map(|(kind, _)| *kind);
                        cx.set("transfer_type", json!(kind));
                        clear_irrelevant_fields(&cx, &direction, kind.unwrap_or_default());

                        Ok(())
                    }),
                Select::make("transfer_type")
                    .label("Type")
                    .options(|cx: Cx| async move { allowed_types(&cx.get("direction").text()).await.map(pairs) })
                    .default(|cx: Cx| async move {
                        let types = allowed_types(&cx.get("direction").text()).await?;

                        Ok(json!(types.first().map(|(kind, _)| *kind)))
                    })
                    .selectable_placeholder_when(false)
                    .required()
                    .live()
                    .after_state_updated(|cx: Cx| async move {
                        clear_irrelevant_fields(&cx, &cx.get("direction").text(), &cx.state().text());

                        Ok(())
                    }),
                relation_select("from_branch_id", "fromBranch", "name")
                    .relationship_query(|_: Cx, query: Builder<Branch>| query.filter(Branch::is_active.eq(true)))
                    .label("From Branch")
                    .required_when(|cx: Cx| kind(&cx) != INWARD_EXTERNAL)
                    .visible_when(|cx: Cx| async move {
                        Ok(match kind(&cx) {
                            OUTWARD_EXTERNAL => has_several_branches().await?,
                            kind => kind != INWARD_EXTERNAL,
                        })
                    })
                    .default(|cx: Cx| async move {
                        match kind(&cx) {
                            OUTWARD_EXTERNAL => only_branch().await.map(|id| json!(id)),
                            _ => Ok(Value::Null),
                        }
                    }),
                relation_select("to_branch_id", "toBranch", "name")
                    .relationship_query(|_: Cx, _: Builder<Branch>| async {
                        let anywhere = Without {
                            branch: true,
                            soft_deletes: true,
                            ..Without::default()
                        };

                        Ok(Branch::scoped_without(anywhere)
                            .await?
                            .filter(Branch::is_active.eq(true)))
                    })
                    .label("To Branch")
                    .required_when(|cx: Cx| kind(&cx) != OUTWARD_EXTERNAL)
                    .visible_when(|cx: Cx| async move {
                        Ok(match kind(&cx) {
                            INWARD_EXTERNAL => has_several_branches().await?,
                            kind => kind != OUTWARD_EXTERNAL,
                        })
                    })
                    .different("from_branch_id"),
                TextInput::make("to_external_name")
                    .label("External Entity Name")
                    .required_when(|cx: Cx| kind(&cx) == OUTWARD_EXTERNAL)
                    .visible_when(|cx: Cx| kind(&cx) == OUTWARD_EXTERNAL),
                TextInput::make("from_external_name")
                    .label("External Source Name")
                    .required_when(|cx: Cx| kind(&cx) == INWARD_EXTERNAL)
                    .visible_when(|cx: Cx| kind(&cx) == INWARD_EXTERNAL),
                relation_select("reason_id", "reason", "name")
                    .label("Reason")
                    .required()
                    .live(),
                Repeater::make("items")
                    .view("filament.forms.stock-transfer-items-editor")
                    .hidden_label()
                    .schema([
                        Hidden::make("product_id"),
                        Hidden::make("stock_batch_id"),
                        Hidden::make("serial_ids"),
                        Hidden::make("serial_numbers"),
                        Hidden::make("quantity").default(1),
                    ])
                    .default_items(0)
                    .min_items(1)
                    .max_items(200)
                    .reorderable_when(false)
                    .validation_messages(json!({ "min": "Add at least one product to the stock transfer." }))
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
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&StockTransferResource, &cx).await })
            .empty_state_heading("No transfers yet")
            .empty_state_description("Stock moved between branches will appear here.")
            .description(table_info_box("Every transfer between branches is listed here — which product and lot moved, in what quantity, for what reason. Delete a transfer and both branches are put back exactly as before. Filter by source branch, search by product, or export.")?)
            .with(["unit"])
            .columns([
                TextColumn::make("direction")
                    .label("Direction")
                    .badge()
                    .state(|cx: Cx| json!(cx.record::<StockTransfer>().direction()))
                    .color(|cx: Cx| match cx.record::<StockTransfer>().is_inward() {
                        true => "success",
                        false => "warning",
                    })
                    .format_state_using(|cx: Cx| label_of(&DIRECTIONS, &cx)),
                TextColumn::make("transfer_type")
                    .label("Type")
                    .badge()
                    .color(|cx: Cx| match cx.record::<StockTransfer>().is_external() {
                        true => "danger",
                        false => "info",
                    })
                    .format_state_using(|cx: Cx| label_of(&TYPES, &cx)),
                TextColumn::make("source_name")
                    .label("From")
                    .state(|cx: Cx| async move { cx.record::<StockTransfer>().source_name().await })
                    .searchable_using(|cx: Cx, query: Builder<StockTransfer>| {
                        let like = format!("%{}%", cx.state().text());
                        let branch = StockTransfer::from_branch.exists_where(Branch::name.like(like.clone()));

                        query.filter(StockTransfer::from_external_name.like(like) | branch)
                    }),
                TextColumn::make("destination_name")
                    .label("To")
                    .state(|cx: Cx| async move { cx.record::<StockTransfer>().destination_name().await })
                    .searchable_using(|cx: Cx, query: Builder<StockTransfer>| {
                        let like = format!("%{}%", cx.state().text());
                        let branch = StockTransfer::to_branch.exists_where(Branch::name.like(like.clone()));

                        query.filter(StockTransfer::to_external_name.like(like) | branch)
                    }),
                TextColumn::make("product.name").searchable(),
                TextColumn::make("quantity").format_state_using(|cx: Cx| {
                    quantity::format(cx.state().float(), cx.related::<UnitOfMeasure>("unit").as_deref())
                }),
                TextColumn::make("reason.name"),
                TextColumn::make("created_at").date_time().sortable(),
            ])
            .default_sort_desc("created_at")
            .filters([
                filters::date::<StockTransfer>("created_at", "Date"),
                SelectFilter::make("direction")
                    .label("Direction")
                    .options(pairs(DIRECTIONS))
                    .query(|cx: Cx, query: Builder<StockTransfer>| match cx.data().at("value").text().as_str() {
                        "outward" => query.filter(!StockTransfer::inward()),
                        "inward" => query.filter(StockTransfer::inward()),
                        _ => query,
                    }),
                SelectFilter::make("transfer_type")
                    .label("Transfer Type")
                    .options(pairs(TYPES)),
                SelectFilter::make("from_branch_id")
                    .label("From Branch")
                    .relationship("fromBranch", "name"),
                SelectFilter::make("to_branch_id")
                    .label("To branch")
                    .relationship("toBranch", "name")
                    .searchable()
                    .preload(),
                filters::product("product_id", "product"),
            ])
            .header_actions([CreateAction::make()
                .label("Create New Stock Transfer")
                .authorize(|_: Cx| async {
                    // PHP asks for its module's key twice, so only who is allowed everything sees it.
                    for (direction, _) in DIRECTIONS {
                        for (kind, _) in TYPES {
                            if allows(&format!("isms_stock_transfer.isms_stock_transfer.{direction}_{kind}")).await? {
                                return Ok(true);
                            }
                        }
                    }

                    Ok(false)
                })])
            .toolbar_actions([])
            .record_actions([DeleteAction::make().before(|cx: Cx| async move {
                if let Err(error) = stock_transfer_service::reverse(&cx.record::<StockTransfer>()).await {
                    Notification::make().title(error.to_string()).danger().send(&cx);

                    return Err(cx.cancel());
                }

                Ok(())
            })]))
    }
}

const OUTWARD_EXTERNAL: (&str, &str) = ("outward", "external");
const INWARD_EXTERNAL: (&str, &str) = ("inward", "external");

/// The direction and type that the form shows.
fn kind(cx: &Cx) -> (&'static str, &'static str) {
    let picked = |options: [(&'static str, &'static str); 2], field: &str| {
        let picked = cx.get(field).text();

        options
            .into_iter()
            .find(|(key, _)| *key == picked)
            .map_or("", |(key, _)| key)
    };

    (picked(DIRECTIONS, "direction"), picked(TYPES, "transfer_type"))
}

fn label_of(options: &[(&'static str, &'static str)], cx: &Cx) -> &'static str {
    let state = cx.state().text();

    options
        .iter()
        .find(|(key, _)| *key == state)
        .map_or("", |(_, label)| label)
}

pub(super) async fn can_transfer(direction: &str, kind: &str) -> laravel::Result<bool> {
    allows(&format!("isms_stock_transfer.{direction}_{kind}")).await
}

async fn allowed_types(direction: &str) -> laravel::Result<Vec<(&'static str, &'static str)>> {
    let mut allowed = Vec::new();
    for (kind, label) in TYPES {
        if can_transfer(direction, kind).await? {
            allowed.push((kind, label));
        }
    }

    Ok(allowed)
}

async fn allowed_directions() -> laravel::Result<Vec<(&'static str, &'static str)>> {
    let mut allowed = Vec::new();
    for (direction, label) in DIRECTIONS {
        if !allowed_types(direction).await?.is_empty() {
            allowed.push((direction, label));
        }
    }

    Ok(allowed)
}

fn clear_irrelevant_fields(cx: &Cx, direction: &str, kind: &str) {
    let irrelevant = match (direction, kind) {
        OUTWARD_EXTERNAL => ["to_branch_id", "from_external_name"],
        INWARD_EXTERNAL => ["from_branch_id", "to_external_name"],
        _ => ["to_external_name", "from_external_name"],
    };
    for field in irrelevant {
        cx.set(field, Value::Null);
    }
}

async fn has_several_branches() -> laravel::Result<bool> {
    Ok(context::current().branches().await?.len() > 1)
}

/// The user's branch, when there's just one.
pub(super) async fn only_branch() -> laravel::Result<Option<u64>> {
    let branches = context::current().branches().await?;

    Ok(match &branches[..] {
        [branch] => Some(branch.id),
        _ => None,
    })
}

/// Whether the picked reason is "Other", which the note must then explain.
async fn reason_needs_note(cx: &Cx) -> laravel::Result<bool> {
    let Some(id) = cx.get("reason_id").id() else {
        return Ok(false);
    };

    StockTransferReason::scoped()
        .await?
        .filter(StockTransferReason::id.eq(id))
        .filter(StockTransferReason::code.eq(StockTransferReason::OTHER))
        .exists()
        .await
}

pub struct ListStockTransfers;

#[async_trait]
impl Page for ListStockTransfers {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockTransferResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}
