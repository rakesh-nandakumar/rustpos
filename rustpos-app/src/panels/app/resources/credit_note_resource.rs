//! `App\Filament\Resources\CreditNoteResource` and its pages. A note only moves through its issue,
//! claim and void actions; it is never edited or deleted. A shop without customers has none.

use admin::prelude::*;
use laravel::db::col;
use laravel::model::Relation;

use crate::models::User;
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::models::returns::{CreditNote, ReturnDoc, ReturnItem};
use crate::panels::app::concerns::{
    standard_export_actions, standard_export_bulk_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::exports::CreditNoteExporter;
use crate::panels::app::support::{currency_code, document_number, filters, selects, statuses, till_filter};
use crate::services::{audit_log, credit_note_service, customer_credit_service, pos_settings};
use crate::support::{clock, exceptions, lazy, php, quantity, reason_options, shared};
use crate::tenancy::context;

pub struct CreditNoteResource;

const CUSTOMER_HELP: &str = "The customer the note is issued to. Only they can spend it against their own invoices.";

#[async_trait]
impl Resource for CreditNoteResource {
    fn config(&self) -> Config {
        Config {
            model: CreditNote::PHP_CLASS,
            slug: "credit-notes",
            label: "credit note",
            plural_label: "credit notes",
            module: "isms_credit_notes",
            record_title: Some("cn_number"),
            navigation: Some(Navigation {
                label: "Credit Notes",
                icon: "heroicon-o-calculator",
                group: Some("Sales"),
                sort: 50,
                ..Navigation::default()
            }),
            exporter: Some(&CreditNoteExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListCreditNotes),
            route("create", "/create", &CreateCreditNote),
            route("view", "/{record}", &ViewCreditNote),
        ]
    }

    async fn can_view_any(&self) -> laravel::Result<bool> {
        Ok(pos_settings::has_customers().await? && self.module_allows("access").await?)
    }

    async fn can_create(&self) -> laravel::Result<bool> {
        Ok(pos_settings::has_customers().await? && self.module_allows("create").await?)
    }

    async fn can_view(&self, record: &Record) -> laravel::Result<bool> {
        Ok(pos_settings::has_customers().await?
            && self.module_allows("view").await?
            && (can_view_all().await? || record.get("created_by").id() == context::current().user_id()))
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
        Ok(Schema::components([Section::make(())
            .description("A credit note is money your business owes a customer — from a return, or given by hand. A Draft note is saved but not yet usable; Issue it to make it available to spend against the customer's invoices.")
            .columns(3)
            .schema([
                selects::relation_select("customer_id", "customer", "business_name")
                    .relationship_query::<Customer, _>(|_: Cx, query: Builder<Customer>| {
                        query.filter(Customer::is_active.eq(true))
                    })
                    .label("Customer")
                    .required()
                    .helper_text(CUSTOMER_HELP),
                TextInput::make("amount")
                    .numeric()
                    .required()
                    .min_value(0.01)
                    .max_value(99_999_999.99)
                    .prefix("Rs.")
                    .helper_text("The face value of the note. As the customer spends it, the note is drawn down — the Remaining column shows what is still usable."),
                Select::make("status_code")
                    .label("Status")
                    .options(|_: Cx| async {
                        let offered = statuses::for_context(Status::CTX_CREDIT_NOTE).await?;
                        let offered = offered
                            .into_iter()
                            .filter(|status| status.code == Status::DRAFT || status.code == Status::ISSUED);

                        Ok(pairs(offered.map(|status| (status.code, status.name))))
                    })
                    .required()
                    .default(Status::DRAFT)
                    .helper_text("Draft: saved but not yet usable. Issued: the customer can spend it. Claimed and Voided are reached through the row actions, never picked by hand."),
                Textarea::make("note").max_length(1000).column_span_full(),
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let money = |_: Cx| currency_code();

        Ok(standard_table_defaults(Table::new())
            .with(["customer", "status", "return", "claimedInvoice", "creator"])
            .record_url(|cx: Cx| async move { standard_record_url(&CreditNoteResource, &cx).await })
            .empty_state_heading("No credit notes yet")
            .empty_state_description("Notes issued to customers will appear here.")
            .description(table_info_box("Every credit note your business has given a customer — from a return or by hand — with its face value, what has already been spent, and what is still usable. Search by credit note number or customer, filter by status or who issued it, sort any column, and export the list to Excel, CSV or PDF. Use the row actions to issue a draft, claim a note against a customer's credit, or void one that should not be used.")?)
            .modify_query_using(|_: Cx, query: Builder<CreditNote>| async move {
                Ok(match can_view_all().await? {
                    true => query,
                    false => query.filter(col("created_by").eq(context::current().user_id())),
                })
            })
            .columns([
                document_number("cn_number").label("CN #").searchable().sortable(),
                TextColumn::make("customer.business_name").label("Customer").searchable().placeholder("—"),
                TextColumn::make("status.name").label("Status").badge().color(status_color),
                TextColumn::make("amount").label("Face value").money(money).sortable(),
                TextColumn::make("applied_amount").label("Applied").money(money).placeholder("—"),
                // A note is drawn down over time, so its face value alone doesn't say what is left.
                TextColumn::make("remaining")
                    .label("Remaining")
                    .money(money)
                    .state(|cx: Cx| cx.record::<CreditNote>().remaining_amount())
                    .color(|cx: Cx| match cx.record::<CreditNote>().is_fully_applied() {
                        true => "gray",
                        false => "success",
                    })
                    .weight("bold"),
                TextColumn::make("return.return_number").label("From return").placeholder("—"),
                TextColumn::make("claimedInvoice.invoice_number").label("Claimed on").placeholder("—"),
                TextColumn::make("creator.name").label("Issued by").placeholder("—").toggleable(),
                TextColumn::make("created_at").date_time().sortable(),
            ])
            .default_sort_desc("created_at")
            .filters([
                filters::date::<CreditNote>("created_at", "Date"),
                SelectFilter::make("status")
                    .options(|_: Cx| statuses::options(Status::CTX_CREDIT_NOTE))
                    .query(|cx: Cx, query: Builder<CreditNote>| async move {
                        let code = cx.data().at("value").clone();
                        if !code.truthy() {
                            return Ok(query);
                        }
                        let is_it = Status::code.eq(code.text()) & Status::visible().await?;

                        Ok(query.filter(CreditNote::status.exists_where(is_it)))
                    }),
                SelectFilter::make("rep")
                    .label("Issued by")
                    .visible_when(|_: Cx| can_view_all())
                    .options(|_: Cx| issuers())
                    .query(|cx: Cx, query: Builder<CreditNote>| async move {
                        let rep = cx.data().at("value").clone();

                        Ok(match rep.truthy() {
                            true => query.filter(col("created_by").eq(rep.id())),
                            false => query,
                        })
                    }),
                till_filter::make(|query: Builder<CreditNote>, till| async move {
                    Ok(query.filter(col("return_id").is_in(till_filter::return_ids(till).await?)))
                }),
                Filter::make("cn_number")
                    .schema([TextInput::make("value").label("CN #")])
                    .query(|cx: Cx, query: Builder<CreditNote>| async move {
                        let value = cx.data().at("value").clone();

                        Ok(match value.truthy() {
                            true => query.filter(col("cn_number").like(format!("%{}%", value.text()))),
                            false => query,
                        })
                    }),
                filters::customer("customer_id", "customer"),
                filters::toggle("has_balance", "Balance left to spend", |query: Builder<CreditNote>| {
                    query.filter(col("applied_amount").lt(col("amount")))
                }),
            ])
            .header_actions(standard_export_actions(&CreditNoteResource))
            .toolbar_actions(standard_export_bulk_actions(&CreditNoteResource))
            .record_actions(transition_actions()))
    }
}

async fn can_view_all() -> laravel::Result<bool> {
    allows("isms_credit_notes.view_all").await
}

/// Those who have issued a note.
async fn issuers() -> laravel::Result<Value> {
    let ids = CreditNote::scoped()
        .await?
        .filter(CreditNote::created_by.is_not_null())
        .distinct()
        .pluck::<_, Option<u64>>(CreditNote::created_by)
        .await?;
    let users = User::scoped()
        .await?
        .filter(User::id.is_in(ids.into_iter().flatten()))
        .order_by(User::name.asc())
        .get()
        .await?;

    Ok(pairs(users.into_iter().map(|user| (user.id, user.name))))
}

async fn status_color(cx: Cx) -> laravel::Result<String> {
    let note = cx.record::<CreditNote>();
    let code = note
        .current_status()
        .await?
        .map(|status| status.code)
        .unwrap_or_default();

    statuses::color_of(Status::CTX_CREDIT_NOTE, &code).await
}

/// Whether the note is in one of these states, for someone with the right to act on it.
async fn offered(cx: &Cx, permission: &str, is_open: impl Fn(&str) -> bool) -> laravel::Result<bool> {
    if !allows(permission).await? || !pos_settings::has_customers().await? {
        return Ok(false);
    }
    let code = cx
        .record::<CreditNote>()
        .current_status()
        .await?
        .map(|status| status.code);

    Ok(is_open(code.as_deref().unwrap_or_default()))
}

/// The row actions, which the view page has as its header actions too.
fn transition_actions() -> Vec<Action> {
    vec![view_action(), issue_action(), claim_action(), void_action()]
}

fn view_action() -> Action {
    Action::make("view")
        .url(|cx: Cx| async move { CreditNoteResource.url("view", cx.any_record().as_ref()).await })
        .visible_when(|cx: Cx| async move {
            match cx.any_record() {
                Some(record) => CreditNoteResource.can_view(&record).await,
                None => Ok(false),
            }
        })
}

fn issue_action() -> Action {
    Action::make("issue")
        .visible_when(
            |cx: Cx| async move { offered(&cx, "isms_credit_notes.issue", |code| code == Status::DRAFT).await },
        )
        .requires_confirmation()
        .action(|cx: Cx| async move {
            let mut note = (*cx.record::<CreditNote>()).clone();
            let issued = credit_note_service::issue(&mut note).await;

            said(&cx, issued.map(drop), "Credit note issued.")
        })
}

fn claim_action() -> Action {
    Action::make("claim")
        .visible_when(
            |cx: Cx| async move { offered(&cx, "isms_credit_notes.claim", |code| code == Status::ISSUED).await },
        )
        .requires_confirmation()
        .action(|cx: Cx| async move { claim(&cx).await })
}

fn void_action() -> Action {
    let is_other = |cx: &Cx| cx.get("void_reason") == reason_options::OTHER;

    Action::make("void")
        .color("danger")
        .visible_when(|cx: Cx| async move {
            offered(&cx, "isms_credit_notes.void", |code| {
                code != Status::CLAIMED && code != Status::VOID
            })
            .await
        })
        .requires_confirmation()
        .schema([
            Select::make("void_reason")
                .label("Reason")
                .options(pairs(reason_options::credit_note_void().iter().copied()))
                .live(),
            Textarea::make("void_reason_detail")
                .label(move |cx: Cx| match is_other(&cx) {
                    true => "Describe the reason (required)",
                    false => "Details (optional)",
                })
                .max_length(200)
                .visible_when(move |cx: Cx| cx.get("void_reason").blank() || is_other(&cx))
                .required_when(move |cx: Cx| is_other(&cx)),
        ])
        .action(|cx: Cx| async move {
            let data = cx.data();
            let reason = reason_options::combine(
                data["void_reason"].as_str(),
                data["void_reason_detail"].as_str(),
                reason_options::credit_note_void(),
            )
            .unwrap_or_default();
            let mut note = (*cx.record::<CreditNote>()).clone();
            let voided = credit_note_service::void(&mut note, &reason).await;

            said(&cx, voided.map(drop), "Credit note voided.")
        })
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

/// A claim without an invoice, for a note settled outside a sale. It draws the amount from the
/// customer's credit, so that the note can't be spent twice.
async fn claim(cx: &Cx) -> laravel::Result<()> {
    let note = cx.record::<CreditNote>();
    let is_issued = note
        .current_status()
        .await?
        .is_some_and(|status| status.code == Status::ISSUED);
    if !is_issued {
        Notification::make()
            .title("Only issued credit notes can be claimed.")
            .danger()
            .send(cx);

        return Ok(());
    }

    let claimed = shared::transaction(async |_| {
        let mut note = (*note).clone();
        let amount = php::float(note.amount.clone());
        if let Some(customer) = note.owner().await?
            && amount > 0.0
        {
            let text = format!("Credit note {} claimed manually.", note.cn_number);
            customer_credit_service::debit(&customer, amount, &note, Some(&text)).await?;
        }
        let claimed = Status::id_of(Status::CTX_CREDIT_NOTE, Status::CLAIMED).await?;
        let claimed = claimed.ok_or_else(|| exceptions::runtime("There is no credit note status \"claimed\"."))?;
        laravel::model::update!(note {
            status_id: claimed,
            claimed_at: clock::now(),
        })
        .await?;
        audit_log::record("credit_note.claimed", &note, json!({ "via": "manual" })).await?;

        Ok(())
    })
    .await;

    said(cx, claimed, "Credit note marked as claimed.")
}

struct ListCreditNotes;

#[async_trait]
impl Page for ListCreditNotes {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CreditNoteResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}

struct CreateCreditNote;

#[async_trait]
impl Page for CreateCreditNote {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CreditNoteResource)
    }

    /// The service numbers the note, issues it and credits the customer.
    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let customer = data["customer_id"].id().unwrap_or_default();
        let amount = data["amount"].float();
        let note = data["note"].as_str();
        let issue = data["status_code"] == Status::ISSUED;
        let created = shared::transaction(async |_| {
            let created = credit_note_service::create_manual_draft(customer, amount, note).await?;
            let mut created = CreditNote::scoped().await?.find_or_fail(created.id).await?;
            if issue {
                credit_note_service::issue(&mut created).await?;
            }

            CreditNote::scoped().await?.find_or_fail(created.id).await
        })
        .await?;

        Ok(Some(Record::new(created)))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        CreditNoteResource.url("index", None).await.map(Some)
    }
}

struct ViewCreditNote;

#[async_trait]
impl Page for ViewCreditNote {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CreditNoteResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(transition_actions()
            .into_iter()
            .filter(|action| action.name != "view")
            .collect())
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(infolist()))
    }
}

fn infolist() -> Schema {
    let money = |_: Cx| currency_code();

    Schema::components([
        Section::make(()).columns(3).schema([
            TextEntry::make("cn_number").label("CN #"),
            TextEntry::make("customer.business_name")
                .label("Customer")
                .placeholder("—"),
            TextEntry::make("status.name")
                .label("Status")
                .badge()
                .color(status_color),
            TextEntry::make("amount").money(money),
            TextEntry::make("applied_amount")
                .label("Applied")
                .money(money)
                .placeholder("—"),
            TextEntry::make("return.return_number")
                .label("From return")
                .placeholder("—"),
            TextEntry::make("claimedInvoice.invoice_number")
                .label("Claimed on invoice")
                .placeholder("—"),
            TextEntry::make("issued_at").date_time().placeholder("—"),
            TextEntry::make("claimed_at").date_time().placeholder("—"),
            TextEntry::make("voided_at").date_time().placeholder("—"),
            TextEntry::make("void_reason").placeholder("—"),
            TextEntry::make("creator.name").label("Issued by").placeholder("—"),
            TextEntry::make("note").column_span_full().placeholder("—"),
        ]),
        Section::make("Originating return items")
            .visible_when(|cx: Cx| cx.record::<CreditNote>().return_id.is_some())
            .schema([RepeatableEntry::make("return.items")
                .state(|cx: Cx| async move { returned(&cx.record::<CreditNote>()).await })
                .schema([
                    TextEntry::make("product.name").label("Product"),
                    TextEntry::make("quantity"),
                    TextEntry::make("unit_price").money(money),
                    TextEntry::make("grand_total").money(money),
                ])
                .columns(4)
                .column_span_full()]),
    ])
}

/// The lines of the return that the note came from, each with its quantity in its unit.
async fn returned(note: &CreditNote) -> laravel::Result<Value> {
    let Some(return_id) = note.return_id else {
        return Ok(json!([]));
    };
    let Some(document) = ReturnDoc::scoped().await?.find(return_id).await? else {
        return Ok(json!([]));
    };
    let items = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::return_id.eq(document.id))
        .get()
        .await?;
    let mut rows = Vec::with_capacity(items.len());
    for item in items {
        let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
        let unit: Option<UnitOfMeasure> = lazy::one_with_trashed(None, item.unit_id).await?;
        rows.push(json!({
            "product": { "name": product.map(|product| product.name) },
            "quantity": quantity::format(php::float(item.quantity), unit.as_ref()),
            "unit_price": item.unit_price,
            "grand_total": item.grand_total,
        }));
    }

    Ok(rows.into())
}
