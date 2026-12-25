//! `App\Filament\Resources\ProductSerialResource` and its pages. Serials come from a GRN, so there
//! is no create or edit page: only the status changes.

use admin::prelude::*;
use laravel::db::col;

use crate::models::inventory::{ProductSerial, SerialRepairHistory};
use crate::models::lookups::Status;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{document_number, filters, statuses};
use crate::services::audit_log;
use crate::services::serial_service::{self, RepairData};
use crate::support::{clock, reason_options};

pub struct ProductSerialResource;

#[async_trait]
impl Resource for ProductSerialResource {
    fn config(&self) -> Config {
        Config {
            model: ProductSerial::PHP_CLASS,
            slug: "product-serials",
            label: "product serial",
            plural_label: "product serials",
            module: "inventory_serials",
            record_title: None,
            navigation: Some(Navigation {
                label: "Serial Numbers",
                icon: "heroicon-o-hashtag",
                group: Some("Inventory"),
                sort: 50,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListProductSerials),
            route("view", "/{record}", &ViewProductSerial),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["status"])
            .record_url(|cx: Cx| async move { standard_record_url(&ProductSerialResource, &cx).await })
            .empty_state_heading("No serial numbers yet")
            .empty_state_description("Serial-tracked products will appear here once received.")
            .description(table_info_box("One row per serial number — each serial is a single physical item tracked from receipt to sale, return, repair or write-off. Filter by product or status, search by serial number, open a row for its history, or use row actions to mark a unit lost or damaged, write it off, or begin and complete a repair.")?)
            .columns([
                document_number("serial_number").label("Serial #").searchable(),
                TextColumn::make("product.name").searchable(),
                TextColumn::make("branch.name").placeholder("—"),
                TextColumn::make("status.name").badge().color(|cx: Cx| {
                    statuses::color_or_gray(cx.related::<Status>("status").and_then(|status| status.color.clone()).as_deref())
                }),
            ])
            .filters([
                filters::text::<ProductSerial>("serial", "Serial #", &["serial_number"], Some("Serial number")),
                SelectFilter::make("product_id")
                    .relationship("product", "name")
                    .searchable()
                    .preload(),
                SelectFilter::make("status_id")
                    .label("Status")
                    .options(|_: Cx| async {
                        let statuses = statuses::for_context(Status::CTX_PRODUCT_SERIAL).await?;

                        Ok(pairs(statuses.into_iter().map(|status| (status.id, status.name))))
                    })
                    .searchable()
                    .preload(),
                SelectFilter::make("branch_id")
                    .label("Branch")
                    .relationship("branch", "name")
                    .searchable()
                    .preload(),
                Filter::make("created_at")
                    .label("Date")
                    .schema([
                        DatePicker::make("from").label("From").inline_label_when(false),
                        DatePicker::make("to").label("To").inline_label_when(false),
                    ])
                    .columns(2)
                    .query(|cx: Cx, query: Builder<ProductSerial>| async move {
                        filters::whole_days(&cx, query, "created_at")
                    }),
            ])
            .record_actions([
                view_action(),
                mark_lost_action(),
                mark_damaged_action(),
                write_off_action(),
                begin_repair_action(),
                complete_repair_action(),
            ]))
    }
}

fn view_action() -> Action {
    Action::make("view")
        .url(|cx: Cx| async move { ProductSerialResource.url("view", cx.any_record().as_ref()).await })
        .visible_when(|cx: Cx| async move {
            match cx.any_record() {
                Some(record) => ProductSerialResource.can_view(&record).await,
                None => Ok(false),
            }
        })
}

/// The row's serial, to change.
fn serial_of(cx: &Cx) -> ProductSerial {
    (*cx.record::<ProductSerial>()).clone()
}

fn mark_lost_action() -> Action {
    Action::make("mark_lost")
        .label("Mark Lost")
        .visible_when(|_: Cx| allows("inventory_serials.manage"))
        .requires_confirmation()
        .schema([Textarea::make("notes")
            .max_length(500)
            .helper_text("Optional — what happened and any details worth remembering.")])
        .action(|cx: Cx| async move {
            let (mut serial, notes) = (serial_of(&cx), cx.data().at("notes").clone());
            serial_service::mark_lost(&mut serial, &notes.text()).await?;
            let context = json!({ "serial_number": serial.serial_number, "notes": notes });
            audit_log::record("serial.lost", &serial, context).await?;
            Notification::make().title("Serial marked as lost.").success().send(&cx);

            Ok(())
        })
}

fn mark_damaged_action() -> Action {
    Action::make("mark_damaged")
        .label("Mark Damaged")
        .visible_when(|_: Cx| allows("inventory_serials.manage"))
        .requires_confirmation()
        .schema([Textarea::make("notes")
            .max_length(500)
            .helper_text("Optional — what is wrong with this unit and any details worth remembering.")])
        .action(|cx: Cx| async move {
            let (mut serial, notes) = (serial_of(&cx), cx.data().at("notes").clone());
            serial_service::mark_damaged(&mut serial, &notes.text()).await?;
            let context = json!({ "serial_number": serial.serial_number, "notes": notes });
            audit_log::record("serial.damaged", &serial, context).await?;
            Notification::make()
                .title("Serial marked as damaged.")
                .success()
                .send(&cx);

            Ok(())
        })
}

