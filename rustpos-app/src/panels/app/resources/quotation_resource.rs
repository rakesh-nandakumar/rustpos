//! `App\Filament\Resources\QuotationResource` and its pages: prices promised to a customer, typed
//! into a keyboard editor, confirmed and then sent to the till.

use admin::prelude::*;
use laravel::db::Builder;
use laravel::model::Relation;
use laravel::validation::InvalidInput;

use crate::models::Branch;
use crate::models::catalog::{MainCategory, Product, SubCategory};
use crate::models::customers::Customer;
use crate::models::sales::{HeldSale, Quotation, QuotationItem};
use crate::panels::app::support::{currency_symbol, filters, selects, tenant_url};
use crate::services::quotation_service;
use crate::services::sale_catalogue::{self, Document};
use crate::support::{clock, exceptions, php};
use crate::tenancy::scope::Without;

pub struct QuotationResource;

const INVOICED: &str = "invoiced";

#[async_trait]
impl Resource for QuotationResource {
    fn config(&self) -> Config {
        Config {
            model: Quotation::PHP_CLASS,
            slug: "quotations",
            label: "quotation",
            plural_label: "quotations",
            module: "isms_quotations",
            record_title: Some("quotation_number"),
            navigation: Some(Navigation {
                label: "Quotations",
                icon: "heroicon-o-document-duplicate",
                group: Some("Sales"),
                sort: 15,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListQuotations),
            route("create", "/create", &CreateQuotation),
            route("view", "/{record}", &ViewQuotation),
            route("edit", "/{record}/edit", &EditQuotation),
        ]
    }

    async fn can_edit(&self, record: &Record) -> laravel::Result<bool> {
        Ok(record.get("status").text() != INVOICED && self.module_allows("edit").await?)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            Hidden::make("revision"),
            Section::make("Quotation")
                .schema([
                    selects::relation_select("customer_id", "customer", "business_name")
                        .relationship_query(|_: Cx, query: Builder<Customer>| async move {
                            Ok(query.filter(Customer::is_active.eq(true)))
                        })
                        .label("Customer")
                        .placeholder("Walk-in customer")
                        .helper_text("Optional. Leave empty to quote a walk-in customer."),
                    selects::branch_select("branch_id", "branch")
                        .relationship_query(|_: Cx, query: Builder<Branch>| async move {
                            Ok(query.filter(Branch::is_active.eq(true)))
                        })
                        .label("Branch")
                        .live()
                        .helper_text("Choose the branch first. Existing quoted prices stay as entered if you change it."),
                    DateTimePicker::make("expires_at")
                        .label("Valid until")
                        .seconds_when(false)
                        .nullable()
                        .helper_text("Leave empty for no expiry. It cannot be sent to the POS after this date and time."),
                    Textarea::make("note")
                        .label("Notes / terms")
                        .max_length(2000)
                        .column_span_full(),
                ])
                .columns(3),
            Section::make("Products")
                .description("Scan a barcode or search by name, SKU or barcode to add a product; scanning one already on the quotation adds one more. Out-of-stock products can be quoted: the POS sale takes their stock negative. Prices exclude VAT. Saving changes to a confirmed quotation requires it to be confirmed again.")
                // The editor view owns the rows; `quotation_service::save` validates them.
                .schema([Repeater::make("items")
                    .view("filament.forms.quotation-items-editor")
                    .view_data(|_: Cx| async {
                        Ok(json!({
                            "unlisted_enabled": quotation_service::unlisted_enabled().await?,
                            "units": sale_catalogue::unit_labels().await?,
                            "currency": currency_symbol().await?,
                        }))
                    })
                    .hidden_label()
                    .schema([
                        Hidden::make("id"),
                        Hidden::make("is_unlisted").default(false),
                        Hidden::make("product_id"),
                        Hidden::make("product_name"),
                        Hidden::make("unit_id"),
                        Hidden::make("quantity").default(1),
                        Hidden::make("unit_price"),
                    ])
                    .default_items(0)
                    .min_items(1)
                    .max_items(200)
                    .reorderable_when(false)
                    .validation_messages(json!({ "min": "Add at least one product to the quotation." }))
                    .column_span_full()]),
        ]))
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(infolist()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .default_sort_desc("id")
            .search_placeholder("Search or scan quotation barcode…")
            .columns([
                TextColumn::make("quotation_number")
                    .label("Quotation")
                    .searchable()
                    .sortable(),
                TextColumn::make("customer.business_name")
                    .label("Customer")
                    .placeholder("Walk-in customer")
                    .searchable(),
                TextColumn::make("branch.name").label("Branch"),
                TextColumn::make("status")
                    .badge()
                    .format_state_using(|cx: Cx| status_label(&cx.state().text()))
                    .color(|cx: Cx| status_color(&cx.state().text())),
                TextColumn::make("net_total")
                    .label("Total")
                    .format_state_using(|cx: Cx| async move { money(cx.state().float()).await })
                    .sortable(),
                TextColumn::make("expires_at")
                    .label("Valid until")
                    .date_time()
                    .placeholder("No expiry")
                    .color(|cx: Cx| match cx.record::<Quotation>().is_expired() {
                        true => json!("danger"),
                        false => Value::Null,
                    }),
                TextColumn::make("creator.name").label("Created by").toggleable(),
                TextColumn::make("invoice.invoice_number").label("Invoice").toggleable(),
            ])
            .filters(table_filters())
            .record_actions([
                ViewAction::make(),
                EditAction::make(),
                confirm_action(),
                send_to_pos_action(),
            ]))
    }
}

