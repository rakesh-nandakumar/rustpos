//! `App\Filament\Central\Resources\TenantResource` and its pages: the businesses on the platform.
//!
//! Not here yet: the Data and Database pages with what leads to them.

mod actions;
mod audit_logs;
mod branches;
mod card_machines;
mod create;
mod edit;
mod entitlements;
mod list;
mod payment_methods;
mod relations;
mod roles;
mod tills;
mod users;

use admin::prelude::*;
use laravel::db::col;

use crate::models::central::Tenant;
use crate::panels::report_date_range;
use crate::services::storage::storage_config;
use crate::support::{php, shared};
use data::config::Tenancy;

pub struct TenantResource;

#[async_trait]
impl Resource for TenantResource {
    fn config(&self) -> Config {
        Config {
            model: Tenant::PHP_CLASS,
            slug: "tenants",
            label: "tenant",
            plural_label: "tenants",
            module: "",
            record_title: Some("name"),
            navigation: Some(Navigation {
                label: "Tenants",
                icon: "heroicon-o-building-office-2",
                sort: 1,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &list::ListTenants),
            route("create", "/create", &create::CreateTenant),
            route("edit", "/{record}/edit", &edit::EditTenant),
            route(
                "entitlements",
                "/{record}/entitlements",
                &entitlements::ManageTenantEntitlements,
            ),
        ]
    }

    fn relations(&self) -> Vec<&'static dyn RelationManager> {
        vec![
            &users::UsersRelationManager,
            &roles::RolesRelationManager,
            &branches::BranchesRelationManager,
            &tills::TillsRelationManager,
            &card_machines::CardMachinesRelationManager,
            &payment_methods::PaymentMethodsRelationManager,
            &audit_logs::AuditLogsRelationManager,
        ]
    }

    fn record_sub_navigation(&self) -> Vec<&'static str> {
        vec!["edit", "entitlements"]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            Section::make("Tenant Details")
                .schema([
                    TextInput::make("name")
                        .label("Company Name")
                        .required()
                        .max_length(255)
                        .extra_input_attributes(|cx: Cx| match cx.operation() {
                            "create" => json!({ "x-on:input": FILL_FROM_NAME }),
                            _ => json!({}),
                        }),
                    slug_field().extra_input_attributes(json!({ "id": "tenant-slug-field" })),
                    // `TenantProvisioner` makes the owner's account of these.
                    TextInput::make("admin_name")
                        .label("Owner Name")
                        .required()
                        .max_length(255)
                        .visible_on(&["create"])
                        .extra_input_attributes(json!({ "id": "tenant-admin-name-field" })),
                    TextInput::make("admin_email")
                        .label("Owner Email")
                        .email()
                        .required()
                        .max_length(255)
                        .visible_on(&["create"])
                        .extra_input_attributes(json!({ "id": "tenant-admin-email-field" })),
                    Select::make("creation_mode")
                        .label("Initial database")
                        .options(pairs([("normal", "Create with default data and a new owner")]))
                        .default("normal")
                        .required()
                        .live()
                        .visible_on(&["create"])
                        .column_span_full(),
                ])
                .columns(2),
            archived_invoices_section(),
        ]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .description("Every tenant workspace on the platform — each row is one customer's own app and address. Search by name or workspace, filter by status; open a row to manage its settings (invoicing, tax, setup), features and entitlements, or use the row actions to suspend/resume it or impersonate its administrator. The storage columns show each tenant's share of the platform bucket.")
            .columns(columns())
            .default_sort("name")
            .filters([
                Filter::make("search")
                    .label("Search")
                    .schema([TextInput::make("value")
                        .label("Name or subdomain")
                        .placeholder("e.g. Acme or acme")
                        .column_span_full()])
                    .query(|cx: Cx, query: Builder<Tenant>| {
                        let value = cx.data().at("value");
                        if !value.truthy() {
                            return query;
                        }
                        let pattern = format!("%{}%", value.text());

                        query.filter(Tenant::name.like(pattern.clone()) | Tenant::slug.like(pattern))
                    }),
                SelectFilter::make("status").label("Status").options(pairs([
                    (Tenant::STATUS_TRIAL, "Trial"),
                    (Tenant::STATUS_ACTIVE, "Active"),
                    (Tenant::STATUS_SUSPENDED, "Suspended"),
                    (Tenant::STATUS_CANCELLED, "Cancelled"),
                ])),
                TernaryFilter::make("is_ta_enabled").label("Archived invoices switched on"),
                TernaryFilter::make("is_ta_quarantined").label("Archived invoices locked down"),
                report_date_range::list_filter::<Tenant>("created_at", "Created"),
            ])
            .record_actions([
                EditAction::make(),
                actions::suspend(),
                actions::resume(),
                actions::quarantine(),
                actions::release_quarantine(),
                actions::impersonate()
                    .label("Auto-impersonate"),
                actions::view_credentials(),
                actions::seed_stock_units("danger"),
            ]))
    }
}

