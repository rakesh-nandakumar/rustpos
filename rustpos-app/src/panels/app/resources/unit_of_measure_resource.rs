//! `App\Filament\Resources\UnitOfMeasureResource` and its pages.
//!
//! A unit's tracking defaults only prefill new products. Changing them never alters a product
//! that exists, so that stock on the shelf isn't re-keyed by a template.

use admin::prelude::*;

use crate::models::lookups::UnitOfMeasure;
use crate::panels::app::concerns::{changes, standard_record_url, standard_table_defaults, table_info_box};
use crate::services::audit_log;

pub struct UnitOfMeasureResource;

#[async_trait]
impl Resource for UnitOfMeasureResource {
    fn config(&self) -> Config {
        Config {
            model: UnitOfMeasure::PHP_CLASS,
            slug: "unit-of-measures",
            label: "Unit of Measure",
            plural_label: "Units of Measure",
            module: "isms_units",
            record_title: None,
            navigation: Some(Navigation {
                label: "Units of Measure",
                icon: "heroicon-o-scale",
                group: Some("Master Data"),
                sort: 25,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListUnitOfMeasures),
            route("create", "/create", &CreateUnitOfMeasure),
            route("edit", "/{record}/edit", &EditUnitOfMeasure),
        ]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([unit_section(), tracking_section()]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&UnitOfMeasureResource, &cx).await })
            .empty_state_heading("No units of measure yet")
            .empty_state_description("Add the units your products are counted, weighed or measured in.")
            .description(table_info_box("The units your products are counted, weighed or measured in — e.g. EACH, KG, BOX. Each unit carries the tracking defaults new products start with (batch/serial/expiry), plus whether fractional quantities like 1.5 are allowed. Search or filter by active/batch/fractional; open a row to edit; the Products column shows how many products use each unit.")?)
            .columns([
                TextColumn::make("code").badge().searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                IconColumn::make("is_fractional").label("Fractional").boolean(),
                IconColumn::make("default_is_batch_tracked").label("Batch").boolean(),
                IconColumn::make("default_is_serial_tracked").label("Serial").boolean(),
                IconColumn::make("default_is_expiry_tracked").label("Expiry").boolean(),
                TextColumn::make("products_count").label("Products").counts("products"),
                TextColumn::make("sort_order").label("Order").sortable().toggled_hidden_by_default(),
                IconColumn::make("is_active").label("Active").boolean(),
                TextColumn::make("deleter.name").label("Deleted by").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("deleted_at").label("Deleted at").date_time().placeholder("—").toggled_hidden_by_default(),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("default_is_batch_tracked").label("Batch-tracked by default"),
                TernaryFilter::make("is_fractional").label("Fractional"),
                TrashedFilter::make(),
            ])
            .default_sort("sort_order")
            .record_actions([
                EditAction::make(),
                DeleteAction::make().after(deleted),
                RestoreAction::make().after(restored),
            ]))
    }
}

fn unit_section() -> Component {
    Section::make("Unit")
        .schema([
            TextInput::make("code")
                .required()
                .max_length(20)
                .alpha_num()
                .helper_text("Short identifier used in code and on documents, e.g. EACH, KG, BOX. Cannot be changed once products use it.")
                .disabled_when(|cx: Cx| cx.any_record().is_some())
                .dehydrated_when(|cx: Cx| cx.any_record().is_none())
                .unique(Unique::default())
                .after_state_updated(|cx: Cx| async move {
                    cx.set("code", normalised(&cx.state()));
                    Ok(())
                }),
            TextInput::make("name").required().max_length(60).helper_text("What operators see in selects, e.g. Kilogram."),
            TextInput::make("sort_order")
                .numeric()
                .default(0)
                .min_value(0)
                .max_value(65535)
                .helper_text("Lower sorts first in unit selects."),
            Toggle::make("is_fractional")
                .label("Allows fractional quantities")
                .helper_text("On for units sold by weight or volume, where 1.5 is a valid quantity. Off for units counted in whole numbers."),
            Toggle::make("is_active")
                .default(true)
                .helper_text("Inactive units stay on existing products but are no longer offered when creating one."),
        ])
        .columns(2)
}

