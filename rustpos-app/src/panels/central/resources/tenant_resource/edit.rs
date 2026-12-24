//! `EditTenant`: what the platform decides for a business. That is who it is, its archived
//! invoices, its tax registration and invoice template, and its setup: currency, timezone, and how
//! stock and costs are tracked. The business sets the rest itself, and its features are on the
//! Entitlements page.

use admin::prelude::*;
use laravel::model::update;
use laravel::numeric::Decimal;
use serde_json::Map;

use super::{TenantResource, actions, archived_invoices_section, slug_field, slug_label};
use crate::models::central::{CustomInvoiceTemplate, Tenant, TenantSetting};
use crate::models::reference::{Currency, Locale};
use crate::services::documents::{invoice_business, sample_invoice};
use crate::services::price_settings::{COST_CALCULATED, COST_ENTERED};
use crate::services::product_tracking_settings::{self as tracking, MODE_FLEXIBLE};
use crate::services::storage::tenant_storage::{self, NewFile};
use crate::services::tenant_settings_writer;
use crate::services::tenants::administration::audit;
use crate::services::theme::{theme_fonts, theme_presets};
use crate::support::json::PhpJson;
use crate::support::locale::timezone_options;
use crate::support::{exceptions, php};
use crate::tenancy::context;

/// The settings that this page writes, by section. The rest of a section belongs to another
/// screen, so an old copy of this page never undoes what the business changed there.
const OWNED: [(&str, &[&str]); 3] = [
    (
        "invoice",
        &[
            "tin",
            "business_registration_no",
            "vat_enabled",
            "tax_registration_no",
            "template",
        ],
    ),
    ("locale", &["currency", "locale", "timezone"]),
    (
        "inventory",
        &[
            "cost_tracking_mode",
            "cost_price_mode",
            "tracking_mode",
            "allowed_modes",
        ],
    ),
];

pub struct EditTenant;

#[async_trait]
impl Page for EditTenant {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TenantResource)
    }

    fn navigation(&self) -> Option<Navigation> {
        Some(Navigation {
            label: "Settings",
            ..Navigation::default()
        })
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            actions::back_to_tenants().await?,
            actions::impersonate().label("Impersonate"),
            actions::quarantine(),
            actions::release_quarantine(),
            ActionGroup::make([actions::reset_admin_password(), actions::seed_stock_units("warning")])
                .label("Danger zone")
                .icon("heroicon-o-exclamation-triangle")
                .color("danger")
                .button(),
        ])
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        let sections = Schema::components([
            identity(),
            archived_invoices_section(),
            Tabs::make("Settings")
                .tabs([invoice_tab(), setup_tab()])
                .column_span_full(),
            // The script that repaints the invoice preview in the browser as the form changes.
            View::make("filament.central.tenant.partials.preview-bridge")
                .view_data(|cx: Cx| async move { bridge(&cx).await })
                .column_span_full(),
        ]);

        Ok(Some(sections.columns(2)))
    }

    async fn mutate_form_data_before_fill(&self, cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let settings = cx.record::<Tenant>().settings().await?;
        data["settings"] = settings.map_or_else(|| json!([]), |settings| json!(settings.to_nested()));

        Ok(data)
    }

    async fn handle_record_update(&self, cx: &Cx, record: &Record, data: &Value) -> laravel::Result<Option<Record>> {
        let Some(tenant) = record.model::<Tenant>() else {
            return Ok(None);
        };
        let mut tenant = (*tenant).clone();
        let thresholds = Some(data.at("ta_daily_thresholds").clone()).filter(|value| !value.is_null());
        update!(tenant {
            name: data.at("name").text(),
            slug: data.at("slug").text().to_lowercase(),
            is_ta_enabled: data.at("is_ta_enabled").truthy(),
            // PHP: the form lost this field, so every save clears it.
            ta_percentage: None::<Decimal>,
            ta_daily_thresholds: thresholds.map(PhpJson),
        })
        .await?;

        let mut fields: Vec<String> = Vec::new();
        if let Some(logo) = store_logo(cx, &tenant, data.at("branding_logo_upload")).await? {
            let logo = Map::from_iter([("logo_url".to_owned(), logo.into())]);
            tenant_settings_writer::write(&tenant, "branding", &logo).await?;
            fields.push("logo_url".to_owned());
        }
        for (section, keys) in OWNED {
            let values = only(data.at("settings").at(section), keys);
            tenant_settings_writer::write(&tenant, section, &values).await?;
            fields.extend(values.into_iter().map(|(key, _)| key));
        }
        audit(&tenant, "tenant.settings_updated", changed(fields)).await?;

        // Storing the logo counted it in the row.
        let tenant = Tenant::scoped().await?.find_or_fail(tenant.id).await?;

        Ok(Some(Record::new(tenant)))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        TenantResource.url("index", None).await.map(Some)
    }
}