fn write_off_action() -> Action {
    let is_other = |cx: Cx| cx.get("reason") == reason_options::OTHER;

    Action::make("write_off")
        .label("Write Off")
        .color("danger")
        .visible_when(|_: Cx| allows("inventory_serials.manage"))
        .requires_confirmation()
        .schema([
            Select::make("reason")
                .label("Reason")
                .options(pairs(reason_options::serial_write_off().iter().copied()))
                .required()
                .live()
                .helper_text("Why this unit is being written off — recorded permanently on the serial."),
            Textarea::make("reason_detail")
                .label(move |cx: Cx| match is_other(cx) {
                    true => "Describe the reason (required)",
                    false => "Details (optional)",
                })
                .max_length(500)
                .visible_when(move |cx: Cx| cx.get("reason").blank() || is_other(cx))
                .required_when(is_other),
        ])
        .action(|cx: Cx| async move {
            let (mut serial, data) = (serial_of(&cx), cx.data());
            let reason = reason_options::combine(
                data.at("reason").filled_text().as_deref(),
                data.at("reason_detail").filled_text().as_deref(),
                reason_options::serial_write_off(),
            )
            .unwrap_or_default();
            serial_service::write_off(&mut serial, &reason).await?;
            let context = json!({ "serial_number": serial.serial_number, "reason": reason });
            audit_log::record("serial.written_off", &serial, context).await?;
            Notification::make().title("Serial written off.").success().send(&cx);

            Ok(())
        })
}

/// `inventory_serials.repair`, and whether the serial is under repair now.
async fn repairs(cx: &Cx, under_repair: bool) -> laravel::Result<bool> {
    if !allows("inventory_serials.repair").await? {
        return Ok(false);
    }
    let status = cx.record::<ProductSerial>().status_code().await?;

    Ok((status.as_deref() == Some(Status::SERIAL_UNDER_REPAIR)) == under_repair)
}

fn begin_repair_action() -> Action {
    Action::make("begin_repair")
        .label("Begin Repair")
        .visible_when(|cx: Cx| async move { repairs(&cx, false).await })
        .schema([
            Textarea::make("description")
                .required()
                .max_length(1000)
                .helper_text("What is wrong with the unit — recorded on the repair record."),
            DatePicker::make("started_at")
                .required()
                .default(|_: Cx| clock::today().to_string()),
            TextInput::make("repaired_by")
                .max_length(100)
                .helper_text("Who is doing the repair (name or staff)."),
            Textarea::make("notes")
                .max_length(500)
                .helper_text("Optional — extra details for the repair."),
        ])
        .action(|cx: Cx| async move {
            let mut serial = serial_of(&cx);
            let data: RepairData = serde_json::from_value(cx.data().clone())?;
            serial_service::begin_repair(&mut serial, &data).await?;
            let context = json!({ "serial_number": serial.serial_number, "description": data.description });
            audit_log::record("serial.repair_started", &serial, context).await?;
            Notification::make().title("Repair started.").success().send(&cx);

            Ok(())
        })
}

fn complete_repair_action() -> Action {
    Action::make("complete_repair")
        .label("Complete Repair")
        .visible_when(|cx: Cx| async move { repairs(&cx, true).await })
        .schema([
            Select::make("outcome")
                .options(pairs([
                    ("repaired", "Repaired"),
                    ("unrepairable", "Unrepairable"),
                    ("returned_to_customer", "Returned to Customer"),
                ]))
                .required()
                .helper_text(
                    "What happened to the unit: it works again, it cannot be fixed, or it goes back to the customer.",
                ),
            Textarea::make("notes")
                .max_length(500)
                .helper_text("Optional — details about how the repair went."),
        ])
        .action(|cx: Cx| async move {
            let serial = cx.record::<ProductSerial>();
            let open = SerialRepairHistory::scoped()
                .await?
                .filter(SerialRepairHistory::product_serial_id.eq(serial.id))
                .filter(col("completed_at").is_null())
                .order_by(SerialRepairHistory::started_at.desc())
                .first()
                .await?;
            let Some(mut repair) = open else {
                Notification::make()
                    .title("No open repair found for this serial.")
                    .danger()
                    .send(&cx);

                return Ok(());
            };
            let data = cx.data();
            let outcome = data.at("outcome").text();
            let notes = data.at("notes").filled_text();
            let branch = repair.branch_id.or(serial.branch_id).unwrap_or(0);
            serial_service::complete_repair(&mut repair, &outcome, notes.as_deref(), branch).await?;
            let context = json!({ "serial_number": serial.serial_number, "outcome": outcome });
            audit_log::record("serial.repair_completed", &*serial, context).await?;
            Notification::make().title("Repair completed.").success().send(&cx);

            Ok(())
        })
}

pub struct ListProductSerials;

#[async_trait]
impl Page for ListProductSerials {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductSerialResource)
    }
}

pub struct ViewProductSerial;

#[async_trait]
impl Page for ViewProductSerial {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ProductSerialResource)
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(Schema::components([
            Section::make(())
                .schema([
                    TextEntry::make("serial_number"),
                    TextEntry::make("product.name"),
                    TextEntry::make("branch.name").placeholder("—"),
                    TextEntry::make("status.name").badge().color(status_color),
                    TextEntry::make("currentCustomer.name")
                        .label("Current Customer")
                        .placeholder("—"),
                ])
                .columns(3),
            Section::make("Repair History").schema([RepeatableEntry::make("repairHistory")
                .schema([
                    TextEntry::make("description"),
                    TextEntry::make("started_at").date(),
                    TextEntry::make("completed_at").date().placeholder("Open"),
                    TextEntry::make("outcome").placeholder("—"),
                ])
                .columns(4)
                .column_span_full()]),
        ])))
    }
}

/// `$this->record->status?->color ?? 'gray'`.
async fn status_color(cx: Cx) -> laravel::Result<String> {
    let status = Status::scoped()
        .await?
        .find(cx.record::<ProductSerial>().status_id)
        .await?;

    Ok(status
        .and_then(|status| status.color)
        .unwrap_or_else(|| "gray".to_owned()))
}