fn table_filters() -> Vec<Filter> {
    vec![
        filters::text::<Quotation>(
            "quotation_number",
            "Quotation #",
            &["quotation_number"],
            Some("Quotation number"),
        ),
        filters::date::<Quotation>("created_at", "Date"),
        SelectFilter::make("status").options(pairs(Quotation::STATUSES.iter().copied())),
        SelectFilter::make("main_category")
            .label("Main category")
            .options(|_: Cx| async {
                let categories = MainCategory::scoped()
                    .await?
                    .order_by(MainCategory::name.asc())
                    .get()
                    .await?;

                Ok(pairs(
                    categories.into_iter().map(|category| (category.id, category.name)),
                ))
            })
            .query(|cx: Cx, query: Builder<Quotation>| async move {
                match cx.data().at("value").id() {
                    Some(id) => of_products(query, Product::main_category_id.eq(id)).await,
                    None => Ok(query),
                }
            }),
        SelectFilter::make("sub_category")
            .label("Subcategory")
            .options(|_: Cx| async {
                let categories = SubCategory::scoped()
                    .await?
                    .order_by(SubCategory::name.asc())
                    .get()
                    .await?;

                Ok(pairs(
                    categories.into_iter().map(|category| (category.id, category.name)),
                ))
            })
            .query(|cx: Cx, query: Builder<Quotation>| async move {
                match cx.data().at("value").id() {
                    Some(id) => of_products(query, Product::sub_category_id.eq(id)).await,
                    None => Ok(query),
                }
            }),
        filters::customer("customer_id", "customer"),
        filters::branch("branch_id", "branch"),
        filters::user("created_by", "creator", "Created by"),
        filters::toggle("expired", "Past its expiry date", |query: Builder<Quotation>| {
            query
                .filter(Quotation::expires_at.is_not_null())
                .filter(Quotation::expires_at.lt(clock::today().at(0, 0, 0, 0)))
        }),
    ]
}

/// `whereHas('items.product', ..)`: a line's product counts even once deleted.
async fn of_products(query: Builder<Quotation>, wanted: laravel::db::Condition) -> laravel::Result<Builder<Quotation>> {
    let deleted_too = Without {
        soft_deletes: true,
        ..Without::default()
    };
    let product = Product::visible_without(deleted_too).await? & wanted;
    let item = QuotationItem::visible().await? & QuotationItem::product.exists_where(product);

    Ok(query.filter(Quotation::items.exists_where(item)))
}

fn status_label(status: &str) -> String {
    Quotation::STATUSES
        .iter()
        .find(|(value, _)| *value == status)
        .map_or_else(|| status.to_owned(), |(_, label)| (*label).to_owned())
}