/// `Arr::only($values, $keys)`.
fn only(values: &Value, keys: &[&str]) -> Map<String, Value> {
    value_entries(values)
        .filter(|(key, _)| keys.contains(&key.as_str()))
        .map(|(key, value)| (key.clone(), value.clone()))
        .collect()
}

fn value_entries(values: &Value) -> impl Iterator<Item = (&String, &Value)> {
    values.as_object().into_iter().flatten()
}

fn changed(fields: Vec<String>) -> Map<String, Value> {
    Map::from_iter([("fields".to_owned(), fields.into())])
}

/// Keeps an uploaded logo with the business's other files. Returns its path, which stays right
/// when the storage moves.
async fn store_logo(cx: &Cx, tenant: &Tenant, state: &Value) -> laravel::Result<Option<String>> {
    let Some(upload) = pending_logo(state).await? else {
        return Ok(None);
    };
    let bytes = upload.bytes().await?;
    let file = NewFile {
        bytes: &bytes,
        mime: upload.mime.as_deref(),
    };
    let stored = context::current()
        .run_for_tenant(
            std::sync::Arc::new(tenant.clone()),
            tenant_storage::put_file("logo", file),
        )
        .await;

    match stored {
        Err(error) if exceptions::is(&error, tenant_storage::QUOTA_EXCEEDED) => {
            Notification::make().title(error.to_string()).danger().send(cx);
            Ok(None)
        }
        stored => stored.map(Some),
    }
}

/// The logo that was chosen and isn't saved yet. The field's state is its file by key.
async fn pending_logo(state: &Value) -> laravel::Result<Option<Upload>> {
    let file = match state {
        Value::Object(files) => files.values().next(),
        Value::Array(files) => files.first(),
        file => Some(file),
    };

    Upload::from_state(file.unwrap_or(&Value::Null)).await
}

fn identity() -> Component {
    Section::make("Tenant")
        .description(format!(
            "The tenant's identity on the platform. {} changes are lower-cased on save.",
            slug_label()
        ))
        .schema([
            TextInput::make("name").label("Company Name").required().max_length(255),
            slug_field(),
            View::make("filament.central.tenant.logo-preview")
                .view_data(|cx: Cx| async move {
                    let logo = cx.get("settings.branding.logo_url");

                    Ok(json!({ "url": stored_file(&cx, &logo).await? }))
                })
                .column_span_full(),
            FileUpload::make("branding_logo_upload")
                .label("Logo")
                .image()
                .max_size(5120)
                .accepted_file_types(json!(["image/jpeg", "image/png", "image/gif", "image/webp"]))
                .store_files_when(false)
                .helper_text("JPEG, PNG, GIF or WEBP, up to 5MB. Replaces the current logo shown above. Shown on the tenant's login page, panel and POS terminal.")
                .column_span_full(),
        ])
        .columns(1)
}

