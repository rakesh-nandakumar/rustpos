//! `App\Filament\Resources\RepairResource` and its pages: sold goods that a customer brings back to
//! be repaired, each noted against the invoice it was sold on.

use admin::prelude::*;
use admin::record::Related;
use laravel::db::Builder;
use laravel::model::Relation;
use laravel::validation::InvalidInput;

use crate::models::User;
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::lookups::Status;
use crate::models::sales::{Invoice, InvoiceItem, Repair};
use crate::panels::app::concerns::{standard_table_defaults, table_info_box};
use crate::panels::app::support::{document_number, filters, selects, statuses, tenant_url};
use crate::services::documents::invoice_code;
use crate::services::product_search;
use crate::services::repair_service::{self, InvoiceSearch};
use crate::services::returns::{invoice_search_range, returnable_sale};
use crate::support::{php, text};
use crate::tenancy::context;

pub struct RepairResource;

const BASIS_INVOICE: &str = "invoice";
const BASIS_CUSTOMER: &str = "customer";
const BASIS_PRODUCT: &str = "product";

const CLEAR_ON_BASIS_JS: &str = r#"
                            for (const field of ["invoice_id", "invoice_item_id", "search_customer_id",
                                "search_invoice_id", "product_id", "product_code", "invoice_from", "invoice_until", "invoice_code"]) {
                                $set(field, null);
                            }
                        "#;

#[async_trait]
impl Resource for RepairResource {
    fn config(&self) -> Config {
        Config {
            model: Repair::PHP_CLASS,
            slug: "repairs",
            label: "repair",
            plural_label: "repairs",
            module: "isms_repairs",
            record_title: Some("repair_number"),
            navigation: Some(Navigation {
                label: "Repairs",
                icon: "heroicon-o-wrench-screwdriver",
                group: Some("Sales"),
                sort: 45,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListRepairs),
            route("create", "/create", &CreateRepair),
        ]
    }

    async fn can_view(&self, record: &Record) -> laravel::Result<bool> {
        Ok(self.module_allows("view").await? && owns_or_view_all(record).await?)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            Section::make("Find the invoice")
                .schema(find_fields())
                .columns(2)
                .column_span_full(),
            Section::make("Product to repair")
                .schema([Select::make("invoice_item_id")
                    .label("Product from invoice")
                    .placeholder("Select the product being repaired")
                    .options(|cx: Cx| async move { Ok(pairs(invoice_item_options(&cx.get("invoice_id")).await?)) })
                    .option_label_using(|cx: Cx| async move {
                        let chosen = cx.state().id();
                        let options = invoice_item_options(&cx.get("invoice_id")).await?;

                        Ok(options
                            .into_iter()
                            .find(|(id, _)| Some(*id) == chosen)
                            .map(|(_, label)| label))
                    })
                    .searchable()
                    .disabled_when(|cx: Cx| async move { Ok(cx.get("invoice_id").blank()) })
                    .required()
                    .column_span_full()])
                .visible_when(|cx: Cx| async move { Ok(cx.get("invoice_id").filled()) })
                .visible_js("Boolean($get(\"invoice_id\"))")
                .column_span_full(),
            Section::make("Repair details")
                .schema([Textarea::make("repair_note")
                    .label("Reported issue / repair details")
                    .rows(4)
                    .max_length(2000)
                    .column_span_full()])
                .visible_when(|cx: Cx| async move { Ok(cx.get("invoice_id").filled()) })
                .visible_js("Boolean($get(\"invoice_id\"))")
                .column_span_full(),
        ]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(Value::Null)
            .empty_state_heading("No repairs yet")
            .empty_state_description("Repair jobs recorded by your team will appear here.")
            .description(table_info_box("Repair notes are linked to the original sales invoice and product. Print a note when an item is received, then mark the job completed when the repair is finished. Repairs do not process returns, refunds, or stock movements.")?)
            .with(["customer", "branch", "status"])
            .modify_query_using(|_: Cx, query: Builder<Repair>| async move {
                if allows("isms_repairs.view_all").await? {
                    return Ok(query);
                }

                Ok(query.filter(Repair::created_by.eq(context::current().user_id())))
            })
            .columns(columns())
            .default_sort_desc("created_at")
            .filters(table_filters())
            .record_actions([
                Action::make("print")
                    .label("Print Repair Note")
                    .icon("heroicon-o-printer")
                    .url(|cx: Cx| async move {
                        match cx.any_record() {
                            Some(record) => tenant_url(&format!("repairs/{}/print", record.get("id").int()))
                                .await
                                .map(Some),
                            None => Ok(None),
                        }
                    })
                    .open_url_in_new_tab()
                    .visible_when(|cx: Cx| async move {
                        Ok(match cx.any_record() {
                            Some(record) => can_print(&record).await?,
                            None => false,
                        })
                    }),
                Action::make("complete")
                    .label("Mark completed")
                    .icon("heroicon-o-check-circle")
                    .color("success")
                    .requires_confirmation()
                    .modal_heading("Mark this repair as completed?")
                    .visible_when(|cx: Cx| async move {
                        Ok(match cx.any_record() {
                            Some(record) => can_complete(&record).await?,
                            None => false,
                        })
                    })
                    .action(|cx: Cx| async move {
                        let repair = cx.record::<Repair>();
                        if !can_complete(&Record::new(repair.as_ref().clone())).await? {
                            return Err(laravel::abort(403));
                        }

                        repair_service::complete(repair.id).await?;
                        Notification::make()
                            .title("Repair marked as completed.")
                            .success()
                            .send(&cx);

                        Ok(())
                    }),
            ]))
    }
}