fn status_color(status: &str) -> &'static str {
    match status {
        "confirmed" => "success",
        Quotation::STATUS_SENT_TO_POS => "warning",
        INVOICED => "info",
        _ => "gray",
    }
}

async fn money(amount: f64) -> laravel::Result<String> {
    Ok(format!(
        "{} {}",
        currency_symbol().await?,
        php::number_format(amount, 2)
    ))
}

fn money_entry(name: &str) -> Component {
    TextEntry::make(name).format_state_using(|cx: Cx| async move { money(cx.state().float()).await })
}

fn infolist() -> Schema {
    Schema::components([
        Section::make("Quotation")
            .schema([
                TextEntry::make("quotation_number").label("Quotation"),
                TextEntry::make("status")
                    .badge()
                    .format_state_using(|cx: Cx| status_label(&cx.state().text()))
                    .color(|cx: Cx| status_color(&cx.state().text())),
                TextEntry::make("customer.business_name")
                    .label("Customer")
                    .placeholder("Walk-in customer"),
                TextEntry::make("branch.name").label("Branch"),
                TextEntry::make("expires_at")
                    .label("Valid until")
                    .date_time()
                    .placeholder("No expiry"),
                TextEntry::make("expiry_notice")
                    .label("Expiry")
                    .state(|cx: Cx| match cx.record::<Quotation>().is_expired() {
                        true => "Expired — edit the expiry and confirm again before sending it to the POS.",
                        false => "Within validity period",
                    })
                    .color(|cx: Cx| match cx.record::<Quotation>().is_expired() {
                        true => "danger",
                        false => "success",
                    }),
                TextEntry::make("confirmer.name")
                    .label("Confirmed by")
                    .placeholder("Not confirmed"),
                TextEntry::make("heldSale.reference")
                    .label("Held at the POS as")
                    .placeholder("Not sent to the POS")
                    .visible_when(|cx: Cx| cx.record::<Quotation>().status == Quotation::STATUS_SENT_TO_POS),
                TextEntry::make("invoice.invoice_number")
                    .label("Invoice")
                    .placeholder("Not invoiced"),
            ])
            .columns(3),
        Section::make("Products").schema([RepeatableEntry::make("items")
            .hidden_label()
            .schema([
                TextEntry::make("product_name")
                    .label("Item")
                    .format_state_using(|cx: Cx| {
                        let name = cx.state().text();
                        match cx.record::<QuotationItem>().is_unlisted {
                            true => format!("{name} (unlisted)"),
                            false => name,
                        }
                    }),
                TextEntry::make("quantity").numeric().decimal_places(4),
                money_entry("unit_price").label("Quoted unit price"),
                money_entry("vat_amount").label("VAT"),
                money_entry("line_total").label("Total excl. VAT"),
            ])
            .columns(5)]),
        Section::make("Totals & terms")
            .schema([
                money_entry("subtotal").label("Subtotal excl. VAT"),
                money_entry("vat_total").label("VAT"),
                money_entry("net_total").label("Total"),
                TextEntry::make("note")
                    .label("Notes / terms")
                    .placeholder("—")
                    .column_span_full(),
            ])
            .columns(3),
    ])
}

/// `confirmAction()`.
fn confirm_action() -> Action {
    Action::make("confirmQuotation")
        .label("Confirm quotation")
        .icon("heroicon-o-check-circle")
        .visible_when(|cx: Cx| async move {
            Ok(cx.record::<Quotation>().status == "draft" && QuotationResource.module_allows("confirm").await?)
        })
        .requires_confirmation()
        .modal_heading("Are you sure you want to confirm this quotation?")
        .modal_description(
            "Review the products, prices and expiry first. Changes after confirmation require another approval.",
        )
        .schema(
            [Hidden::make("revision").default(|cx: Cx| async move { Ok(json!(cx.record::<Quotation>().revision)) })],
        )
        .action(|cx: Cx| async move {
            let id = cx.record::<Quotation>().id;
            let revision = cx.data().at("revision").int();
            if let Err(error) = quotation_service::confirm(id, true, revision).await {
                return Err(show_failure(&cx, error));
            }
            Notification::make().title("Quotation confirmed").success().send(&cx);

            Ok(())
        })
}