/// Fills the workspace and the owner from the business's name while it's typed, in the browser
/// only. The fields are found by their ids, since they aren't beside each other.
const FILL_FROM_NAME: &str = r"let name = $event.target.value;
let slug = name.toLowerCase().trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/(^-+|-+$)/g, '');
let apply = (id, value) => {
    let el = document.getElementById(id);
    if (! el) return;
    el.value = value;
    el.dispatchEvent(new Event('input'));
};
apply('tenant-slug-field', slug);
apply('tenant-admin-name-field', name ? name + ' Admin' : '');
apply('tenant-admin-email-field', slug ? 'admin@' + slug + '.com' : '');";

fn columns() -> Vec<Column> {
    vec![
        TextColumn::make("name").searchable().sortable(),
        TextColumn::make("slug").badge().searchable(),
        IconColumn::make("is_ta_enabled").label("TA enabled").boolean().sortable(),
        IconColumn::make("is_ta_quarantined")
            .label("Quarantined")
            .boolean()
            .true_icon("heroicon-o-shield-exclamation")
            .true_color("danger")
            .false_icon("heroicon-o-minus")
            .false_color("gray")
            .tooltip(|cx: Cx| {
                let tenant = cx.record::<Tenant>();
                let since = tenant
                    .ta_quarantined_at
                    .map_or(String::new(), |at| at.strftime("%d %b %Y %H:%M").to_string());

                tenant.is_ta_quarantined.then(|| format!("Quarantined since {since}: every account is treated as an archived-invoice user and the archived invoices pages are hidden."))
            })
            .sortable(),
        TextColumn::make("status")
            .badge()
            .color(|cx: Cx| match &*cx.state().text() {
                Tenant::STATUS_ACTIVE => "success",
                Tenant::STATUS_TRIAL => "info",
                Tenant::STATUS_SUSPENDED => "danger",
                _ => "gray",
            })
            .tooltip(|cx: Cx| match &*cx.state().text() {
                Tenant::STATUS_ACTIVE => Some("Live: the tenant serves traffic normally."),
                Tenant::STATUS_TRIAL => Some("Trial: live and serving, but still on trial terms."),
                Tenant::STATUS_SUSPENDED => Some("Suspended: blocked from serving traffic until resumed. Its data is kept."),
                Tenant::STATUS_CANCELLED => Some("Cancelled: no longer a customer. Data is kept for the record."),
                _ => None,
            }),
        TextColumn::make("users_count")
            .label("Users")
            .state(|cx: Cx| async move { user_count(cx.record::<Tenant>().id).await }),
        // By the stored count, which `storage:recalculate-usage` and every upload keep up to date.
        TextColumn::make("storage_used_bytes")
            .label("Storage used")
            .sortable()
            .format_state_using(|cx: Cx| format_bytes(cx.state().int()))
            .description(|cx: Cx| async move {
                let share = quota_percent(&cx.record::<Tenant>()).await?;

                Ok(share.map(|share| format!("{}% of platform quota", php::number_format(share, 1))))
            })
            .color(|cx: Cx| async move {
                Ok(match quota_percent(&cx.record::<Tenant>()).await? {
                    Some(share) if share >= 25.0 => Some("danger"),
                    Some(share) if share >= 10.0 => Some("warning"),
                    _ => None,
                })
            })
            .summarize([Sum::make()
                .label("Total")
                .format_state_using(|cx: Cx| format_bytes(cx.state().int()))]),
        TextColumn::make("storage_files_count")
            .label("Files")
            .sortable()
            .numeric()
            .toggleable(),
        TextColumn::make("storage_calculated_at")
            .label("Usage as of")
            .since()
            .placeholder("never")
            .tooltip(|cx: Cx| {
                let counted = cx.record::<Tenant>().storage_calculated_at;

                counted.map(|at| at.strftime("%a, %b %-d, %Y %-I:%M %p").to_string())
            })
            .toggled_hidden_by_default(),
        TextColumn::make("created_at").date().sortable(),
    ]
}