/// `ownsOrViewAll()`.
async fn owns_or_view_all(record: &Record) -> laravel::Result<bool> {
    Ok(allows("isms_repairs.view_all").await? || record.get("created_by").id() == context::current().user_id())
}

async fn can_print(record: &Record) -> laravel::Result<bool> {
    Ok(RepairResource.can_view(record).await? && allows("isms_repairs.print").await?)
}

async fn can_complete(record: &Record) -> laravel::Result<bool> {
    if !RepairResource.can_view(record).await? || !allows("isms_repairs.complete").await? {
        return Ok(false);
    }
    let pending = Status::id_of(Status::CTX_REPAIR, Status::REPAIR_PENDING).await?;

    Ok(pending.is_some() && record.get("status_id").id() == pending)
}

fn columns() -> Vec<Column> {
    vec![
        document_number("repair_number")
            .label("Repair #")
            .searchable()
            .sortable(),
        TextColumn::make("invoice_number").label("Invoice #").searchable(),
        TextColumn::make("product_name").label("Product").searchable(),
        TextColumn::make("customer.business_name")
            .label("Customer")
            .placeholder("Walk-in")
            .searchable(),
        TextColumn::make("branch.name").label("Branch").placeholder("—"),
        TextColumn::make("status.name")
            .label("Status")
            .badge()
            .color(|cx: Cx| async move {
                let code = match cx.any_record().and_then(|record| record.related("status").cloned()) {
                    Some(Related::One(Some(status))) => status.get("code").text(),
                    _ => String::new(),
                };

                statuses::color_of(Status::CTX_REPAIR, &code).await
            }),
        TextColumn::make("received_at").date_time().sortable(),
        TextColumn::make("completed_at")
            .label("Completed")
            .date_time()
            .placeholder("—")
            .toggleable(),
    ]
}

fn table_filters() -> Vec<Filter> {
    vec![
        filters::text::<Repair>("repair_number", "Repair #", &["repair_number"], Some("Repair number")),
        filters::date::<Repair>("received_at", "Received"),
        SelectFilter::make("status")
            .options(|_: Cx| statuses::options(Status::CTX_REPAIR))
            .query(|cx: Cx, query: Builder<Repair>| async move {
                let Some(code) = cx.data().at("value").filled_text() else {
                    return Ok(query);
                };
                let status = Status::code.eq(code) & Status::visible().await?;

                Ok(query.filter(Repair::status.exists_where(status)))
            }),
        SelectFilter::make("branch_id")
            .label("Branch")
            .relationship("branch", "name")
            .searchable()
            .preload(),
        SelectFilter::make("created_by")
            .label("Received by")
            .visible_when(|_: Cx| allows("isms_repairs.view_all"))
            .options(|_: Cx| receivers())
            .query(|cx: Cx, query: Builder<Repair>| async move {
                Ok(match cx.data().at("value").id() {
                    Some(user_id) => query.filter(Repair::created_by.eq(user_id)),
                    None => query,
                })
            }),
        filters::customer("customer_id", "customer"),
        filters::toggle("not_completed", "Not completed yet", |query: Builder<Repair>| {
            query.filter(Repair::completed_at.is_null())
        }),
    ]
}

