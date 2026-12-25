//! `App\Filament\Resources\SupplierPaymentResource` and its pages.

mod infolist;
mod overview;

use std::collections::BTreeMap;

use admin::prelude::*;
use laravel::db::col;
use laravel::time::ToSpan;
use views::php::escape;

use crate::models::lookups::PaymentMethod;
use crate::models::purchasing::{Supplier, SupplierPayment};
use crate::panels::app::concerns::{standard_export_actions, standard_table_defaults, table_info_box};
use crate::panels::app::exports::SupplierPaymentExporter;
use crate::panels::app::support::{currency_code, currency_symbol, filters};
use crate::services::storage::tenant_storage;
use crate::services::supplier_payment_service::{self, Upload as Attachment, Uploads};
use crate::support::json::values;
use crate::support::{clock, php};
use crate::tenancy::context;

use overview::SupplierPaymentOverview;

pub struct SupplierPaymentResource;

const EVIDENCE_TYPES: [&str; 4] = ["application/pdf", "image/jpeg", "image/png", "image/webp"];

#[async_trait]
impl Resource for SupplierPaymentResource {
    fn config(&self) -> Config {
        Config {
            model: SupplierPayment::PHP_CLASS,
            slug: "supplier-payments",
            label: "supply payment",
            plural_label: "Supply Payments",
            module: SupplierPayment::MODULE,
            record_title: Some("payment_number"),
            navigation: Some(Navigation {
                label: "Supply Payments",
                icon: "heroicon-o-banknotes",
                group: Some("Purchasing"),
                sort: 30,
                ..Navigation::default()
            }),
            exporter: Some(&SupplierPaymentExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ManageSupplierPayments),
            route("create", "/create", &CreateSupplierPayment),
        ]
    }

    /// Every action needs `access` besides its own right.
    async fn module_allows(&self, action: &str) -> laravel::Result<bool> {
        let module = SupplierPayment::MODULE;

        Ok(allows(&format!("{module}.access")).await? && allows(&format!("{module}.{action}")).await?)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            record_section(),
            cheque_section(),
            custom_section(),
            evidence_section(),
        ]))
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(infolist::infolist()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let currency = |_: Cx| currency_code();

        Ok(standard_table_defaults(Table::new())
            .with(["supplier", "paymentMethod", "branch"])
            .description(table_info_box("References for outgoing supplier payments. Pending cheques are commitments; only Paid / cleared records are settled. Use the filters to review maturity dates and payment history.")?)
            .columns([
                TextColumn::make("payment_number").label("Payment no.").searchable().sortable(),
                TextColumn::make("supplier.name").label("Supplier").searchable().sortable(),
                TextColumn::make("payment_date").label("Payment date").date().sortable(),
                TextColumn::make("amount")
                    .money(currency)
                    .sortable()
                    .summarize([Sum::make().money(currency).label("Filtered amount")]),
                TextColumn::make("paymentMethod.name").label("Method"),
                TextColumn::make("status")
                    .badge()
                    .format_state_using(|cx: Cx| status_label(&cx.state().text()))
                    .color(|cx: Cx| match cx.state().text().as_str() {
                        "paid" => "success",
                        "pending" => "warning",
                        "bounced" => "danger",
                        _ => "gray",
                    }),
                TextColumn::make("cheque_number").searchable().placeholder("-"),
                TextColumn::make("cheque_date")
                    .label("Maturity")
                    .date()
                    .sortable()
                    .color(|cx: Cx| {
                        let payment = cx.record::<SupplierPayment>();
                        let is_due = payment.status == "pending"
                            && payment.cheque_date.is_some_and(|date| date <= clock::today());

                        if is_due { "danger" } else { "gray" }
                    }),
                TextColumn::make("reference").searchable().toggleable(),
                TextColumn::make("invoice_reference").searchable().toggled_hidden_by_default(),
                TextColumn::make("branch.name").toggleable(),
                TextColumn::make("settled_date").date().toggled_hidden_by_default(),
            ])
            .filters([
                SelectFilter::make("supplier_id")
                    .label("Supplier")
                    .options(|_: Cx| async {
                        let suppliers = Supplier::with_trashed().await?.order_by(Supplier::name.asc()).get().await?;

                        Ok(pairs(suppliers.into_iter().map(|row| (row.id, row.name))))
                    })
                    .searchable(),
                SelectFilter::make("status").options(pairs(SupplierPayment::STATUSES.iter().copied())),
                SelectFilter::make("payment_method_id").label("Payment method").options(|_: Cx| async {
                    let methods = PaymentMethod::scoped().await?.order_by(PaymentMethod::sort_order.asc()).get().await?;

                    Ok(pairs(methods.into_iter().map(|row| (row.id, row.name))))
                }),
                SelectFilter::make("branch_id").label("Branch").options(branch_options),
                Filter::make("payment_date")
                    .schema([DatePicker::make("from"), DatePicker::make("to")])
                    .query(|cx: Cx, query: Builder<SupplierPayment>| async move {
                        filters::whole_days(&cx, query, "payment_date")
                    }),
                Filter::make("maturity")
                    .label("Cheque maturity")
                    .schema([DatePicker::make("from"), DatePicker::make("to")])
                    .query(|cx: Cx, query: Builder<SupplierPayment>| async move {
                        filters::whole_days(&cx, query, "cheque_date")
                    }),
                Filter::make("due_cheques")
                    .label("Pending cheques due / overdue")
                    .query(|_: Cx, query: Builder<SupplierPayment>| async move {
                        Ok(query
                            .filter(col("status").eq("pending"))
                            .filter(col("cheque_date").le(clock::today().to_string())))
                    }),
                Filter::make("upcoming_cheques")
                    .label("Pending cheques due in next 7 days")
                    .query(|_: Cx, query: Builder<SupplierPayment>| async move {
                        let today = clock::today();
                        let week = today.checked_add(7.days())?;

                        Ok(query
                            .filter(col("status").eq("pending"))
                            .filter(col("cheque_date").ge(today.to_string()))
                            .filter(col("cheque_date").le(week.to_string())))
                    }),
            ])
            .header_actions(standard_export_actions(&SupplierPaymentResource))
            .record_actions([
                ViewAction::make().fill_form(|cx: Cx| async move { Ok(serialized(&cx.record::<SupplierPayment>())?) }),
                EditAction::make().using(|cx: Cx| async move {
                    let payment = cx.record::<SupplierPayment>();

                    save(cx.data(), Some(&payment)).await
                }),
                DeleteAction::make()
                    .modal_description("Remove this payment from the register? Its audit history and saved evidence are retained.")
                    .using(|cx: Cx| async move {
                        let payment = cx.record::<SupplierPayment>();
                        supplier_payment_service::delete(&payment).await?;

                        Ok(Some(Record::new((*payment).clone())))
                    }),
            ])
            .default_sort_desc("payment_date")
            .empty_state_heading("No supplier payments recorded")
            .empty_state_description("Record a supplier payment to start your payment history."))
    }
}