/// A quotation is completed at the till, never invoiced from here: this parks it at its branch as a
/// held sale and, for someone who can use the POS, opens the POS with it in the cart.
fn send_to_pos_action() -> Action {
    Action::make("sendToPos")
        .label(|cx: Cx| match cx.record::<Quotation>().status == Quotation::STATUS_SENT_TO_POS {
            true => "Send to POS again",
            false => "Send to POS",
        })
        .icon("heroicon-o-shopping-cart")
        .visible_when(|cx: Cx| async move {
            let status = cx.record::<Quotation>().status.clone();

            Ok(["confirmed", Quotation::STATUS_SENT_TO_POS].contains(&status.as_str())
                && QuotationResource.module_allows("invoice").await?)
        })
        .requires_confirmation()
        .modal_heading("Send this quotation to the POS?")
        .modal_description("It waits at the branch's till as a held sale at the quoted prices. The cashier can review or change the items, then completes it as a normal POS sale. Stock may go negative. Nothing is invoiced until that sale is completed.")
        .modal_submit_action_label("Send to POS")
        .schema(send_to_pos_form)
        .action(|cx: Cx| async move { send_to_pos(&cx).await })
}

async fn send_to_pos_form(cx: Cx) -> laravel::Result<Vec<Component>> {
    let quotation = cx.record::<Quotation>();
    let warnings = quotation_service::cost_warnings(&quotation).await?;
    let revision = quotation.revision;
    let resend = quotation.status == Quotation::STATUS_SENT_TO_POS;
    let expired = quotation.is_expired();
    let warned = !warnings.is_empty();

    Ok(vec![
        Hidden::make("revision").default(revision),
        TextEntry::make("quote_total")
            .label("Quotation total")
            .state(money(php::float(quotation.net_total.clone())).await?),
        TextEntry::make("resend_notice")
            .label("Already sent")
            .state("The held sale still waiting at the till is replaced by this one.")
            .visible_when(resend),
        TextEntry::make("expiry_warning")
            .label("Quotation expired")
            .state("Edit the expiry and confirm the quotation again. It cannot be sent to the POS until then.")
            .color("danger")
            .visible_when(expired),
        TextEntry::make("cost_warnings")
            .label("Review before selling")
            .state(warnings.join("\n"))
            .color("warning")
            .visible_when(warned),
        Checkbox::make("approve_cost_warnings")
            .label("I have reviewed these warnings and approve selling at the quoted prices, including any loss or negative stock.")
            .accepted()
            .required()
            .visible_when(warned),
    ])
}

async fn send_to_pos(cx: &Cx) -> laravel::Result<()> {
    let record = cx.record::<Quotation>();
    let revision = cx.data().at("revision").int();
    let approved = cx.data().at("approve_cost_warnings").truthy();
    let quotation = match quotation_service::send_to_pos(record.id, revision, approved).await {
        Ok(quotation) => quotation,
        Err(error) => return Err(show_failure(cx, error)),
    };
    let held_id = quotation
        .held_sale_id
        .ok_or_else(|| exceptions::logic("a sent quotation without its held sale"))?;
    let held = HeldSale::with_trashed()
        .await?
        .filter(HeldSale::id.eq(held_id))
        .first()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let branch = Branch::with_trashed()
        .await?
        .filter(Branch::id.eq(record.branch_id))
        .first()
        .await?;
    Notification::make()
        .title("Quotation sent to the POS")
        .success()
        .body(format!(
            "It is waiting in Held sales at {} as {}.",
            branch.map(|branch| branch.name).unwrap_or_default(),
            held.reference
        ))
        .send(cx);
    if allows("pos.access").await? {
        let pos = admin::panel::page_url("pos").await?;
        cx.redirect(
            format!("{pos}?resume_held={held_id}&branch_id={}", quotation.branch_id),
            false,
        );
    }

    Ok(())
}

/// `showValidationFailure()`: the messages also as a notification that stays.
fn show_failure(cx: &Cx, error: laravel::Error) -> laravel::Error {
    if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
        let messages: Vec<String> = invalid
            .errors()
            .values()
            .flatten()
            .map(|message| escape(message))
            .collect();
        Notification::make()
            .title("Quotation needs attention")
            .danger()
            .body(messages.join(" "))
            .persistent()
            .send(cx);
    }

    error
}

