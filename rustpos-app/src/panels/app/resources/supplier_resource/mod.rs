//! `App\Filament\Resources\SupplierResource` and its pages.

mod overview;
mod products;
mod view;

use admin::prelude::*;
use laravel::db::Condition;

use crate::models::lookups::Status;
use crate::models::purchasing::Supplier;
use crate::panels::app::concerns::{standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, filters, selects, statuses};
use crate::services::{ai_brand, audit_log, supplier_service};
use crate::tenancy::context;

use overview::SupplierOverview;
use products::ProductsRelationManager;
use view::ViewSupplier;

pub struct SupplierResource;

const PHONE_HELP: &str = "International format with country code.";

#[async_trait]
impl Resource for SupplierResource {
    fn config(&self) -> Config {
        Config {
            model: Supplier::PHP_CLASS,
            slug: "suppliers",
            label: "supplier",
            plural_label: "suppliers",
            module: "isms_suppliers",
            record_title: None,
            navigation: Some(Navigation {
                label: "Suppliers",
                icon: "heroicon-o-truck",
                group: Some("Master Data"),
                sort: 60,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListSuppliers),
            route("create", "/create", &CreateSupplier),
            route("view", "/{record}", &ViewSupplier),
            route("edit", "/{record}/edit", &EditSupplier),
        ]
    }

    fn relations(&self) -> Vec<&'static dyn RelationManager> {
        vec![&ProductsRelationManager]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            details_section(),
            contacts_section(),
            addresses_section(),
            bank_accounts_section(),
        ])
        .columns(1))
    }

    async fn infolist(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        view::infolist(cx).await.map(Some)
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .with(["status"])
            .record_url(|cx: Cx| async move { SupplierResource.url("view", cx.any_record().as_ref()).await })
            .empty_state_heading("No suppliers yet")
            .empty_state_description("Suppliers added to the catalog will appear here.")
            .description(table_info_box("Suppliers you buy from, with what you currently owe each one and their status. Search by code, name, business name or city, filter by status — active, inactive or blacklisted — or by supplier category, and sort by outstanding balance. Click a row to view details. Use the row actions to blacklist a supplier (stops new purchases while keeping their history), reinstate them, or delete and restore.")?)
            .columns([
                TextColumn::make("code").label("Code").placeholder("—").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("business_name").placeholder("—").searchable(),
                TextColumn::make("category").label("Category").placeholder("—").sortable().toggleable(),
                TextColumn::make("city").placeholder("—").searchable().sortable().toggleable(),
                TextColumn::make("phone").placeholder("—"),
                TextColumn::make("fax").label("Fax / other number").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("paymentTerms.name").label("Payment Terms").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("opening_balance")
                    .money(|_: Cx| currency_code())
                    .sortable()
                    .toggled_hidden_by_default(),
                TextColumn::make("outstanding_balance").money(|_: Cx| currency_code()).sortable(),
                TextColumn::make("status.name").badge().color(|cx: Cx| {
                    statuses::color_or_gray(cx.related::<Status>("status").and_then(|status| status.color.clone()).as_deref())
                }),
                TextColumn::make("deleter.name").label("Deleted by").placeholder("—").toggled_hidden_by_default(),
                TextColumn::make("deleted_at").label("Deleted at").date_time().placeholder("—").toggled_hidden_by_default(),
            ])
            .filters([
                SelectFilter::make("status_id").label("Status").options(|_: Cx| async {
                    let statuses = statuses::for_context(Status::CTX_SUPPLIER).await?;

                    Ok(pairs(statuses.into_iter().map(|status| (status.id, status.name))))
                }),
                SelectFilter::make("category")
                    .label("Supplier Category")
                    .options(|_: Cx| async {
                        Ok(pairs(categories().await?.into_iter().map(|name| (name.clone(), name))))
                    })
                    .searchable(),
                // PHP's `query()` compares the filter's data, a list, with these words, so no choice
                // ever filters.
                SelectFilter::make("outstanding_balance")
                    .label("Outstanding Balance")
                    .options(pairs([
                        ("has_balance", "With Outstanding Balance"),
                        ("no_balance", "No Outstanding Balance"),
                    ]))
                    .query(|_: Cx, query: Builder<Supplier>| async move { Ok(query) }),
                TrashedFilter::make(),
                SelectFilter::make("payment_terms_id")
                    .label("Payment terms")
                    .relationship("paymentTerms", "name")
                    .searchable()
                    .preload(),
                filters::text::<Supplier>("city", "City", &["city"], None),
            ])
            .record_actions([
                ViewAction::make(),
                EditAction::make(),
                blacklist_action(),
                unblacklist_action(),
                // Deleting a supplier with GRN/PO history is allowed: those documents keep showing it.
                DeleteAction::make().after(|cx: Cx| async move { audited(&cx, "supplier.deleted").await }),
                RestoreAction::make().after(|cx: Cx| async move { audited(&cx, "supplier.restored").await }),
            ]))
    }
}