/// `attributesToArray()`, which the view modal holds: a day is written as its midnight in UTC.
fn serialized(payment: &SupplierPayment) -> laravel::Result<Value> {
    let mut attributes = serde_json::to_value(payment)?;
    let days = [
        ("payment_date", Some(payment.payment_date)),
        ("settled_date", payment.settled_date),
        ("cheque_date", payment.cheque_date),
    ];
    for (column, day) in days {
        if let Some(day) = day {
            let at = clock::instant(day.at(0, 0, 0, 0));
            attributes[column] = at.strftime("%Y-%m-%d %H:%M:%S").to_string().into();
        }
    }

    Ok(attributes)
}

/// `SupplierPayment::STATUSES[$state]`.
fn status_label(status: &str) -> String {
    let known = SupplierPayment::STATUSES.iter().find(|(code, _)| *code == status);

    known.map_or_else(|| status.to_owned(), |(_, label)| (*label).to_owned())
}

async fn branch_options(_cx: Cx) -> laravel::Result<Value> {
    let branches = context::current().branches().await?;

    Ok(pairs(branches.iter().map(|branch| (branch.id, branch.name.clone()))))
}

async fn selected_method(cx: &Cx) -> laravel::Result<Option<PaymentMethod>> {
    match cx.get("payment_method_id").id() {
        Some(id) => PaymentMethod::scoped().await?.find(id).await,
        None => Ok(None),
    }
}

async fn is_cheque(cx: Cx) -> laravel::Result<bool> {
    Ok(selected_method(&cx)
        .await?
        .is_some_and(|method| method.code == PaymentMethod::CHEQUE || method.requires_cheque_fields))
}