/// The address of a file of the business: `resolveStored($value)`.
async fn stored_file(cx: &Cx, path: &Value) -> laravel::Result<Option<String>> {
    tenant_storage::resolve_url(path.as_str(), cx.find_record::<Tenant>().as_deref()).await
}

fn invoice_tab() -> Component {
    Tab::make("Invoice & tax")
        .schema([
            Section::make("Tax registration")
                .description("Business name, address, phone, email, website and logo are kept up to date by the business itself, in Administration → Business Settings.")
                .schema([
                    TextInput::make("settings.invoice.tin")
                        .label("TIN (Taxpayer Identification Number)")
                        .max_length(100)
                        .helper_text("Printed on every invoice and receipt when filled in, whether or not the business is VAT-registered."),
                    TextInput::make("settings.invoice.business_registration_no")
                        .label("Business registration no.")
                        .max_length(100),
                    Toggle::make("settings.invoice.vat_enabled")
                        .label("VAT registered")
                        .live()
                        .default(false)
                        .helper_text("Off by default. Off hides VAT everywhere for this tenant: no VAT rate on products or invoices, no VAT at checkout, no VAT figure or \"Tax Invoice\" heading on any print."),
                    TextInput::make("settings.invoice.tax_registration_no")
                        .label("VAT registration no.")
                        .max_length(100)
                        .visible_when(|cx: Cx| cx.get("settings.invoice.vat_enabled").truthy())
                        // A VAT-registered seller must head the document "Tax Invoice".
                        .helper_text("Filling this in changes the document title to \"Tax Invoice\"."),
                ])
                .columns(2),
            Section::make("Invoice template").schema([Select::make("settings.invoice.template")
                .label("Template")
                .options(|_: Cx| async move { templates().await })
                .default("default")
                .live()
                .helper_text("Used for every invoice this tenant prints.")]),
            View::make("filament.central.tenant.invoice-preview")
                .view_data(|cx: Cx| async move { invoice_preview(&cx).await })
                .column_span_full(),
            save_action("invoice", "Save invoice & tax", &["invoice"]),
        ])
        .columns(1)
}

async fn templates() -> laravel::Result<Value> {
    let custom = CustomInvoiceTemplate::scoped()
        .await?
        .filter(CustomInvoiceTemplate::is_active.eq(true))
        .pluck(CustomInvoiceTemplate::name)
        .await?;
    let mut options = vec![
        json!(["default", "Default (Classic)"]),
        json!(["template2", "Template 2 (Modern)"]),
        json!(["template3", "Template 3 (Card Style)"]),
    ];
    // PHP spreads this list into the others, which numbers it from 0 instead of by id.
    options.extend(
        custom
            .iter()
            .enumerate()
            .map(|(index, name)| json!([index, format!("Custom: {name}")])),
    );

    Ok(options.into())
}

/// `invoicePreviewData($get)`: a sample sale in the layouts that print it, with the business as its
/// own settings have it.
async fn invoice_preview(cx: &Cx) -> laravel::Result<Value> {
    let section = |name: &str| match cx.get(&format!("settings.{name}")) {
        Value::Object(section) => section,
        _ => Map::new(),
    };
    let mut invoice = section("invoice");
    let logo = stored_file(cx, invoice.get("business_logo").unwrap_or(&Value::Null)).await?;
    invoice.insert("business_logo".to_owned(), json!(logo));

    let mut branding = section("branding");
    let chosen = match pending_logo(&cx.get("branding_logo_upload")).await? {
        Some(upload) => upload.temporary_url().await?,
        None => None,
    };
    let logo = match chosen {
        Some(url) => Some(url),
        None => stored_file(cx, branding.get("logo_url").unwrap_or(&Value::Null)).await?,
    };
    branding.insert("logo_url".to_owned(), json!(logo));

    let business = invoice_business::from_settings(&json!({ "invoice": invoice, "branding": branding }));
    let symbol = tenant_settings_writer::currency_symbol_for(&cx.get("settings.locale.currency")).await?;
    let template = match cx.get("settings.invoice.template") {
        Value::Null => "default".into(),
        template => template,
    };
    let custom = match php::is_numeric(&template.text()) {
        true => {
            let id = u64::try_from(template.int()).unwrap_or_default();
            CustomInvoiceTemplate::scoped().await?.find(id).await?
        }
        false => None,
    };

    let mut data = sample_invoice::build(&business, symbol.as_deref().unwrap_or("Rs.")).view_data();
    data["template"] = template;
    data["custom_template"] = custom.map_or(Value::Null, |custom| Record::new(custom).attributes());

    Ok(data)
}

