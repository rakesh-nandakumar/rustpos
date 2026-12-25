//! `App\Filament\Resources\DamageResource` and its pages.

use admin::prelude::*;
use laravel::db::col;
use laravel::model::Relation;

use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::inventory::{Damage, ProductSerial, StockBatch};
use crate::models::lookups::{DamageReason, MovementType, Status, UnitOfMeasure};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::DamageExporter;
use crate::panels::app::support::{currency_code, document_number, filters, selects};
use crate::services::damage_service::{self, DamageData};
use crate::services::stock_exceptions::StockReferenceException;
use crate::services::{audit_log, batch_service, serial_service, stock_movement_service};
use crate::support::{exceptions, php, quantity, shared};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

pub struct DamageResource;

#[async_trait]
impl Resource for DamageResource {
    fn config(&self) -> Config {
        Config {
            model: Damage::PHP_CLASS,
            slug: "damages",
            label: "damage",
            plural_label: "damages",
            module: "isms_stock_damages",
            record_title: None,
            navigation: Some(Navigation {
                label: "Damages",
                icon: "heroicon-o-exclamation-triangle",
                group: Some("Inventory"),
                sort: 30,
                ..Navigation::default()
            }),
            exporter: Some(&DamageExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListDamages),
            route("create", "/create", &CreateDamage),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make(())
            .description("A damage record writes stock off — goods that are broken, expired or spoiled and can no longer be sold. Confirmation removes them from the lot; deleting the record puts the stock back.")
            .schema([
                selects::branch_select("branch_id", "branch")
                    .relationship_query::<Branch, _>(|_: Cx, query: Builder<Branch>| query.filter(Branch::is_active.eq(true)))
                    .label("Branch")
                    .helper_text("The branch where the stock was damaged — the write-off is taken from that branch's stock."),
                selects::product_select_from("product_id", "product", |_, query: Builder<Product>| async move {
                    Ok(query.filter(Product::is_active.eq(true)))
                })
                .label("Product")
                .required()
                .helper_text("The damaged product — written off in its own base unit.")
                .live(),
                selects::relation_select("damage_reason_id", "reason", "name")
                    .label("Reason")
                    .required()
                    .live()
                    .helper_text("Why it is being written off (broken, expired, spoiled) — shown on the damage record and reports. Picking Other asks you to describe it."),
                lot_field(),
                serials_field(),
                TextInput::make("quantity_damaged")
                    .label("Quantity")
                    .numeric()
                    .required()
                    .min_value(0.01)
                    .max_value(1_000_000)
                    .helper_text("How many units are being written off, in the product's own unit.")
                    .suffix(|cx: Cx| async move { unit_of(cx.get("product_id").id()).await })
                    .visible_when(|cx: Cx| cx.get("serial_ids").blank()),
                TextInput::make("unit_cost")
                    .numeric()
                    .min_value(0)
                    .max_value(99_999_999.99)
                    .prefix("Rs.")
                    .helper_text("What each damaged unit cost you — used to work out the total damage value. Leave blank if unknown."),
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
            ])
            .columns(2)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["branch", "product", "reason", "unit"])
            .record_url(|cx: Cx| async move { standard_record_url(&DamageResource, &cx).await })
            .empty_state_heading("No damage records yet")
            .empty_state_description("Write-offs recorded in inventory will appear here.")
            .description(table_info_box("Every write-off is listed here — damaged, expired or spoiled stock, with the reason and the value removed from inventory. Deleting a manual write-off puts the stock back; write-offs that came from a customer return must be undone from the return itself. Filter by branch, product or reason, search by damage number, or export.")?)
            .columns([
                document_number("damage_number").label("Damage #").searchable().sortable(),
                TextColumn::make("branch.name"),
                TextColumn::make("product.name").searchable(),
                TextColumn::make("reason.name"),
                TextColumn::make("quantity_damaged").label("Quantity").format_state_using(|cx: Cx| {
                    quantity::format(cx.state().float(), cx.related::<UnitOfMeasure>("unit").as_deref())
                }),
                TextColumn::make("total_damage_cost").money(|_: Cx| currency_code()),
                TextColumn::make("created_at").date_time().sortable(),
            ])
            .default_sort_desc("created_at")
            .filters([
                filters::date::<Damage>("created_at", "Date"),
                Filter::make("damage_number")
                    .schema([TextInput::make("value").label("Damage #")])
                    .query(|cx: Cx, query: Builder<Damage>| async move {
                        let value = cx.data().at("value").clone();

                        Ok(match value.truthy() {
                            true => query.filter(col("damage_number").like(format!("%{}%", value.text()))),
                            false => query,
                        })
                    }),
                SelectFilter::make("branch_id").relationship("branch", "name"),
                Filter::make("product")
                    .schema([TextInput::make("value").label("Product")])
                    .query(|cx: Cx, query: Builder<Damage>| async move {
                        let value = cx.data().at("value").clone();
                        if !value.truthy() {
                            return Ok(query);
                        }
                        let named = col("name").like(format!("%{}%", value.text())) & Product::visible().await?;

                        Ok(query.filter(Damage::product.exists_where(named)))
                    }),
                SelectFilter::make("damage_reason_id")
                    .label("Reason")
                    .relationship("reason", "name"),
                filters::user("created_by", "creator", "Recorded by"),
            ])
            .record_actions([DeleteAction::make().before(delete_reverses)]))
    }
}