/// The users of a business, counted without its scope: Master Control has no tenant.
async fn user_count(tenant_id: u64) -> laravel::Result<u64> {
    shared::table("users")
        .filter(col("deleted_at").is_null())
        .filter(col("tenant_id").eq(tenant_id))
        .count()
        .await
}

/// `formatBytes($bytes)`: the unit goes by the size, because one business has nothing and another
/// years of pictures.
fn format_bytes(bytes: i64) -> String {
    let in_units = |unit: i64, decimals| php::number_format(bytes as f64 / unit as f64, decimals);

    match bytes {
        1_073_741_824.. => format!("{} GB", in_units(1_073_741_824, 2)),
        1_048_576.. => format!("{} MB", in_units(1_048_576, 1)),
        1024.. => format!("{} KB", in_units(1024, 0)),
        _ => format!("{bytes} B"),
    }
}

/// The business's share of the platform's quota, which all of them use up together. `None` without a
/// quota.
async fn quota_percent(tenant: &Tenant) -> laravel::Result<Option<f64>> {
    let quota = storage_config::quota_bytes().await?.filter(|quota| *quota > 0);

    Ok(quota.map(|quota| tenant.storage_used_bytes as f64 / quota as f64 * 100.0))
}

fn has_path_routing() -> bool {
    laravel::config().section::<Tenancy>().routing == "path"
}

fn slug_label() -> &'static str {
    if has_path_routing() {
        "Workspace Slug"
    } else {
        "Subdomain"
    }
}

/// The business's part of every address. Real addresses of the platform can't be taken.
fn slug_field() -> Component {
    let config = laravel::config();
    let tenancy = config.section::<Tenancy>();
    let domain = &tenancy.app_domain;
    let (suffix, served) = match has_path_routing() {
        true => ("/app".to_owned(), format!("at \"{domain}/<slug>/app\"")),
        false => (format!(".{domain}"), format!("on a subdomain like \"acme.{domain}\"")),
    };

    TextInput::make("slug")
        .label(slug_label())
        .required()
        .max_length(63)
        .alpha_dash()
        .unique(Unique::default())
        .rules(none_of(tenancy.reserved_slugs()))
        .suffix(suffix)
        .helper_text(format!("This is the address in every URL for this tenant — it will be served {served}. Changing it later would break every saved link, so pick it carefully."))
        .dehydrate_state_using(|cx: Cx| cx.state().text().to_lowercase())
}

/// `taSettingsSection()`.
fn archived_invoices_section() -> Component {
    let is_enabled = |cx: Cx| cx.get("is_ta_enabled").truthy();
    let days = [
        ("sunday", "Sunday"),
        ("monday", "Monday"),
        ("tuesday", "Tuesday"),
        ("wednesday", "Wednesday"),
        ("thursday", "Thursday"),
        ("friday", "Friday"),
        ("saturday", "Saturday"),
    ];
    let mut fields = vec![
        Toggle::make("is_ta_enabled")
            .label("Archived invoices enabled")
            .default(false)
            .live()
            .helper_text("When enabled, archived invoice features become available for this tenant."),
        Placeholder::make("thresholds_header")
            .label("Daily Sales Thresholds")
            .content("Set the maximum sales amount for each day. Sales exceeding this threshold will be automatically added to Archived Invoices.")
            .visible_when(is_enabled),
    ];
    fields.extend(days.map(|(day, label)| {
        TextInput::make(format!("ta_daily_thresholds.{day}"))
            .label(label)
            .numeric()
            .prefix("Rs.")
            .default(0)
            .visible_when(is_enabled)
            .helper_text("Sales above this amount will be added to Archived Invoices")
    }));

    Section::make("Archived Invoices")
        .description("Archived invoice settings for this tenant.")
        .schema(fields)
        .columns(2)
}
