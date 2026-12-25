//! `App\Filament\Resources\TransactionResource` and its pages. `PaymentService` owns every status
//! change and every figure it writes.

mod form;
mod view;

use admin::prelude::*;
use laravel::db::col;
use laravel::model::Relation;

use crate::models::User;
use crate::models::lookups::{PaymentMethod, Status};
use crate::models::sales::{Invoice, Transaction, TransactionClaim};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, document_number, filters, statuses, till_filter};
use crate::services::payment_service;
use crate::support::{clock, exceptions};
use crate::tenancy::context;
use crate::tenancy::soft_deletes::SoftDeletes;

pub struct TransactionResource;

#[async_trait]
impl Resource for TransactionResource {
    fn config(&self) -> Config {
        Config {
            model: Transaction::PHP_CLASS,
            slug: "transactions",
            label: "transaction",
            plural_label: "transactions",
            module: "isms_transactions",
            record_title: Some("transaction_number"),
            navigation: Some(Navigation {
                label: "Transactions",
                icon: "heroicon-o-banknotes",
                group: Some("Sales"),
                sort: 30,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListTransactions),
            route("create", "/create", &CreateTransaction),
            route("view", "/{record}", &ViewTransaction),
            route("edit", "/{record}/edit", &EditTransaction),
        ]
    }

    async fn can_view(&self, record: &Record) -> laravel::Result<bool> {
        Ok(self.module_allows("view").await? && owns_or_view_all(record).await?)
    }

    async fn can_edit(&self, record: &Record) -> laravel::Result<bool> {
        Ok(self.module_allows("approve").await? && owns_or_view_all(record).await?)
    }

    async fn can_delete(&self, record: &Record) -> laravel::Result<bool> {
        Ok(self.module_allows("delete").await? && owns_or_view_all(record).await?)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(form::create())
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&TransactionResource, &cx).await })
            .empty_state_heading("No transactions yet")
            .empty_state_description("Payments taken at the till will appear here.")
            .description(table_info_box("Every payment recorded at the till or in this screen, with its method, amount, status and linked invoices. Cash and card payments are Approved straight away; cheques and bank transfers stay Pending until you mark them Received, Reject a bounced cheque, or Revert a decision. Search by transaction number, customer or method, filter by status or recorded by, sort by any column, and use the row actions to approve, reject, revert, edit or delete a payment.")?)
            // The deleted ones too, and only one's own without `view_all`.
            .query(|_| async {
                let mut payments = Transaction::with_trashed().await?;
                if !can_view_all().await? {
                    payments = payments.filter(Transaction::created_by.eq(context::current().user_id()));
                }

                Ok(payments.into())
            })
            .columns([
                document_number("transaction_number")
                    .label("Transaction #")
                    .searchable()
                    .sortable(),
                TextColumn::make("taken_on").label("Date").date_time().sortable(),
                TextColumn::make("customer.business_name")
                    .label("Customer")
                    .searchable()
                    .placeholder("—"),
                TextColumn::make("method.name").label("Method").searchable().placeholder("—"),
                TextColumn::make("amount").money(|_: Cx| currency_code()).sortable(),
                TextColumn::make("status.name")
                    .label("Status")
                    .badge()
                    .color(|cx: Cx| async move { status_color(&cx).await }),
                TextColumn::make("reference").placeholder("—").toggleable(),
                TextColumn::make("cheque_number")
                    .label("Cheque #")
                    .placeholder("—")
                    .toggled_hidden_by_default(),
                TextColumn::make("creator.name")
                    .label("Recorded by")
                    .placeholder("—")
                    .visible_when(|_: Cx| can_view_all()),
                TextColumn::make("deleted_at")
                    .label("Deleted")
                    .date_time()
                    .placeholder("—")
                    .toggled_hidden_by_default(),
            ])
            .default_sort_desc("taken_on")
            .filters(table_filters())
            .header_actions(export_buttons())
            .record_actions(lifecycle_actions()))
    }
}

async fn can_view_all() -> laravel::Result<bool> {
    allows("isms_transactions.view_all").await
}

