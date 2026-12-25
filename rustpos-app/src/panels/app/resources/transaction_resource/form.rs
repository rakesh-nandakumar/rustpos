//! The forms of `CreateTransaction` and `EditTransaction`, and what creating does with them.

use admin::prelude::*;
use laravel::db::col;
use laravel::numeric::Decimal;

use crate::models::customers::Customer;
use crate::models::lookups::PaymentMethod;
use crate::models::sales::{CardMachine, Invoice, Transaction};
use crate::panels::app::support::selects;
use crate::services::payment_service;
use crate::support::{exceptions, php};
use crate::tenancy::context;

const AMOUNT_MAX: f64 = 99_999_999.99;

pub fn create() -> Schema {
    Schema::components([
        Section::make("Payment")
            .description("Record money received from a customer here. Cheque and bank-transfer payments start as Pending until you confirm they have cleared.")
            .schema([
                customer_select(),
                Select::make("branch_id")
                    .label("Branch")
                    .relationship("branch", "name")
                    .searchable()
                    .preload()
                    .live()
                    .helper_text("The branch where this payment was taken."),
                method_select()
                    .helper_text("How the customer paid: cash, card, bank transfer or cheque. Choosing cheque opens the cheque details section."),
                card_machine_field(None),
                amount_input()
                    .helper_text("How much was paid. The summary below shows what the customer still owes and how much has been allocated.")
                    .live_debounce(500)
                    .hint(|cx: Cx| async move { amount_hint(&cx).await })
                    .hint_action(
                        Action::make("fill_outstanding")
                            .label("Use outstanding")
                            .icon("heroicon-o-sparkles")
                            .color("primary")
                            .visible_when(|cx: Cx| async move { Ok(cx.get("customer_id").truthy()) })
                            .action(|cx: Cx| async move {
                                let outstanding = outstanding(cx.get("customer_id").id()).await?;
                                cx.set("amount", outstanding);

                                Ok(())
                            }),
                    ),
                DatePicker::make("taken_on")
                    .label("Taken on")
                    .helper_text("Leave blank to use the current time."),
                TextInput::make("reference")
                    .max_length(100)
                    .helper_text("Optional. Your own reference for this payment — cheque number, UTR, receipt number, etc."),
            ])
            .columns(3),
        cheque_section(true),
        Section::make("Invoice allocation")
            .description("Settle unpaid invoices oldest-first. Unallocated amounts become a customer credit note on non-cheque transactions.")
            .schema([allocations()])
            .collapsed(),
        note_section(),
    ])
}

pub fn edit() -> Schema {
    Schema::components([
        Section::make("Payment")
            .schema([
                method_select(),
                // A payment taken before its branch had card machines isn't put on one just
                // because it was edited.
                card_machine_field(Some(())),
                amount_input().hint(|cx: Cx| async move {
                    let owed = outstanding(cx.record::<Transaction>().customer_id).await?;

                    Ok((owed > 0.0).then(|| format!("Outstanding: Rs. {}", php::number_format(owed, 2))))
                }),
                DatePicker::make("taken_on")
                    .label("Taken on")
                    .helper_text("Leave blank to use the current time."),
                TextInput::make("reference").max_length(100),
            ])
            .columns(3),
        cheque_section(false),
        note_section(),
    ])
}

fn customer_select() -> Component {
    selects::relation_select("customer_id", "customer", "business_name")
        .relationship_query::<Customer, _>(|_: Cx, query: Builder<Customer>| query.filter(Customer::is_active.eq(true)))
        .label("Customer")
        .required()
        .helper_text("Who is paying. Picking a customer shows what they still owe and pre-fills the amount with it.")
        .live()
        // A plain "settle the account" payment needs no typing of the figure.
        .after_state_updated(|cx: Cx| async move {
            if !cx.state().truthy() {
                return Ok(());
            }
            let amount = cx.get("amount");
            if amount.blank() || amount.float() <= 0.0 {
                let owed = outstanding(cx.state().id()).await?;
                if owed > 0.0 {
                    cx.set("amount", owed);
                }
            }

            Ok(())
        })
}

fn method_select() -> Component {
    Select::make("payment_method_id")
        .label("Payment method")
        .relationship("paymentMethod", "name")
        .relationship_query::<PaymentMethod, _>(|_: Cx, query: Builder<PaymentMethod>| {
            query.filter(PaymentMethod::is_active.eq(true))
        })
        .searchable()
        .preload()
        .required()
        .live()
}

fn amount_input() -> Component {
    TextInput::make("amount")
        .numeric()
        .required()
        .min_value(0.01)
        .max_value(AMOUNT_MAX)
        .prefix("Rs.")
}