async fn set_default_cheque_date(cx: &Cx) -> laravel::Result<()> {
    if !is_cheque(cx.clone()).await? {
        cx.set("cheque_date", Value::Null);

        return Ok(());
    }
    let supplier = match cx.get("supplier_id").id() {
        Some(id) => Supplier::scoped().await?.find(id).await?,
        None => None,
    };
    let paid_on = cx.get("payment_date").text();
    let paid_on = paid_on.get(..10).and_then(|day| day.parse().ok());
    let matures_on = supplier.and_then(|supplier| supplier.cheque_maturity_date_for(paid_on));
    cx.set(
        "cheque_date",
        matures_on.map_or(Value::Null, |date| date.to_string().into()),
    );

    Ok(())
}

async fn supplier_options(cx: Cx) -> laravel::Result<Value> {
    let kept = cx.find_record::<SupplierPayment>().map(|payment| payment.supplier_id);
    let offered = match kept {
        Some(id) => Supplier::deleted_at.is_null() | Supplier::id.eq(id),
        None => Supplier::deleted_at.is_null().into(),
    };
    let suppliers = Supplier::with_trashed()
        .await?
        .filter(offered)
        .order_by(Supplier::name.asc())
        .get()
        .await?;

    Ok(pairs(suppliers.into_iter().map(|row| (row.id, row.name))))
}

async fn method_options(cx: Cx) -> laravel::Result<Value> {
    let system = PaymentMethod::SYSTEM.iter().map(|code| (*code).to_owned());
    let kept = cx
        .find_record::<SupplierPayment>()
        .map(|payment| payment.payment_method_id);
    let offered = match kept {
        Some(id) => PaymentMethod::is_active.eq(true) | PaymentMethod::id.eq(id),
        None => PaymentMethod::is_active.eq(true).into(),
    };
    let methods = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::code.is_not_in(system))
        .filter(offered)
        .order_by(PaymentMethod::sort_order.asc())
        .get()
        .await?;

    Ok(pairs(methods.into_iter().map(|row| (row.id, row.name))))
}

async fn method_changed(cx: Cx) -> laravel::Result<()> {
    let cleared = [
        "reference",
        "cheque_number",
        "cheque_bank",
        "cheque_branch",
        "cheque_date",
        "status_reason",
    ];
    for field in cleared {
        cx.set(field, Value::Null);
    }
    cx.set("custom_fields", json!([]));
    cx.set("custom_uploads", json!([]));
    let auto_approves = selected_method(&cx).await?.is_some_and(|method| method.auto_approve);
    let pending = is_cheque(cx.clone()).await? || !auto_approves;
    cx.set("status", if pending { "pending" } else { "paid" });
    let settled = if pending { Value::Null } else { cx.get("payment_date") };
    cx.set("settled_date", settled);

    set_default_cheque_date(&cx).await
}

fn is_one_of(cx: &Cx, statuses: &[&str]) -> bool {
    statuses.contains(&cx.get("status").text().as_str())
}

fn record_section() -> Component {
    let paid = |cx: Cx| is_one_of(&cx, &["paid"]);
    let ended = |cx: Cx| is_one_of(&cx, &["bounced", "cancelled"]);

    Section::make("Payment record")
        .description("Keep a reference of payments made to suppliers, including advances and part payments. This register does not move till cash or change supplier ledger balances.")
        .columns(2)
        .column_span_full()
        .schema([
            Select::make("supplier_id")
                .label("Supplier")
                .required()
                .searchable()
                .live()
                .after_state_updated(|cx: Cx| async move { set_default_cheque_date(&cx).await })
                .options(supplier_options),
            Select::make("branch_id")
                .label("Branch")
                .required()
                .options(branch_options)
                .default(|_: Cx| async { context::current().branch_id().await }),
            TextInput::make("amount")
                .required()
                .numeric()
                .min_value(0.01)
                .max_value(9_999_999_999.99)
                .rules("decimal:0,2")
                .prefix(|_: Cx| currency_symbol()),
            DatePicker::make("payment_date")
                .label("Payment / issue date")
                .required()
                .default(|_: Cx| clock::today().to_string())
                .max_date(|_: Cx| format!("{} 00:00:00", clock::today()))
                .live()
                .after_state_updated(|cx: Cx| async move { set_default_cheque_date(&cx).await }),
            Select::make("payment_method_id")
                .label("Payment method")
                .required()
                .searchable()
                .live()
                .options(method_options)
                .after_state_updated(method_changed),
            Select::make("status")
                .required()
                .live()
                .default("pending")
                .options(|cx: Cx| async move {
                    let cheque = is_cheque(cx).await?;
                    let statuses = SupplierPayment::STATUSES.iter().copied();

                    Ok(pairs(statuses.filter(|(code, _)| cheque || *code != "bounced")))
                })
                .after_state_updated(|cx: Cx| async move {
                    let settled = if cx.state() == "paid" {
                        cx.get("payment_date")
                    } else {
                        Value::Null
                    };
                    cx.set("settled_date", settled);

                    Ok(())
                }),
            DatePicker::make("settled_date")
                .label("Paid / clearance date")
                .max_date(|_: Cx| format!("{} 00:00:00", clock::today()))
                .visible_when(paid)
                .required_when(paid)
                .helper_text("For a cheque, enter the actual bank clearance date, on or after its maturity date."),
            TextInput::make("reference")
                .label("Transaction / receipt reference")
                .max_length(200)
                .required_when(|cx: Cx| async move {
                    Ok(selected_method(&cx).await?.is_some_and(|method| method.requires_reference))
                }),
            TextInput::make("invoice_reference")
                .label("Supplier invoice / purchase reference")
                .max_length(200)
                .helper_text("Invoice numbers, GRN or purchase order covered by this payment."),
            TextInput::make("payee").label("Payee / received by").max_length(150),
            TextInput::make("bank_name").label("Paying bank").max_length(100),
            TextInput::make("bank_account")
                .label("Paying account reference")
                .max_length(100)
                .helper_text("Account name or last four digits only. Do not enter full card details."),
            Textarea::make("status_reason")
                .label("Bounce / cancellation reason")
                .max_length(2000)
                .column_span_full()
                .visible_when(ended)
                .required_when(ended),
        ])
}