/// Those who have taken a repair in, by name.
async fn receivers() -> laravel::Result<Value> {
    let ids = Repair::scoped()
        .await?
        .filter(Repair::created_by.is_not_null())
        .select_column(Repair::created_by);
    let users = User::scoped()
        .await?
        .filter(User::id.is_in(ids))
        .order_by(User::name.asc())
        .get()
        .await?;

    Ok(pairs(users.into_iter().map(|user| (user.id, user.name))))
}

// The form.

fn basis_is(cx: &Cx, basis: &str) -> bool {
    cx.get("repair_basis").text() == basis
}

/// `$get('repair_basis') ?? 'invoice'`.
fn basis(cx: &Cx) -> String {
    let basis = cx.get("repair_basis");
    match basis.is_null() {
        true => BASIS_INVOICE.to_owned(),
        false => basis.text(),
    }
}

fn find_fields() -> Vec<Component> {
    vec![
        ToggleButtons::make("repair_basis")
            .label("Find by")
            .options(pairs([
                (BASIS_INVOICE, "Invoice number"),
                (BASIS_PRODUCT, "Product and date"),
                (BASIS_CUSTOMER, "Customer"),
            ]))
            .icons(json!({
                "invoice": "heroicon-o-document-text",
                "product": "heroicon-o-magnifying-glass",
                "customer": "heroicon-o-user",
            }))
            .inline()
            .default(BASIS_INVOICE)
            .required()
            .live()
            .after_state_updated_js(CLEAR_ON_BASIS_JS)
            .column_span_full(),
        TextInput::make("invoice_code")
            .label("Scan or enter invoice number")
            .placeholder("Invoice number or receipt reference")
            .max_length(255)
            .dehydrated_when(false)
            .visible_when(|cx: Cx| async move { Ok(basis(&cx) == BASIS_INVOICE) })
            .visible_js("$get(\"repair_basis\") === \"invoice\"")
            .extra_input_attributes(json!({
                "data-scan-ignore": true,
                "x-on:keydown.enter.prevent": "$wire.findInvoice()",
            }))
            .suffix_action(
                Action::make("findInvoice")
                    .label("Find")
                    .button()
                    .icon("heroicon-o-magnifying-glass")
                    .action(|cx: Cx| async move { find_invoice(&cx).await }),
            )
            .column_span_full(),
        Placeholder::make("selected_invoice")
            .label("Selected invoice")
            .content(selected_invoice)
            .visible_when(|cx: Cx| async move { Ok(basis(&cx) == BASIS_INVOICE && cx.get("invoice_id").filled()) })
            .visible_js("$get(\"repair_basis\") === \"invoice\" && Boolean($get(\"invoice_id\"))")
            .column_span_full(),
        selects::record_picker::<Customer>("search_customer_id", "business_name")
            .search_results_using(|cx: Cx| async move {
                let search = cx.state().text();
                let columns = ["business_name", "phone"];
                let query = Customer::scoped().await?;

                product_search::options_for(query, &search, "business_name", &columns, "id", 50)
                    .await
                    .map(pairs)
            })
            .label("Customer")
            .placeholder("Search by name or phone")
            .visible_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_CUSTOMER)) })
            .visible_js("$get(\"repair_basis\") === \"customer\"")
            .required_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_CUSTOMER)) })
            .live()
            .after_state_updated(|cx: Cx| async move {
                clear_invoice(&cx);
                Ok(())
            })
            .column_span_full(),
        TextInput::make("product_code")
            .label("Scan product QR code or barcode")
            .placeholder("Scan or enter a product code")
            .max_length(255)
            .dehydrated_when(false)
            .visible_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_PRODUCT)) })
            .visible_js("$get(\"repair_basis\") === \"product\"")
            .extra_input_attributes(json!({
                "data-scan-ignore": true,
                "x-on:keydown.enter.prevent": "$wire.findProduct()",
            }))
            .suffix_action(
                Action::make("findProduct")
                    .label("Find product")
                    .button()
                    .icon("heroicon-o-qr-code")
                    .action(|cx: Cx| async move { find_product(&cx).await }),
            )
            .column_span_full(),
        selects::record_picker_over::<Product, _, _>("product_id", "name", |_: Cx| product_query())
            .search_results_using(|cx: Cx| async move {
                let search = cx.state().text();
                if let Some(product) = returnable_sale::product_by_code(&search).await?
                    && product_query()
                        .await?
                        .filter(Product::id.eq(product.id))
                        .exists()
                        .await?
                {
                    return Ok(pairs([(product.id, product.name)]));
                }

                product_search::options_for(
                    product_query().await?,
                    &search,
                    "name",
                    &product_search::COLUMNS,
                    "id",
                    product_search::LIMIT,
                )
                .await
                .map(pairs)
            })
            .search_prompt("Search by name, SKU or barcode — or scan…")
            .label("Product")
            .visible_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_PRODUCT)) })
            .placeholder("Search by product name, SKU or barcode")
            .visible_js("$get(\"repair_basis\") === \"product\"")
            .required_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_PRODUCT)) })
            .live()
            .after_state_updated(|cx: Cx| async move {
                clear_invoice(&cx);
                Ok(())
            })
            .column_span_full(),
        DateTimePicker::make("invoice_from")
            .label("Invoice date and time from")
            .seconds_when(false)
            .native_when(false)
            .display_format("d M Y H:i")
            .visible_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_PRODUCT)) })
            .visible_js("$get(\"repair_basis\") === \"product\"")
            .live()
            .after_state_updated(|cx: Cx| async move {
                clear_invoice(&cx);
                Ok(())
            }),
        DateTimePicker::make("invoice_until")
            .label("Invoice date and time until")
            .seconds_when(false)
            .helper_text("Includes the selected minute.")
            .native_when(false)
            .display_format("d M Y H:i")
            .after_or_equal("invoice_from")
            .visible_when(|cx: Cx| async move { Ok(basis_is(&cx, BASIS_PRODUCT)) })
            .visible_js("$get(\"repair_basis\") === \"product\"")
            .live()
            .after_state_updated(|cx: Cx| async move {
                clear_invoice(&cx);
                Ok(())
            }),
        Hidden::make("invoice_id").required(),
        Select::make("search_invoice_id")
            .label("Select invoice")
            .placeholder("Choose a matching invoice")
            .searchable()
            .visible_when(|cx: Cx| async move { Ok(!basis_is(&cx, BASIS_INVOICE)) })
            .visible_js("$get(\"repair_basis\") !== \"invoice\"")
            .dehydrated_when_hidden()
            .required_when(|cx: Cx| async move { Ok(basis(&cx) != BASIS_INVOICE) })
            .disabled_when(|cx: Cx| async move { Ok(!lookup_ready(&cx)) })
            .options(|cx: Cx| async move { Ok(pairs(matching_invoices(&cx, "").await?)) })
            .search_results_using(|cx: Cx| async move {
                let search = cx.state().text();

                Ok(pairs(matching_invoices(&cx, &search).await?))
            })
            .option_label_using(|cx: Cx| async move {
                let found = match cx.state().id() {
                    Some(id) => invoice_query().await?.filter(Invoice::id.eq(id)).first().await?,
                    None => None,
                };

                Ok(found.map(|invoice| invoice.invoice_number))
            })
            .no_options_message("No invoices match these filters.")
            .no_search_results_message("No invoices match these filters.")
            .live()
            .after_state_updated(|cx: Cx| async move {
                let state = cx.state();
                let chosen = state.filled().then(|| state.int());
                cx.set("invoice_id", chosen.map_or(Value::Null, Value::from));
                cx.set("invoice_item_id", Value::Null);

                Ok(())
            })
            .column_span_full(),
    ]
}