async fn owns_or_view_all(record: &Record) -> laravel::Result<bool> {
    Ok(can_view_all().await? || record.get("created_by").id() == context::current().user_id())
}

async fn status_code(payment: &Transaction) -> laravel::Result<String> {
    let status = Status::scoped().await?.find(payment.status_id).await?;

    Ok(status.map(|status| status.code).unwrap_or_default())
}

async fn status_color(cx: &Cx) -> laravel::Result<String> {
    let code = status_code(&cx.record::<Transaction>()).await?;

    statuses::color_of(Status::CTX_TRANSACTION, &code).await
}

async fn method_code(method_id: u64) -> laravel::Result<Option<String>> {
    let method = PaymentMethod::scoped().await?.find(method_id).await?;

    Ok(method.map(|method| method.code))
}

fn table_filters() -> Vec<Filter> {
    vec![
        SelectFilter::make("status")
            .label("Status")
            .options(|_: Cx| statuses::options(Status::CTX_TRANSACTION))
            .placeholder("All")
            .query(|cx: Cx, query: Builder<Transaction>| async move {
                let Some(code) = cx.data().at("value").filled_text() else {
                    return Ok(query);
                };
                let is_it = Status::code.eq(code) & Status::visible().await?;

                Ok(query.filter(Transaction::status.exists_where(is_it)))
            }),
        SelectFilter::make("rep")
            .label("Recorded by")
            .visible_when(|_: Cx| can_view_all())
            .options(|_: Cx| recorders())
            .placeholder("All")
            .query(|cx: Cx, query: Builder<Transaction>| async move {
                Ok(match cx.data().at("value").id() {
                    Some(user) => query.filter(Transaction::created_by.eq(user)),
                    None => query,
                })
            }),
        till_filter::make(|query: Builder<Transaction>, till| till_filter::payments(query, till)),
        SelectFilter::make("payment_method_id")
            .label("Payment method")
            .relationship("paymentMethod", "name")
            .searchable()
            .preload(),
        SelectFilter::make("customer_id")
            .label("Customer")
            .relationship("customer", "business_name")
            .searchable()
            .preload(),
        SelectFilter::make("branch_id")
            .label("Branch")
            .relationship("branch", "name")
            .searchable()
            .preload(),
        Filter::make("taken_on")
            .label("Date")
            .schema([
                DatePicker::make("from").label("From").inline_label_when(false),
                DatePicker::make("to").label("To").inline_label_when(false),
            ])
            .columns(2)
            .query(|cx: Cx, query: Builder<Transaction>| async move {
                filters::days(query, "taken_on", cx.data().at("from"), cx.data().at("to"))
            }),
    ]
}

/// Whoever has recorded a payment that the viewer's scopes show.
async fn recorders() -> laravel::Result<Value> {
    let recorded = Transaction::scoped()
        .await?
        .filter(Transaction::created_by.is_not_null())
        .select_column(Transaction::created_by);
    let users = User::scoped()
        .await?
        .filter(User::id.is_in(recorded))
        .order_by(User::name.asc())
        .get()
        .await?;

    Ok(pairs(users.into_iter().map(|user| (user.id, user.name))))
}

/// The buttons that the page's own script turns into exports of the rows shown.
fn export_buttons() -> Vec<Action> {
    let class = json!({ "class": "native-styled-export-btn" });
    let button = |name: &str, label: &'static str, icon: &'static str| {
        Action::make(name)
            .label(label)
            .icon(icon)
            .extra_attributes(class.clone())
    };

    vec![
        button("export_csv", "Export CSV", "heroicon-o-document"),
        button("export_json", "Export JSON", "heroicon-o-code-bracket"),
        button("export_pdf", "Export PDF", "heroicon-o-arrow-down-tray"),
        button("print", "Print", "heroicon-o-printer").extra_attributes(json!({
            "class": "native-styled-export-btn",
            "onclick": "window.print()",
        })),
    ]
}

/// `! $record->trashed()` and `Perm::can('isms_transactions', $action)`.
async fn may(cx: &Cx, action: &str) -> laravel::Result<bool> {
    let live = cx.record::<Transaction>().deleted_at.is_none();

    Ok(live && allows(&format!("isms_transactions.{action}")).await?)
}