/// The supplier categories in use.
async fn categories() -> laravel::Result<Vec<String>> {
    let suppliers = Supplier::scoped().await?.filter(Supplier::category.is_not_null());
    let names: Vec<Option<String>> = suppliers
        .distinct()
        .order_by(Supplier::category.asc())
        .pluck(Supplier::category)
        .await?;

    Ok(names.into_iter().flatten().collect())
}

async fn audited(cx: &Cx, action: &str) -> laravel::Result<()> {
    let supplier = cx.record::<Supplier>();
    audit_log::record(action, &*supplier, json!({ "name": supplier.name })).await?;

    Ok(())
}

fn blacklist_action() -> Action {
    Action::make("blacklist")
        .visible_when(|cx: Cx| async move {
            let supplier = cx.record::<Supplier>();

            Ok(!supplier.is_blacklisted && supplier.deleted_at.is_none() && allows("isms_suppliers.blacklist").await?)
        })
        .requires_confirmation()
        .schema([Textarea::make("reason").required().max_length(500)])
        .action(|cx: Cx| async move {
            let mut supplier = (*cx.record::<Supplier>()).clone();
            supplier_service::blacklist(&mut supplier, &cx.data().at("reason").text()).await?;
            Notification::make().title("Supplier blacklisted.").success().send(&cx);

            Ok(())
        })
}

fn unblacklist_action() -> Action {
    Action::make("unblacklist")
        .visible_when(|cx: Cx| async move {
            let supplier = cx.record::<Supplier>();

            Ok(supplier.is_blacklisted && supplier.deleted_at.is_none() && allows("isms_suppliers.blacklist").await?)
        })
        .requires_confirmation()
        .action(|cx: Cx| async move {
            let mut supplier = (*cx.record::<Supplier>()).clone();
            supplier_service::unblacklist(&mut supplier).await?;
            Notification::make().title("Supplier reinstated.").success().send(&cx);

            Ok(())
        })
}

async fn of_the_tenant(_cx: Cx) -> laravel::Result<Condition> {
    Ok(laravel::db::col("tenant_id").eq(context::current().tenant_id()))
}