/// Whether enough is chosen to look for invoices.
fn lookup_ready(cx: &Cx) -> bool {
    match cx.get("repair_basis").text().as_str() {
        BASIS_CUSTOMER => cx.get("search_customer_id").filled(),
        BASIS_PRODUCT => cx.get("product_id").filled(),
        _ => false,
    }
}

async fn selected_invoice(cx: Cx) -> laravel::Result<String> {
    Ok(match chosen_invoice(&cx.get("invoice_id")).await? {
        Some(invoice) => invoice_label(&invoice).await?,
        None => "Find an invoice to continue.".to_owned(),
    })
}

async fn chosen_invoice(id: &Value) -> laravel::Result<Option<Invoice>> {
    Ok(match id.id() {
        Some(id) => invoice_query().await?.filter(Invoice::id.eq(id)).first().await?,
        None => None,
    })
}

async fn invoice_label(invoice: &Invoice) -> laravel::Result<String> {
    let customer = match invoice.customer_id {
        Some(id) => {
            Customer::with_trashed()
                .await?
                .filter(Customer::id.eq(id))
                .first()
                .await?
        }
        None => None,
    };
    let sold_at = invoice.created_at.map(|at| at.strftime("%d %b %Y %H:%M").to_string());

    Ok(format!(
        "{} | {} | {} | Rs. {}",
        invoice.invoice_number,
        sold_at.unwrap_or_default(),
        customer.map_or_else(|| "Walk-in".to_owned(), |customer| customer.business_name),
        php::number_format(php::float(invoice.net_total.clone()), 2),
    ))
}