async fn clears_later(payment: &Transaction) -> laravel::Result<bool> {
    let code = method_code(payment.payment_method_id).await?;

    Ok(matches!(
        code.as_deref(),
        Some(PaymentMethod::CHEQUE | PaymentMethod::BANK_TRANSFER)
    ))
}

async fn has_status(cx: &Cx, codes: &[&str]) -> laravel::Result<bool> {
    let code = status_code(&cx.record::<Transaction>()).await?;

    Ok(codes.contains(&code.as_str()))
}

fn view_action() -> Action {
    Action::make("view")
        .url(|cx: Cx| async move { TransactionResource.url("view", cx.any_record().as_ref()).await })
        .visible_when(|cx: Cx| async move {
            let Some(record) = cx.any_record() else {
                return Ok(false);
            };

            Ok(record.get("deleted_at").blank() && TransactionResource.can_view(&record).await?)
        })
}

fn edit_action() -> Action {
    EditAction::make().visible_when(|cx: Cx| async move {
        let Some(record) = cx.any_record() else {
            return Ok(false);
        };

        Ok(record.get("deleted_at").blank() && TransactionResource.can_edit(&record).await?)
    })
}

/// Received, Reject, Revert and Delete, offered by the state the payment is in.
fn status_actions() -> Vec<Action> {
    vec![
        Action::make("approve")
            .label("Received")
            .color("success")
            .icon("heroicon-o-check-badge")
            .requires_confirmation()
            .modal_description("Confirm this payment has cleared. It will be added to the linked invoice(s) paid amount.")
            .visible_when(|cx: Cx| async move {
                Ok(may(&cx, "approve").await? && has_status(&cx, &[Status::PENDING]).await?)
            })
            .action(|cx: Cx| async move {
                let mut payment = (*cx.record::<Transaction>()).clone();
                let outcome = payment_service::approve_transaction(&mut payment).await;

                said(&cx, outcome, "Transaction approved.")
            }),
        Action::make("reject")
            .label("Reject")
            .color("danger")
            .icon("heroicon-o-x-circle")
            .requires_confirmation()
            .schema([TextInput::make("reason").label("Reason").max_length(255)])
            .modal_description("Mark this payment as rejected (e.g. cheque bounced). It will NOT count towards any invoice paid amount.")
            .visible_when(|cx: Cx| async move {
                let states = [Status::PENDING, Status::APPROVED, Status::UTILIZED];

                Ok(may(&cx, "reject").await? && has_status(&cx, &states).await?)
            })
            .action(|cx: Cx| async move {
                let mut payment = (*cx.record::<Transaction>()).clone();
                let reason = cx.data().at("reason").filled_text();
                let outcome = payment_service::reject_transaction(&mut payment, reason.as_deref()).await;

                said(&cx, outcome, "Transaction rejected.")
            }),
        Action::make("revert")
            .label("Revert to pending")
            .icon("heroicon-o-arrow-path")
            .color("gray")
            .requires_confirmation()
            .modal_description("Move this transaction back to pending. Its amount is removed from the linked invoice(s) paid amounts until confirmed again.")
            .visible_when(|cx: Cx| async move {
                let states = [Status::APPROVED, Status::UTILIZED, Status::REJECTED];

                Ok(may(&cx, "approve").await?
                    && clears_later(&cx.record::<Transaction>()).await?
                    && has_status(&cx, &states).await?)
            })
            .action(|cx: Cx| async move {
                let mut payment = (*cx.record::<Transaction>()).clone();
                let outcome = payment_service::revert_transaction_to_pending(&mut payment).await;

                said(&cx, outcome, "Transaction moved back to pending.")
            }),
        DeleteAction::make()
            .visible_when(|cx: Cx| async move {
                let Some(record) = cx.any_record() else {
                    return Ok(false);
                };

                Ok(record.get("deleted_at").blank() && TransactionResource.can_delete(&record).await?)
            })
            .action(destroy),
    ]
}

fn lifecycle_actions() -> Vec<Action> {
    let mut actions = vec![view_action(), edit_action()];
    actions.extend(status_actions());

    actions
}