async fn unit_of(product_id: Option<u64>) -> laravel::Result<Option<String>> {
    let Some(id) = product_id else {
        return Ok(None);
    };
    let Some(product) = Product::scoped().await?.find(id).await? else {
        return Ok(None);
    };
    let unit = match product.base_unit_id {
        Some(id) => UnitOfMeasure::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(quantity::unit_label(unit.as_ref()).map(str::to_owned))
}

/// `reasonNeedsNote()`: the reason is "Other".
async fn reason_needs_note(cx: &Cx) -> laravel::Result<bool> {
    let Some(id) = cx.get("damage_reason_id").id() else {
        return Ok(false);
    };

    DamageReason::scoped()
        .await?
        .filter(DamageReason::id.eq(id) & DamageReason::code.eq(DamageReason::OTHER))
        .exists()
        .await
}

/// The lot that the damaged units came from. Parked lots aren't offered; expired and recalled ones
/// are, since writing them off is what this form is for.
fn lot_field() -> Component {
    selects::record_picker_over::<StockBatch, _, _>("stock_batch_id", "internal_batch_number", |cx: Cx| async move {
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
    .helper_text("Which consignment the damaged units came from. Not needed when serials are picked — each serial finds its own lot.")
    .live()
    // A form whose options were loaded before the lot was deactivated still names it.
    .rule(|cx: Cx| async move {
        let Some(id) = cx.state().id() else {
            return Ok(None);
        };
        let parked = match StockBatch::everywhere().await?.find(id).await? {
            Some(lot) => lot.is_inactive().await?,
            None => false,
        };

        Ok(parked.then(|| {
            "This lot is deactivated. Reactivate it from Stock Batches before writing stock off it.".to_owned()
        }))
    })
    .visible_when(|cx: Cx| !cx.get("product_id").blank())
    .required_when(|cx: Cx| !cx.get("product_id").blank() && cx.get("serial_ids").blank())
}

fn serials_field() -> Component {
    Select::make("serial_ids")
        .label("Serial Numbers")
        .multiple()
        .live()
        .helper_text(
            "For serial-tracked products: the individual damaged units. Each one is recorded as its own damage entry.",
        )
        .options(|cx: Cx| async move {
            let product = cx.get("product_id").id();
            let branch = cx.get("branch_id");
            let mut query = match branch.blank() {
                true => ProductSerial::scoped().await?,
                false => ProductSerial::scoped_without(Without {
                    branch: true,
                    ..Without::default()
                })
                .await?
                .filter(col("product_serials.branch_id").eq(branch.id())),
            };
            query = query.filter(col("product_serials.product_id").eq(product));
            let available = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE).await?;
            let serials = query
                .filter(col("product_serials.status_id").eq(available))
                .get()
                .await?;

            Ok(pairs(
                serials.into_iter().map(|serial| (serial.id, serial.serial_number)),
            ))
        })
        .visible_when(|cx: Cx| async move {
            let Some(id) = cx.get("product_id").id() else {
                return Ok(false);
            };
            let branch = cx.get("branch_id").id();

            match Product::scoped().await?.find(id).await? {
                Some(product) => product.has_available_serials(branch).await,
                None => Ok(false),
            }
        })
}

/// `DamageResource::apply($data)`.
async fn apply(data: &Value) -> laravel::Result<Damage> {
    let reason = match data["damage_reason_id"].id() {
        Some(id) => DamageReason::scoped().await?.find(id).await?,
        None => None,
    };
    let number = |name: &str| (!data[name].is_null()).then(|| data[name].float());

    damage_service::record_manual(&DamageData {
        branch_id: data["branch_id"].id().unwrap_or_default(),
        product_id: data["product_id"].id().unwrap_or_default(),
        unit_id: data["unit_id"].id(),
        damage_reason_code: reason.map(|reason| reason.code),
        quantity: number("quantity_damaged").unwrap_or(0.0),
        unit_cost: number("unit_cost"),
        note: data["note"].filled_text(),
        stock_batch_id: data["stock_batch_id"].id(),
        serial_ids: data["serial_ids"].clone(),
    })
    .await
}

/// `DamageResource::reverse($damage)`: puts the stock back.
async fn reverse(damage: &Damage) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let amount = php::float(damage.quantity_damaged.clone());
        stock_movement_service::record(
            damage.branch_id,
            damage.product_id.unwrap_or_default(),
            MovementType::DAMAGE_REVERSAL,
            amount,
            damage.unit_cost.clone().map(php::float),
            Some(Damage::PHP_CLASS),
            Some(damage.id),
            Some(&damage.damage_number),
            Some("Damage deletion reversal"),
            None,
            None,
            damage.stock_batch_id,
            false,
        )
        .await?;

        if let Some(id) = damage.stock_batch_id {
            let mut lot = StockBatch::scoped().await?.find_or_fail(id).await?;
            batch_service::reverse_damage(&mut lot, amount).await?;
        }
        if let Some(id) = damage.product_serial_id {
            let mut serial = ProductSerial::scoped().await?.find_or_fail(id).await?;
            serial_service::restore_to_stock(&mut serial, damage.branch_id).await?;
        }

        let context = json!({
            "damage_number": damage.damage_number,
            "quantity_reversed": damage.quantity_damaged.to_string(),
        });
        audit_log::record("damage.deleted", damage, context).await?;

        Ok(())
    })
    .await
}

/// Before the row is deleted: its stock goes back, unless a customer return made it.
async fn delete_reverses(cx: Cx) -> laravel::Result<()> {
    let damage = cx.record::<Damage>();
    if damage.source_type == "return_item" {
        Notification::make()
            .title("This damage originated from a customer return. Delete the return instead.")
            .danger()
            .send(&cx);

        return Err(cx.cancel());
    }
    if let Err(error) = reverse(&damage).await {
        Notification::make().title(error.to_string()).danger().send(&cx);

        return Err(cx.cancel());
    }

    Ok(())
}

pub struct ListDamages;

#[async_trait]
impl Page for ListDamages {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DamageResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateDamage;

#[async_trait]
impl Page for CreateDamage {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&DamageResource)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let branch = data["branch_id"].id().unwrap_or_default();
        if !context::current().can_access_branch(branch).await? {
            return Err(laravel::abort_with(403, "You do not have access to this branch."));
        }

        match apply(data).await {
            Ok(damage) => Ok(Some(Record::new(damage))),
            Err(error) => match error.downcast_ref::<StockReferenceException>() {
                Some(refusal) => Err(exceptions::invalid(refusal.field, refusal.message.clone())),
                None => Err(error),
            },
        }
    }
}