/// PHP's `e()`.
fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;")
}

/// `saveQuotation()`: its messages go next to the form's fields.
async fn save(cx: &Cx, data: &Value, id: Option<u64>) -> laravel::Result<Option<Record>> {
    let error = match quotation_service::save(data, id).await {
        Ok(quotation) => return Ok(Some(Record::new(quotation))),
        Err(error) => show_failure(cx, error),
    };
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return Err(error);
    };

    Err(invalid
        .errors()
        .iter()
        .fold(InvalidInput::new(), |all, (field, messages)| {
            messages
                .iter()
                .fold(all, |all, message| all.with(format!("data.{field}"), message.clone()))
        })
        .into())
}

fn print_actions() -> Vec<Action> {
    [("a5", "Print A5"), ("thermal80", "Print 80 mm")]
        .into_iter()
        .map(|(paper, label)| {
            Action::make(format!("print_{paper}"))
                .label(label)
                .icon("heroicon-o-printer")
                .visible_when(|_: Cx| async { QuotationResource.module_allows("print").await })
                .url(move |cx: Cx| async move {
                    let id = cx.record::<Quotation>().id;

                    tenant_url(&format!("quotations/{id}/print?paper={paper}")).await
                })
                .open_url_in_new_tab()
        })
        .collect()
}

/// What the line editor asks the server while someone types.
async fn editor_call(cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
    let argument = |index: usize| arguments.get(index).unwrap_or(&Value::Null);
    match method {
        "quotationCatalogue" => {
            let catalogue = sale_catalogue::catalogue(Document::Quotation).await?;
            cx.answer(serde_json::to_value(catalogue)?);
        }
        "quotationProducts" => {
            let ids: Vec<u64> = admin::value::entries(argument(0))
                .into_iter()
                .filter_map(|(_, id)| id.id())
                .collect();
            let details = sale_catalogue::product_details(Document::Quotation, &ids, argument(1).id()).await?;
            cx.answer(serde_json::to_value(details)?);
        }
        "quotationScan" => cx.answer(sale_catalogue::scan(Document::Quotation, &argument(0).text()).await?),
        _ => return Err(laravel::abort(404)),
    }

    Ok(())
}

// The pages.

struct ListQuotations;

#[async_trait]
impl Page for ListQuotations {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&QuotationResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

struct CreateQuotation;

#[async_trait]
impl Page for CreateQuotation {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&QuotationResource)
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        editor_call(cx, method, arguments).await
    }

    async fn handle_record_creation(&self, cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        save(cx, data, None).await
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        QuotationResource.url("view", cx.any_record().as_ref()).await.map(Some)
    }
}

struct EditQuotation;

#[async_trait]
impl Page for EditQuotation {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&QuotationResource)
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        editor_call(cx, method, arguments).await
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![ViewAction::make()])
    }

    async fn mutate_form_data_before_fill(&self, cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        let items = QuotationItem::scoped()
            .await?
            .filter(QuotationItem::quotation_id.eq(cx.record::<Quotation>().id))
            .order_by(QuotationItem::id.asc())
            .get()
            .await?;
        data["items"] = items
            .into_iter()
            .map(|item| {
                json!({
                    "id": item.id,
                    "is_unlisted": item.is_unlisted,
                    "product_id": item.product_id,
                    "product_name": item.product_name,
                    "unit_id": item.unit_id,
                    "quantity": php::float(item.quantity),
                    "unit_price": php::float(item.unit_price),
                })
            })
            .collect();

        Ok(data)
    }

    async fn handle_record_update(&self, cx: &Cx, record: &Record, data: &Value) -> laravel::Result<Option<Record>> {
        save(cx, data, record.get("id").id()).await
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        QuotationResource.url("view", cx.any_record().as_ref()).await.map(Some)
    }
}

struct ViewQuotation;

#[async_trait]
impl Page for ViewQuotation {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&QuotationResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        let mut actions = vec![EditAction::make(), confirm_action(), send_to_pos_action()];
        actions.extend(print_actions());

        Ok(actions)
    }
}