async fn method_is(method_id: &Value, code: &str) -> laravel::Result<bool> {
    let Some(id) = method_id.id().filter(|id| *id > 0) else {
        return Ok(false);
    };
    let method = PaymentMethod::scoped().await?.find(id).await?;

    Ok(method.is_some_and(|method| method.code == code))
}

pub async fn is_card(method_id: &Value) -> laravel::Result<bool> {
    method_is(method_id, PaymentMethod::CARD).await
}

/// The machines of the branch that the payment is taken in: the record's on the edit page, else
/// the one picked, else the one being worked in.
async fn machines(cx: &Cx, of_record: bool) -> laravel::Result<Vec<CardMachine>> {
    let branch = match of_record {
        true => cx.record::<Transaction>().branch_id,
        false => cx
            .get("branch_id")
            .id()
            .filter(|id| *id > 0)
            .or(context::current().branch_id().await?),
    };

    match branch {
        Some(branch) => CardMachine::active_for_branch(branch).await,
        None => Ok(Vec::new()),
    }
}

/// `InvoiceResource::cardMachineField()`. On the edit page it isn't required.
fn card_machine_field(edit: Option<()>) -> Component {
    let of_record = edit.is_some();
    let offered = move |cx: Cx| async move {
        Ok(is_card(&cx.get("payment_method_id")).await? && !machines(&cx, of_record).await?.is_empty())
    };
    let field = Select::make("card_machine_id")
        .label("Card machine")
        .helper_text("The card machine the card went through — it goes on that machine's expected balance.")
        .options(move |cx: Cx| async move {
            let machines = machines(&cx, of_record).await?;

            Ok(pairs(machines.iter().map(|machine| (machine.id, machine.label()))))
        })
        .visible_when(offered);

    match of_record {
        true => field,
        false => field.required_when(offered),
    }
}

fn cheque_section(with_help: bool) -> Component {
    let help = move |field: Component, text: &'static str| match with_help {
        true => field.helper_text(text),
        false => field,
    };
    let section = Section::make("Cheque details")
        .visible_when(|cx: Cx| async move { method_is(&cx.get("payment_method_id"), PaymentMethod::CHEQUE).await })
        .schema([
            help(
                TextInput::make("cheque_number").max_length(50),
                "The number printed on the cheque.",
            ),
            help(
                TextInput::make("cheque_bank").max_length(100),
                "The bank the cheque is drawn on.",
            ),
            help(DatePicker::make("cheque_date"), "The date written on the cheque."),
        ])
        .columns(3);

    match with_help {
        true => section.description("Only shown for cheque payments: the details of the cheque being deposited. Cheques start as Pending and count towards the invoice only after you approve them as received."),
        false => section,
    }
}

fn note_section() -> Component {
    Section::make("Note").schema([Textarea::make("note").max_length(500).column_span_full()])
}

/// The invoices picked in all the rows of the repeater.
fn picked(cx: &Cx) -> Vec<u64> {
    let mut rows = cx.get("../../invoice_allocations");
    if rows.is_null() {
        rows = cx.get("../invoice_allocations");
    }
    let rows: Vec<&Value> = match &rows {
        Value::Array(rows) => rows.iter().collect(),
        Value::Object(rows) => rows.values().collect(),
        _ => Vec::new(),
    };

    rows.into_iter()
        .filter_map(|row| row["invoice_id"].id().filter(|id| *id > 0))
        .collect()
}

fn allocations() -> Component {
    Repeater::make("invoice_allocations")
        .label("Allocate to invoices")
        .schema([
            Select::make("invoice_id")
                .label("Invoice")
                .options(|cx: Cx| async move { invoice_options(&cx).await })
                .searchable()
                .required()
                .distinct()
                .helper_text("An unpaid invoice for the selected customer. Picking one fills the amount with what is still owed on it.")
                .disable_option_when(|cx: Cx| async move {
                    let value = cx.state().id();
                    let current = cx.get("invoice_id").id();

                    Ok(value != current && value.is_some_and(|value| picked(&cx).contains(&value)))
                })
                .live()
                .after_state_updated(|cx: Cx| async move {
                    let owed = invoice_balance(cx.state().id()).await?;
                    cx.set("amount", owed);

                    Ok(())
                }),
            amount_input()
                .helper_text("How much of this payment goes toward the invoice.")
                .hint(|cx: Cx| async move {
                    let owed = invoice_balance(cx.get("invoice_id").id()).await?;

                    Ok(owed.map(|owed| format!("Balance: Rs. {}", php::number_format(owed, 2))))
                }),
        ])
        .columns(2)
        .default_items(0)
        .add_action_label("Allocate an invoice")
        .column_span_full()
}

async fn owing(customer: u64) -> laravel::Result<Builder<Invoice>> {
    Ok(Invoice::scoped()
        .await?
        .filter(Invoice::customer_id.eq(customer))
        .filter(col("balance").gt(0)))
}