fn cheque_section() -> Component {
    Section::make("Cheque details")
        .visible_when(is_cheque)
        .description("An issued cheque remains pending until it clears. Use the date on the cheque as its maturity date; record a bounce or stop-payment with a reason.")
        .columns(2)
        .column_span_full()
        .schema([
            TextInput::make("cheque_number").required().max_length(50),
            TextInput::make("cheque_bank").label("Bank drawn on").required().max_length(100),
            TextInput::make("cheque_branch").label("Bank branch").max_length(100),
            DatePicker::make("cheque_date")
                .label("Cheque maturity date")
                .required()
                .helper_text("Prefilled from the supplier’s default maturity period when configured. You can adjust it for this cheque."),
        ])
}

fn custom_section() -> Component {
    Section::make("Payment method details")
        .visible_when(|cx: Cx| async move {
            let method = selected_method(&cx).await?;

            Ok(method.is_some_and(|method| method.fields.is_some_and(|fields| fields.0.filled())))
        })
        .columns(2)
        .column_span_full()
        .schema(custom_components)
}

/// `customFieldComponents()`: the fields that a method of the workspace's own asks for.
async fn custom_components(cx: Cx) -> laravel::Result<Vec<Component>> {
    let Some(method) = selected_method(&cx).await? else {
        return Ok(Vec::new());
    };
    let is_custom = !PaymentMethod::BUILT_IN.contains(&method.code.as_str());
    let definitions = method.fields.as_ref().filter(|_| is_custom);
    let record = cx.find_record::<SupplierPayment>();
    let mut components = Vec::new();
    for field in definitions.and_then(|fields| values(&fields.0)).unwrap_or_default() {
        let key = field["key"].text();
        let kind = field["type"].as_str().unwrap_or("text");
        let name = format!("custom_fields.{key}");
        let component = match kind {
            "dropdown" => {
                let options: Vec<String> = values(&field["options"])
                    .unwrap_or_default()
                    .into_iter()
                    .map(State::text)
                    .collect();

                Select::make(name).options(pairs(options.into_iter().map(|option| (option.clone(), option))))
            }
            "number" => TextInput::make(name).numeric(),
            "file" => evidence_upload(format!("custom_uploads.{key}")),
            _ => TextInput::make(name).max_length(2000),
        };
        let saved = record
            .as_ref()
            .filter(|payment| kind == "file" && payment.payment_method_id == method.id)
            .and_then(|payment| payment.custom_fields.as_ref()?.0.get(&key).cloned())
            .filter(State::truthy);
        let label = field["label"].text();
        components.push(
            component
                .label(label.clone())
                .required_when(field["required"].truthy() && saved.is_none()),
        );
        if let Some(path) = saved {
            let path = path.text();
            components.push(
                Placeholder::make(format!("saved_{key}"))
                    .label(format!("Saved {label}"))
                    .content(move |_: Cx| {
                        let path = path.clone();
                        async move { attachment_link(Some(&path)).await }
                    }),
            );
        }
    }

    Ok(components)
}

fn evidence_upload(name: impl Into<String>) -> Component {
    FileUpload::make(name)
        .store_files_when(false)
        .max_size(10240)
        .accepted_file_types(EVIDENCE_TYPES.to_vec())
}