/// `try { .. } catch (RuntimeException $e)`: what was done, or why it wasn't.
fn said(cx: &Cx, outcome: laravel::Result<()>, done: &str) -> laravel::Result<()> {
    match outcome {
        Ok(()) => Notification::make().title(done).success().send(cx),
        Err(error) if exceptions::is(&error, "RuntimeException") => {
            Notification::make().title(error.to_string()).danger().send(cx);
        }
        Err(error) => return Err(error),
    }

    Ok(())
}

/// `destroy()`: a soft delete, then every claimed invoice adds up again without the payment.
async fn destroy(cx: Cx) -> laravel::Result<()> {
    let mut payment = (*cx.record::<Transaction>()).clone();
    let claims = TransactionClaim::scoped()
        .await?
        .filter(TransactionClaim::transaction_id.eq(payment.id))
        .order_by(col("id").asc())
        .get()
        .await?;
    let mut invoices = Vec::new();
    for claim in &claims {
        invoices.push(Invoice::scoped().await?.find(claim.invoice_id).await?);
    }

    payment.trash().await?;

    for mut invoice in invoices.into_iter().flatten() {
        payment_service::recompute_invoice_payment(&mut invoice).await?;
    }
    Notification::make()
        .title("Transaction deleted and invoice balances updated.")
        .success()
        .send(&cx);

    Ok(())
}

struct ListTransactions;

#[async_trait]
impl Page for ListTransactions {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TransactionResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }

    async fn call(&self, cx: &Cx, method: &str, _arguments: &[Value]) -> laravel::Result<()> {
        match method {
            "exportCsv" => export_csv(cx).await,
            _ => Err(laravel::abort(404)),
        }
    }
}

/// `exportCsv()`: the newest thousand of one's own, or of everyone's with `view_all`.
async fn export_csv(cx: &Cx) -> laravel::Result<()> {
    if !allows("isms_transactions.export").await? {
        return Err(laravel::abort(403));
    }
    let mut payments = Transaction::with_trashed().await?;
    if !can_view_all().await? {
        payments = payments.filter(Transaction::created_by.eq(context::current().user_id()));
    }
    let payments = payments
        .order_by(Transaction::taken_on.desc())
        .limit(1000)
        .get()
        .await?;

    let headings = [
        "Transaction #",
        "Date",
        "Customer",
        "Method",
        "Amount",
        "Status",
        "Reference",
        "Recorded By",
    ];
    let mut csv = view::csv_line(&headings.map(str::to_owned));
    for payment in &payments {
        let [customer, method, status, creator] = view::names(payment).await?;
        csv.push_str(&view::csv_line(&[
            payment.transaction_number.clone(),
            payment
                .taken_on
                .or(payment.created_at)
                .map(clock::format)
                .unwrap_or_default(),
            customer,
            method,
            payment.amount.to_string(),
            status,
            payment.reference.clone().unwrap_or_default(),
            creator,
        ]));
    }

    cx.download_file("transactions.csv", "text/csv; charset=UTF-8", csv.into_bytes())
        .await
}

struct CreateTransaction;

#[async_trait]
impl Page for CreateTransaction {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TransactionResource)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        form::store(data).await.map(|payment| Some(Record::new(payment)))
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        view_url(cx).await
    }
}

async fn view_url(cx: &Cx) -> laravel::Result<Option<String>> {
    TransactionResource
        .url("view", cx.any_record().as_ref())
        .await
        .map(Some)
}

struct EditTransaction;

#[async_trait]
impl Page for EditTransaction {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TransactionResource)
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(form::edit()))
    }

    async fn mutate_form_data_before_save(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        // Only a card payment names a card machine.
        if !form::is_card(&data["payment_method_id"]).await? {
            data["card_machine_id"] = Value::Null;
        }

        Ok(data)
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        view_url(cx).await
    }
}

struct ViewTransaction;

#[async_trait]
impl Page for ViewTransaction {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TransactionResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        let mut actions = vec![edit_action()];
        actions.extend(status_actions());

        Ok(actions)
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(view::infolist()))
    }
}