/// The customer's unpaid invoices, oldest first, without those picked in other rows.
async fn invoice_options(cx: &Cx) -> laravel::Result<Value> {
    let mut customer = cx.get("../../customer_id");
    if customer.is_null() {
        customer = cx.get("../customer_id");
    }
    let Some(customer) = customer.id().filter(|id| *id > 0) else {
        return Ok(pairs(Vec::<(u64, String)>::new()));
    };
    let invoices = owing(customer)
        .await?
        .order_by(Invoice::created_at.asc())
        .limit(100)
        .get()
        .await?;
    let selected = picked(cx);
    let current = cx.get("invoice_id").id();

    Ok(pairs(
        invoices
            .into_iter()
            .filter(|invoice| !selected.contains(&invoice.id) || current == Some(invoice.id))
            .map(|invoice| {
                let owed = php::number_format(php::float(invoice.balance.clone()), 2);
                (
                    invoice.id,
                    format!("{} (Rs. {owed} outstanding)", invoice.invoice_number),
                )
            }),
    ))
}

/// `customerOutstanding()`: what the customer still owes on all unpaid invoices.
async fn outstanding(customer: Option<u64>) -> laravel::Result<f64> {
    let Some(customer) = customer.filter(|id| *id > 0) else {
        return Ok(0.0);
    };
    let owed = owing(customer).await?.sum::<Decimal>(Invoice::balance).await?;

    Ok(php::round(owed.map_or(0.0, php::float), 2))
}

async fn invoice_balance(invoice: Option<u64>) -> laravel::Result<Option<f64>> {
    let Some(invoice) = invoice.filter(|id| *id > 0) else {
        return Ok(None);
    };
    let found = Invoice::scoped().await?.find(invoice).await?;

    Ok(Some(
        found.map_or(0.0, |invoice| php::round(php::float(invoice.balance), 2)),
    ))
}

fn rows(value: &Value) -> Vec<&Value> {
    match value {
        Value::Array(rows) => rows.iter().collect(),
        Value::Object(rows) => rows.values().collect(),
        _ => Vec::new(),
    }
}

/// What is owed, what this amount leaves, and how much of it is allocated.
async fn amount_hint(cx: &Cx) -> laravel::Result<Option<String>> {
    let Some(customer) = cx.get("customer_id").id().filter(|id| *id > 0) else {
        return Ok(None);
    };
    let owed = outstanding(Some(customer)).await?;
    let mut parts = vec![format!("Outstanding: Rs. {}", php::number_format(owed, 2))];

    let amount = cx.get("amount").float();
    if amount > 0.0 && amount < owed {
        parts.push(format!(
            "Remaining after payment: Rs. {}",
            php::number_format(owed - amount, 2)
        ));
    }
    let typed = cx.get("invoice_allocations");
    let allocated: f64 = rows(&typed).into_iter().map(|row| row["amount"].float()).sum();
    if allocated > 0.0 {
        parts.push(format!(
            "Allocated: Rs. {}",
            php::number_format(php::round(allocated, 2), 2)
        ));
    }

    Ok(Some(parts.join(" • ")))
}

/// `handleRecordCreation()`: hands the payment and its allocations to `PaymentService`.
pub async fn store(data: &Value) -> laravel::Result<Transaction> {
    let context = context::current();
    let chosen = data["branch_id"].id().filter(|id| *id > 0);
    if let Some(branch) = chosen {
        laravel::abort_unless(context.can_access_branch(branch).await?, 403)?;
    }
    let branch = match chosen {
        Some(branch) => Some(branch),
        None => match context.branch_id().await? {
            Some(branch) => Some(branch),
            None => context.branches().await?.into_iter().next().map(|branch| branch.id),
        },
    };

    let allocations: Vec<Value> = rows(&data["invoice_allocations"])
        .into_iter()
        .map(|row| {
            json!({
                "invoice_id": row["invoice_id"].id().unwrap_or_default(),
                "amount": php::round(row["amount"].float(), 2),
            })
        })
        .filter(|row| row["amount"].float() > 0.0)
        .collect();

    let payment = json!({
        "customer_id": data["customer_id"].id().unwrap_or_default(),
        "branch_id": branch,
        "payment_method_id": data["payment_method_id"].id().unwrap_or_default(),
        "card_machine_id": data["card_machine_id"],
        "amount": data["amount"].float(),
        "reference": data["reference"],
        "note": data["note"],
        "taken_on": data["taken_on"],
        "cheque_number": data["cheque_number"],
        "cheque_bank": data["cheque_bank"],
        "cheque_date": data["cheque_date"],
    });

    payment_service::create_allocated_transaction(&payment, &allocations)
        .await
        .map_err(|error| match exceptions::is(&error, "RuntimeException") {
            true => exceptions::invalid("data.amount", error.to_string()),
            false => error,
        })
}