/// What `preview-bridge.js` works with.
async fn bridge(cx: &Cx) -> laravel::Result<Value> {
    let by_key = |steps: &[(&str, &str, &str)]| -> Map<String, Value> {
        steps
            .iter()
            .map(|(key, _, value)| ((*key).to_owned(), (*value).into()))
            .collect()
    };
    let fonts = theme_fonts::all();
    let stacks: Map<String, Value> = fonts
        .keys()
        .map(|key| (key.clone(), theme_fonts::stack(Some(key)).into()))
        .collect();
    let symbols: Map<String, Value> = Currency::scoped()
        .await?
        .get()
        .await?
        .into_iter()
        .map(|currency| (currency.code, currency.symbol.into()))
        .collect();

    Ok(json!({
        "presets": theme_presets::preview_sets(),
        "font_stacks": stacks,
        "radii": by_key(&theme_fonts::RADII),
        "scales": by_key(&theme_fonts::SCALES),
        "currency_symbols": symbols,
        "default_preset": theme_presets::DEFAULT_KEY,
        "default_font": theme_fonts::DEFAULT_BODY,
        "app_name": laravel::config().app.name,
        "currency": cx.get("settings.locale.currency"),
    }))
}

fn setup_tab() -> Component {
    let defaults = TenantSetting::INVENTORY_DEFAULTS;
    // Choosing a currency tells `preview-bridge.js`, which reads it back from the element.
    let announce = "$nextTick(() => window.dispatchEvent(new CustomEvent('preview:change')))";

    Tab::make("Setup")
        .schema([
            Section::make("Locale")
                .schema([
                    Select::make("settings.locale.currency")
                        .label("Currency")
                        .native_when(false)
                        .searchable()
                        .options(|_: Cx| async move { Currency::select_options().await.map(pairs) })
                        .helper_text("Drives the symbol on invoices and every money figure in the app.")
                        .extra_alpine_attributes(json!({
                            "data-preview-bind": "locale.currency",
                            "data-preview-value": "select.state",
                            "x-on:click": announce,
                            "x-on:keyup": announce,
                        })),
                    Select::make("settings.locale.locale")
                        .label("Locale")
                        .native_when(false)
                        .searchable()
                        .options(|_: Cx| async move { Locale::select_options().await.map(pairs) })
                        .helper_text("Number and date formatting throughout the tenant's app."),
                    Select::make("settings.locale.timezone")
                        .label("Timezone")
                        .native_when(false)
                        .searchable()
                        .options(|_: Cx| async move {
                            let regions = timezone_options::grouped()?;

                            Ok(pairs(regions.into_iter().map(|(region, zones)| (region, pairs(zones)))))
                        })
                        .helper_text("Drives the header clock and every date/time shown to this tenant."),
                ])
                .columns(3),
            Section::make("Costs")
                .schema([
                    Radio::make("settings.inventory.cost_tracking_mode")
                        .label("Cost tracking")
                        .options(pairs([
                            ("disabled", "Disabled"),
                            ("optional", "Optional"),
                            ("required", "Required"),
                        ]))
                        .descriptions(json!({
                            "disabled": "Hide purchase costs and Gross Profit. Existing costs are preserved.",
                            "optional": "Allow unknown costs. Gross Profit is marked Estimated when costs are missing.",
                            "required": "Require purchase costs on new GRNs and opening stock. Enter 0 for verified zero cost. Historical missing costs never block sales.",
                        }))
                        .default("optional")
                        .required(),
                    Radio::make("settings.inventory.cost_price_mode")
                        .label("Cost Price on GRNs")
                        .options(pairs([(COST_ENTERED, "Entered (default)"), (COST_CALCULATED, "Calculated")]))
                        .descriptions(json!({
                            COST_ENTERED: "The cost is entered on the GRN. The till is held only to the discount permissions on the role.",
                            COST_CALCULATED: "Worked out on the GRN from the Supplier Price, less discounts, with free goods spread last. Brings supplier price lists, the Minimum Selling Price, the Cashier Discount Limit and discount authorization codes.",
                        }))
                        .default(defaults.cost_price_mode)
                        .required(),
                ])
                .columns(2),
            Section::make("Product tracking")
                .description("Pick one fixed shape to remove the tracking choice from the product form, or \"Custom\" and tick the shapes this business uses. Products keep their own tracking underneath and go back to it under \"Custom\".")
                .schema([
                    Radio::make("settings.inventory.tracking_mode")
                        .hidden_label()
                        .options(pairs(tracking::OPTIONS.map(|option| (option.mode, option.label))))
                        .descriptions(by_mode(tracking::OPTIONS.map(|option| (option.mode, option.description))))
                        .default(defaults.tracking_mode)
                        .required()
                        .live()
                        .column_span_full(),
                    // A fixed shape is one shape already. A hidden field isn't validated, so an
                    // empty list never blocks such a business.
                    CheckboxList::make("settings.inventory.allowed_modes")
                        .label("Tracking types to offer")
                        .options(pairs(tracking::profile_labels()))
                        .descriptions(by_mode(tracking::CHOICE_HINTS))
                        .default(json!(defaults.allowed_modes))
                        .helper_text("Tick two or more and the product form offers just those; tick exactly one and every product is simply that.")
                        .visible_when(|cx: Cx| cx.get("settings.inventory.tracking_mode") == MODE_FLEXIBLE)
                        .required()
                        .min_items(1)
                        .column_span_full(),
                ]),
            save_action("setup", "Save setup", &["locale", "inventory"]),
        ])
        .columns(1)
}