fn details_section() -> Component {
    let is_custom = |cx: Cx| cx.get("cheque_maturity_period") == "custom";

    Section::make(())
        .description("The suppliers you buy from — who they are, how you pay them, and the credit limit that caps what you owe each one at any time.")
        .columns(2)
        .schema([
            TextInput::make("name").required().max_length(150).column_span_full(),
            TextInput::make("code")
                .label("Supplier Code")
                .max_length(30)
                .placeholder("Next free code, e.g. SUP0012")
                .unique(Unique::default().column("code").filter(of_the_tenant))
                .helper_text("Identifies this supplier on returns, reports and labels. Leave blank to give it the next free code."),
            TextInput::make("business_name")
                .max_length(200)
                .helper_text("The name the supplier trades under, if it differs from the name above."),
            TextInput::make("category")
                .label("Supplier Category")
                .max_length(100)
                .datalist(|_: Cx| categories())
                .helper_text("Your own grouping of suppliers, e.g. Stationery, Cosmetics or Cash. Pick one already in use or type a new one."),
            TextInput::make("city").max_length(100).helper_text("The town or city the supplier is in."),
            TextInput::make("registration_number")
                .max_length(80)
                .helper_text("The supplier's official business registration number — shown on purchase documents."),
            TextInput::make("tax_number")
                .max_length(80)
                .helper_text("The supplier's VAT/tax registration number — shown on purchase documents."),
            phone_field(),
            TextInput::make("fax")
                .label("Fax / other number")
                .max_length(30)
                .helper_text("A second number for the supplier, such as a fax or office line."),
            TextInput::make("email").email().max_length(150),
            TextInput::make("website").url_input().max_length(200),
            selects::relation_select("payment_terms_id", "paymentTerms", "name")
                .label("Payment Terms")
                .helper_text("The agreed payment window (credit days) with this supplier — e.g. Cash on Delivery, Net 7 or Net 30 days."),
            Select::make("cheque_maturity_period")
                .label("Default cheque maturity")
                .options(pairs([
                    ("one_week", "1 week"),
                    ("one_month", "1 month"),
                    ("two_months", "2 months"),
                    ("six_months", "6 months"),
                    ("one_year", "1 year"),
                    ("custom", "Custom period"),
                ]))
                .live()
                .after_state_updated(|cx: Cx| async move {
                    if cx.state() == "custom" {
                        let unit = cx.get("cheque_maturity_custom_unit");
                        cx.set("cheque_maturity_custom_unit", if unit.truthy() { unit } else { "weeks".into() });

                        return Ok(());
                    }
                    cx.set("cheque_maturity_custom_value", Value::Null);
                    cx.set("cheque_maturity_custom_unit", Value::Null);

                    Ok(())
                })
                .helper_text("Used to prefill the maturity date when recording a cheque payment. Leave blank to enter each date manually."),
            TextInput::make("cheque_maturity_custom_value")
                .label("Custom period")
                .numeric()
                .integer()
                .min_value(1)
                .max_value(365)
                .visible_when(is_custom)
                .required_when(is_custom)
                .dehydrated()
                .helper_text("Enter how many units after the cheque issue date."),
            Select::make("cheque_maturity_custom_unit")
                .label("Custom period unit")
                .options(pairs([("days", "Days"), ("weeks", "Weeks"), ("months", "Months"), ("years", "Years")]))
                .visible_when(is_custom)
                .required_when(is_custom)
                .dehydrated(),
            TextInput::make("credit_limit")
                .numeric()
                .min_value(0)
                .max_value(99_999_999.99)
                .prefix("Rs.")
                .default(0)
                .helper_text("The most you are prepared to owe this supplier at one time. A purchase that would take the outstanding balance over this amount is blocked. Leave 0 for no limit."),
            TextInput::make("opening_balance")
                .numeric()
                .min_value(0)
                .max_value(99_999_999.99)
                .prefix("Rs.")
                .default(0)
                .helper_text("The initial balance. This creates a ledger entry on creation.")
                .column_span(1),
            Select::make("opening_balance_type")
                .options(pairs([("credit", "Credit"), ("debit", "Debit")]))
                .default("debit")
                .helper_text("Credit = supplier owes you. Debit = you owe supplier.")
                .column_span(1),
            TextInput::make("lead_time_days")
                .label("Lead time")
                .numeric()
                .min_value(0)
                .max_value(365)
                .suffix("days")
                .helper_text(format!("How long this supplier usually takes to deliver. {} orders far enough ahead to cover it. Leave blank to use the workspace default.", ai_brand::NAME)),
            Textarea::make("notes").max_length(1000).column_span_full(),
        ])
}

fn phone_field() -> Component {
    TextInput::make("phone")
        .tel()
        .max_length(30)
        .placeholder("e.g. +94 77 123 4567")
        .helper_text(PHONE_HELP)
}