fn has_attachment(cx: Cx) -> bool {
    cx.find_record::<SupplierPayment>()
        .is_some_and(|payment| json!(payment.attachment_path).filled())
}

fn evidence_section() -> Component {
    Section::make("Evidence and notes")
        .columns(2)
        .column_span_full()
        .schema([
            evidence_upload("attachment_upload").label("Receipt / bank advice / cheque copy"),
            Placeholder::make("current_attachment")
                .label("Saved evidence")
                .visible_when(has_attachment)
                .content(|cx: Cx| async move {
                    let path = cx
                        .find_record::<SupplierPayment>()
                        .and_then(|payment| payment.attachment_path.clone());

                    attachment_link(path.as_deref()).await
                }),
            Toggle::make("remove_attachment")
                .label("Remove saved evidence")
                .visible_when(has_attachment),
            Textarea::make("notes").max_length(5000).column_span_full(),
        ])
}

async fn attachment_link(path: Option<&str>) -> laravel::Result<Value> {
    let link = match tenant_storage::resolve_url(path, None).await? {
        Some(url) => format!(
            r#"<a href="{}" target="_blank" rel="noopener">Open evidence</a>"#,
            escape(&url)
        ),
        None => "Evidence unavailable".to_owned(),
    };

    Ok(admin::value::html(link))
}

/// The file that a field got: PHP takes the first of a list.
async fn chosen_file(state: &Value) -> laravel::Result<Option<Attachment>> {
    let file = admin::value::entries(state).into_iter().next();
    let file = file.map_or_else(|| state.clone(), |(_, file)| file);
    let Some(upload) = Upload::from_state(&file).await? else {
        return Ok(None);
    };

    Ok(Some(Attachment {
        bytes: upload.bytes().await?,
        mime: upload.mime,
    }))
}

/// `app(SupplierPaymentService::class)->save(..)`, with the form's files.
async fn save(data: &Value, payment: Option<&SupplierPayment>) -> laravel::Result<Option<Record>> {
    let mut custom = BTreeMap::new();
    for (key, state) in admin::value::entries(&data["custom_uploads"]) {
        if let Some(file) = chosen_file(&state).await? {
            custom.insert(key, file);
        }
    }
    let uploads = Uploads {
        attachment: chosen_file(&data["attachment_upload"]).await?,
        custom,
    };
    // The files go beside the data; the service refuses a value that is in their place.
    let mut fields = data.clone();
    if uploads.attachment.is_some() {
        fields["attachment_upload"] = Value::Null;
    }
    let saved = supplier_payment_service::save(payment, &fields, &uploads).await?;

    Ok(Some(Record::new(saved)))
}

struct ManageSupplierPayments;

#[async_trait]
impl Page for ManageSupplierPayments {
    fn kind(&self) -> PageKind {
        PageKind::ManageRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierPaymentResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            CreateAction::make()
                .label("Record supply payment")
                .using(|cx: Cx| async move { save(cx.data(), None).await }),
        ])
    }

    async fn header_widgets(&self, _cx: &Cx) -> laravel::Result<Vec<&'static dyn Widget>> {
        Ok(vec![&SupplierPaymentOverview])
    }
}

struct CreateSupplierPayment;

#[async_trait]
impl Page for CreateSupplierPayment {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&SupplierPaymentResource)
    }

    /// The address can name the supplier and the amount, or the GRNs and what each one is paid.
    /// PHP fills the form with these alone, so every other field starts empty.
    async fn after_fill(&self, cx: &Cx) -> laravel::Result<()> {
        let mut fill = serde_json::Map::new();
        let supplier = cx.param("supplier");
        if supplier.truthy() {
            fill.insert("supplier_id".to_owned(), php::int(&supplier.text()).into());
        }
        let mut amount = cx.param("amount").truthy().then(|| cx.param("amount").float());
        let grns = cx.param("grns");
        if grns.truthy() {
            let total: f64 = grns
                .text()
                .split(',')
                .map(|grn| cx.param(&format!("amount_{grn}")).float())
                .sum();
            if total > 0.0 {
                amount = Some(total);
            }
        }
        if let Some(amount) = amount {
            fill.insert("amount".to_owned(), json!(amount));
        }
        if fill.is_empty() {
            return Ok(());
        }
        let form = SupplierPaymentResource.form(cx).await?.state_path("data");

        form.fill(cx, Some(fill.into())).await
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        save(data, None).await
    }
}