fn tracking_section() -> Component {
    Section::make("Default product tracking")
        .description("A template to save typing, not a rule. These values prefill the tracking toggles when this unit is chosen as a product's base unit; the product form can override every one of them, and the product's own settings are what stock and pricing use. Changing them here never alters products that already exist.")
        .schema([
            Toggle::make("default_is_batch_tracked")
                .label("Batch-tracked by default")
                .helper_text("On: new products in this unit start tracking stock per batch/lot, each with its own cost, price and dates. Off: they start as a single pool whose price the latest receipt overwrites.")
                .live()
                .after_state_updated(|cx: Cx| async move {
                    if !cx.state().truthy() {
                        cx.set("default_is_expiry_tracked", false);
                        cx.set("default_is_serial_tracked", false);
                    }
                    Ok(())
                }),
            Toggle::make("default_is_serial_tracked")
                .label("Serial-tracked by default")
                .helper_text("On: new products in this unit start requiring a serial number for every unit received on a GRN. Needs batch tracking.")
                .disabled_when(|cx: Cx| !cx.get("default_is_batch_tracked").truthy())
                .dehydrate_state_using(with_batch_tracking),
            Toggle::make("default_is_expiry_tracked")
                .label("Expiry-tracked by default")
                .helper_text("On: new products in this unit start requiring an expiry date on every GRN line and sell soonest-expiry-first. Needs batch tracking.")
                .disabled_when(|cx: Cx| !cx.get("default_is_batch_tracked").truthy())
                .dehydrate_state_using(with_batch_tracking),
        ])
        .columns(3)
}

/// Serial and expiry tracking are facts about one item of a batch: without batches, neither.
fn with_batch_tracking(cx: Cx) -> bool {
    cx.get("default_is_batch_tracked").truthy() && cx.state().truthy()
}

/// Codes are compared verbatim everywhere, so they are normalised once, here.
fn normalised(code: &Value) -> String {
    code.text().trim().to_uppercase()
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let unit = cx.record::<UnitOfMeasure>();
    let context = json!({
        "code": unit.code,
        "name": unit.name,
        "description": format!("Deleted unit of measure \"{}\" ({}). Existing products keep it; it is no longer offered for new ones.", unit.name, unit.code),
    });
    audit_log::record("unit_of_measure.deleted", &*unit, context).await?;

    Ok(())
}

async fn restored(cx: Cx) -> laravel::Result<()> {
    let unit = cx.record::<UnitOfMeasure>();
    let context = json!({ "code": unit.code, "name": unit.name });
    audit_log::record("unit_of_measure.restored", &*unit, context).await?;

    Ok(())
}

pub struct ListUnitOfMeasures;

#[async_trait]
impl Page for ListUnitOfMeasures {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnitOfMeasureResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

pub struct CreateUnitOfMeasure;

#[async_trait]
impl Page for CreateUnitOfMeasure {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnitOfMeasureResource)
    }

    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        data["code"] = normalised(&data["code"]).into();

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let unit = cx.record::<UnitOfMeasure>();
        let context = json!({
            "code": unit.code,
            "name": unit.name,
            "defaults": unit.tracking_defaults(),
            "description": format!("Created unit of measure \"{}\" ({}).", unit.name, unit.code),
        });
        audit_log::record("unit_of_measure.created", &*unit, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        UnitOfMeasureResource.url("index", None).await.map(Some)
    }
}

pub struct EditUnitOfMeasure;

#[async_trait]
impl Page for EditUnitOfMeasure {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&UnitOfMeasureResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        cx.keep("originalValues", only(&cx.record::<UnitOfMeasure>()));

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let unit = cx.record::<UnitOfMeasure>();
        let (changed, changes) = changes(&cx.kept("originalValues"), &only(&unit), &FIELDS);
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let applies = match changed.iter().any(|field| field.starts_with("default_")) {
            true => " Tracking defaults apply to products created from now on; existing products are unchanged.",
            false => "",
        };
        let context = json!({
            "code": unit.code,
            "name": unit.name,
            "changed": changed,
            "changes": changes,
            "description": format!("Updated unit of measure \"{}\" ({}){list}.{applies}", unit.name, unit.code),
        });
        audit_log::record("unit_of_measure.updated", &*unit, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        UnitOfMeasureResource.url("index", None).await.map(Some)
    }
}

const FIELDS: [&str; 7] = [
    "name",
    "is_fractional",
    "is_active",
    "sort_order",
    "default_is_batch_tracked",
    "default_is_serial_tracked",
    "default_is_expiry_tracked",
];

/// `$this->record->only([..])` of the fields that an edit can change.
fn only(unit: &UnitOfMeasure) -> Value {
    json!({
        "name": unit.name,
        "is_fractional": unit.is_fractional,
        "is_active": unit.is_active,
        "sort_order": unit.sort_order,
        "default_is_batch_tracked": unit.default_is_batch_tracked,
        "default_is_serial_tracked": unit.default_is_serial_tracked,
        "default_is_expiry_tracked": unit.default_is_expiry_tracked,
    })
}