/// `matchingInvoiceOptions()`.
async fn matching_invoices(cx: &Cx, search: &str) -> laravel::Result<Vec<(u64, String)>> {
    let basis = basis(cx);
    if basis == BASIS_INVOICE {
        return Ok(match chosen_invoice(&cx.get("invoice_id")).await? {
            Some(invoice) => vec![(invoice.id, invoice_label(&invoice).await?)],
            None => Vec::new(),
        });
    }
    if !lookup_ready(cx) {
        return Ok(Vec::new());
    }

    let by_product = basis == BASIS_PRODUCT;
    let mut query = invoice_query().await?;
    if basis == BASIS_CUSTOMER
        && let Some(customer_id) = cx.get("search_customer_id").id()
    {
        query = query.filter(Invoice::customer_id.eq(customer_id));
    }
    if by_product {
        if let Some(product_id) = cx.get("product_id").id() {
            let items = InvoiceItem::visible().await? & InvoiceItem::product_id.eq(product_id);
            query = query.filter(Invoice::items.exists_where(items));
        }
        if let Some(from) = cx.get("invoice_from").filled_text() {
            query = query.filter(Invoice::created_at.ge(invoice_search_range::from(&from)?));
        }
        if let Some(until) = cx.get("invoice_until").filled_text() {
            query = query.filter(Invoice::created_at.lt(invoice_search_range::until_exclusive(&until)?));
        }
    }

    let search: String = php::trim(search).chars().take(100).collect();
    if !search.is_empty() {
        let found = Invoice::invoice_number.like(format!("%{search}%"))
            | Invoice::invoice_number.is_in(invoice_code::values_for(Some(&search), "invoice_number"))
            | Invoice::offline_reference.is_in(invoice_code::values_for(Some(&search), "offline_reference"))
            | text::eq("invoices.physical_reference", &search)?;
        query = query.filter(found);
    }

    let invoices = query.order_by(Invoice::created_at.desc()).limit(200).get().await?;
    let mut options = Vec::with_capacity(invoices.len());
    for invoice in invoices {
        options.push((invoice.id, invoice_label(&invoice).await?));
    }

    Ok(options)
}

/// The lines of the chosen invoice, when it can still be repaired against.
async fn invoice_item_options(invoice_id: &Value) -> laravel::Result<Vec<(u64, String)>> {
    let Some(invoice) = chosen_invoice(invoice_id).await? else {
        return Ok(Vec::new());
    };
    let items = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .order_by(InvoiceItem::id.asc())
        .limit(200)
        .get()
        .await?;

    Ok(items
        .into_iter()
        .map(|item| (item.id, format!("{} | Qty {:.4}", item.product_name, item.quantity)))
        .collect())
}

/// Invoices that weren't cancelled or voided.
async fn valid_invoice() -> laravel::Result<laravel::db::Condition> {
    let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;

    Ok(Invoice::visible().await? & !Invoice::order_status.exists_where(cancelled))
}

async fn invoice_query() -> laravel::Result<Builder<Invoice>> {
    let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;

    Ok(Invoice::scoped()
        .await?
        .filter(!Invoice::order_status.exists_where(cancelled)))
}

/// Every product that is on a valid invoice, deleted or not.
async fn product_query() -> laravel::Result<Builder<Product>> {
    let sold = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::product_id.is_not_null())
        .filter(InvoiceItem::invoice.exists_where(valid_invoice().await?))
        .select_column(InvoiceItem::product_id);

    Ok(Product::with_trashed().await?.filter(Product::id.is_in(sold)))
}