fn contacts_section() -> Component {
    Section::make("Contacts")
        .description("People at this supplier you can reach — used for purchase orders, follow-ups and payments.")
        .schema([Repeater::make("contacts")
            .relationship("contacts", None)
            .schema([
                TextInput::make("name").required().max_length(100),
                TextInput::make("designation").max_length(100),
                phone_field(),
                TextInput::make("email").email().max_length(150),
                Toggle::make("is_primary")
                    .helper_text("On: this is the main contact used for orders and messages to the supplier."),
            ])
            .columns(2)
            .default_items(0)
            .add_action_label("Add contact")
            .column_span_full()])
}

fn addresses_section() -> Component {
    Section::make("Addresses")
        .description("The supplier's addresses — billing, warehouse, head office and so on.")
        .schema([Repeater::make("addresses")
            .relationship("addresses", None)
            .schema([
                selects::relation_select("address_type_id", "addressType", "name")
                    .label("Type")
                    .required(),
                TextInput::make("street_line1")
                    .label("Address line 1")
                    .required()
                    .max_length(200),
                TextInput::make("street_line2").label("Address line 2").max_length(200),
                selects::relation_select("city_id", "city", "name").label("City"),
                Toggle::make("is_primary")
                    .helper_text("On: this is the supplier's main address, used on purchase documents."),
            ])
            .columns(2)
            .default_items(0)
            .add_action_label("Add address")
            .column_span_full()])
}

fn bank_accounts_section() -> Component {
    Section::make("Bank Accounts")
        .description("Where payments to this supplier go — used when settling purchase invoices.")
        .schema([Repeater::make("bankAccounts")
            .relationship("bankAccounts", None)
            .schema([
                TextInput::make("bank_name").required().max_length(100),
                TextInput::make("branch_name").max_length(100),
                TextInput::make("account_number").required().max_length(50),
                TextInput::make("account_holder").required().max_length(150),
                Toggle::make("is_primary")
                    .helper_text("On: this is the account payments to this supplier are made to."),
            ])
            .columns(2)
            .default_items(0)
            .add_action_label("Add bank account")
            .column_span_full()])
}

/// Books the opening balance that the form gives, if there is one.
async fn save_opening_balance(cx: &Cx, supplier: &Supplier) -> laravel::Result<()> {
    let amount = cx.property("data.opening_balance").float();
    if amount <= 0.0 {
        return Ok(());
    }
    let kind = cx.property("data.opening_balance_type").filled_text();

    supplier_service::set_opening_balance(supplier, amount, kind.as_deref().unwrap_or("debit")).await
}

struct ListSuppliers;

#[async_trait]
impl Page for ListSuppliers {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }

    async fn header_widgets(&self, _cx: &Cx) -> laravel::Result<Vec<&'static dyn Widget>> {
        Ok(vec![&SupplierOverview])
    }
}

struct CreateSupplier;

#[async_trait]
impl Page for CreateSupplier {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierResource)
    }

    fn max_content_width(&self) -> Option<&'static str> {
        Some("7xl")
    }

    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        data["status_id"] = json!(Status::id_of(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE).await?);

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        audited(cx, "supplier.created").await?;

        save_opening_balance(cx, &cx.record::<Supplier>()).await
    }

    /// On to the edit page, where the supplier's products are added.
    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        let Some(supplier) = cx.any_record() else {
            return Ok(None);
        };

        match SupplierResource.can_edit(&supplier).await? {
            true => SupplierResource.url("edit", Some(&supplier)).await.map(Some),
            false => Ok(None),
        }
    }
}

struct EditSupplier;

#[async_trait]
impl Page for EditSupplier {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierResource)
    }

    fn max_content_width(&self) -> Option<&'static str> {
        Some("7xl")
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        audited(cx, "supplier.updated").await?;

        save_opening_balance(cx, &cx.record::<Supplier>()).await
    }
}