fn by_mode<const N: usize>(texts: [(&str, &str); N]) -> Value {
    texts
        .into_iter()
        .map(|(mode, text)| (mode.to_owned(), text.into()))
        .collect::<Map<_, _>>()
        .into()
}

/// A tab's own button: saves only the settings of the tab, and leaves the rest of the page as it is.
fn save_action(name: &str, label: &'static str, sections: &'static [&'static str]) -> Component {
    Actions::make([Action::make(format!("save_{name}_section"))
        .label(label)
        .color("primary")
        .action(move |cx: Cx| async move {
            for section in sections {
                persist_section(&cx, section).await?;
            }
            Notification::make()
                .title(format!("{} saved.", label.trim_start_matches("Save ")))
                .success()
                .send(&cx);

            Ok(())
        })])
}

/// Saves a section as the form has it, without the fields' own rules: the writer cleans it.
async fn persist_section(cx: &Cx, section: &str) -> laravel::Result<()> {
    let tenant = cx.record::<Tenant>();
    let keys = OWNED
        .into_iter()
        .find(|(name, _)| *name == section)
        .map_or::<&[&str], _>(&[], |(_, keys)| keys);
    let values = only(&cx.property(&format!("data.settings.{section}")), keys);

    tenant_settings_writer::write(&tenant, section, &values).await?;
    let fields = values.into_iter().map(|(key, _)| key).collect();

    audit(&tenant, "tenant.settings_updated", changed(fields)).await
}