/// `clearInvoice()`.
fn clear_invoice(cx: &Cx) {
    cx.set("invoice_item_id", Value::Null);
    cx.set("invoice_id", Value::Null);
    cx.set("search_invoice_id", Value::Null);
}

/// `$this->authorizeAccess()` of the create page.
async fn authorize_create() -> laravel::Result<()> {
    match RepairResource.can_create().await? {
        true => Ok(()),
        false => Err(laravel::abort(403)),
    }
}

fn clear_found_invoice(cx: &Cx) {
    for field in ["invoice_item_id", "invoice_id", "search_invoice_id"] {
        cx.set_property(&format!("data.{field}"), Value::Null);
    }
}

async fn find_invoice(cx: &Cx) -> laravel::Result<()> {
    authorize_create().await?;
    cx.clear_errors(None);
    clear_found_invoice(cx);

    let code = cx.property("data.invoice_code").text();
    let found = match returnable_sale::by_code(&code).await? {
        Some(invoice) => chosen_invoice(&invoice.id.into()).await?,
        None => None,
    };
    match found {
        Some(invoice) => cx.set_property("data.invoice_id", invoice.id),
        None => cx.add_error(
            "data.invoice_code",
            "No invoice found. Check the number or use customer or product search.",
        ),
    }

    Ok(())
}

async fn find_product(cx: &Cx) -> laravel::Result<()> {
    authorize_create().await?;
    cx.clear_errors(None);
    clear_found_invoice(cx);
    cx.set_property("data.product_id", Value::Null);

    let code = cx.property("data.product_code").text();
    let found = match returnable_sale::product_by_code(&code).await? {
        Some(product) => {
            let sold = product_query()
                .await?
                .filter(Product::id.eq(product.id))
                .exists()
                .await?;
            sold.then_some(product.id)
        }
        None => None,
    };
    match found {
        Some(product_id) => cx.set_property("data.product_id", product_id),
        None => cx.add_error(
            "data.product_code",
            "No sold product matches this code. Check the code or search by name.",
        ),
    }

    Ok(())
}

// The pages.

struct ListRepairs;

#[async_trait]
impl Page for ListRepairs {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&RepairResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make().label("New repair")])
    }
}

struct CreateRepair;

#[async_trait]
impl Page for CreateRepair {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&RepairResource)
    }

    fn can_create_another(&self) -> bool {
        false
    }

    async fn call(&self, cx: &Cx, method: &str, _arguments: &[Value]) -> laravel::Result<()> {
        match method {
            "findInvoice" => find_invoice(cx).await,
            "findProduct" => find_product(cx).await,
            _ => Err(laravel::abort(404)),
        }
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let basis = data.at("repair_basis").text();
        let chosen = |basis_wanted: &str, field: &str| (basis == basis_wanted).then(|| data.at(field).id()).flatten();
        let date = |field: &str| (basis == BASIS_PRODUCT).then(|| data.at(field).filled_text()).flatten();
        let search = InvoiceSearch {
            customer_id: chosen(BASIS_CUSTOMER, "search_customer_id"),
            product_id: chosen(BASIS_PRODUCT, "product_id"),
            invoice_from: date("invoice_from"),
            invoice_until: date("invoice_until"),
        };
        let note = data.at("repair_note").filled_text();
        let created = repair_service::create_from_invoice(
            data.at("invoice_id").int().try_into().unwrap_or_default(),
            data.at("invoice_item_id").int().try_into().unwrap_or_default(),
            note.as_deref(),
            &search,
        )
        .await;

        match created {
            Ok(repair) => Ok(Some(Record::new(repair))),
            Err(error) => Err(on_data(error)),
        }
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        RepairResource.url("index", None).await.map(Some)
    }
}

/// The messages of a `ValidationException` go next to the form's fields.
fn on_data(error: laravel::Error) -> laravel::Error {
    let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
        return error;
    };

    invalid
        .errors()
        .iter()
        .fold(InvalidInput::new(), |all, (field, messages)| {
            messages
                .iter()
                .fold(all, |all, message| all.with(format!("data.{field}"), message.clone()))
        })
        .into()
}
