//! `App\Services\PaymentService`: payments, the invoices they are allocated to, and the credit they
//! draw on or leave behind.
//!
//! A customer can pay with several methods at once. Each one is a `transactions` row, and a
//! `transaction_claims` row allocates it to an invoice. [`recompute_invoice_payment`] is the only
//! code that works out what an invoice has been paid.
//!
//! `data` and the splits are what the form or the till sent.

use std::collections::HashSet;

use laravel::db::{col, values};
use laravel::model::{Fill, Relation, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime};
use serde_json::{Value, json};

use crate::form_rules::{any_time, optional_date, unreadable_date};
use crate::models::customers::Customer;
use crate::models::lookups::{PaymentMethod, Status};
use crate::models::returns::CreditNote;
use crate::models::sales::{Invoice, InvoiceSettlement, Transaction, TransactionClaim};
use crate::stock_columns::price;
use crate::support::json::{PhpJson, truthy};
use crate::support::{clock, exceptions, lazy, mixed, php, shared};
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::tenancy::{Scoped, context};
use crate::{
    audit_log, card_machine_service, credit_note_service, customer_credit_service, document_number_service,
    loyalty_service,
};

/// What [`settle_invoice`] recorded.
#[derive(Clone, Debug, Default)]
pub struct Settlement {
    pub transactions: Vec<Transaction>,
    pub claims: Vec<TransactionClaim>,
    /// What the splits left unpaid.
    pub shortfall: f64,
}

/// The part of a new transaction that comes from a form or a split as it is.
#[derive(Clone, Debug, Fill)]
#[fills(Transaction)]
struct Details {
    reference: Option<String>,
    note: Option<String>,
    taken_on: DateTime,
    cheque_number: Option<String>,
    cheque_bank: Option<String>,
    cheque_branch_code: Option<String>,
    cheque_date: Option<Date>,
}

/// Records a payment that isn't for an invoice yet.
pub async fn create_standalone(data: &Value) -> laravel::Result<Transaction> {
    let method = PaymentMethod::find_active_by_code(&mixed::text(&data["payment_method"]))
        .await?
        .ok_or_else(|| exceptions::invalid_argument("Unknown or unavailable payment method."))?;
    let branch_id = sent_id(&data["branch_id"]);
    check_tender(&method, data, branch_id).await?;

    shared::transaction(async |_| {
        let is_cheque = method.code == PaymentMethod::CHEQUE;
        let status = if is_cheque { Status::PENDING } else { Status::APPROVED };
        let amount = mixed::float(&data["amount"]);

        let transaction = create!(Transaction {
            transaction_number: document_number_service::next("transaction").await?,
            customer_id: sent_id(&data["customer_id"]),
            branch_id,
            pos_session_id: sent_id(&data["pos_session_id"]),
            payment_method_id: method.id,
            card_machine_id: card_machine_id(&method, data, branch_id).await?,
            status_id: status_id(status).await?,
            amount: price(amount)?,
            used_amount: price(0.0)?,
            usable_amount: price(if is_cheque { 0.0 } else { amount })?,
            usable_pending: price(if is_cheque { amount } else { 0.0 })?,
            ..details(data)?
        })
        .await?;
        card_machine_service::record_payment(&transaction, None).await?;

        audit_log::record(
            "transaction.created",
            &transaction,
            json!({
                "amount": mixed::text(&data["amount"]),
                "method": method.code,
                "status": status,
            }),
        )
        .await?;

        Ok(transaction)
    })
    .await
}

/// Records a customer's payment and allocates it to invoices, in the order given. What is left over
/// becomes a credit note, or for a cheque it waits until the cheque is confirmed.
pub async fn create_allocated_transaction(data: &Value, allocations: &[Value]) -> laravel::Result<Transaction> {
    let method: Option<PaymentMethod> = lazy::one(None, sent_id(&data["payment_method_id"])).await?;
    let method = method.ok_or_else(|| exceptions::invalid_argument("Unknown payment method."))?;
    if !method.is_active {
        return Err(exceptions::invalid_argument(format!(
            "{} is not currently accepted.",
            method.name
        )));
    }
    let branch_id = sent_id(&data["branch_id"]);
    check_tender(&method, data, branch_id).await?;

    shared::transaction(async |_| {
        let customer = Customer::scoped()
            .await?
            .find_or_fail(sent_id(&data["customer_id"]).unwrap_or_default())
            .await?;
        let amount = php::round(mixed::float(&data["amount"]), 2);
        let is_cheque = method.code == PaymentMethod::CHEQUE;
        let status = if is_cheque { Status::PENDING } else { Status::APPROVED };

        let mut transaction = create!(Transaction {
            transaction_number: document_number_service::next("transaction").await?,
            customer_id: customer.id,
            branch_id,
            pos_session_id: sent_id(&data["pos_session_id"]),
            payment_method_id: method.id,
            card_machine_id: card_machine_id(&method, data, branch_id).await?,
            status_id: status_id(status).await?,
            amount: price(amount)?,
            used_amount: price(0.0)?,
            usable_amount: price(if is_cheque { 0.0 } else { amount })?,
            usable_pending: price(if is_cheque { amount } else { 0.0 })?,
            ..details(data)?
        })
        .await?;
        card_machine_service::record_payment(&transaction, None).await?;

        let (allocated, mut invoices) = allocate(&transaction, &customer, amount, allocations).await?;
        let leftover = php::round(amount - allocated, 2);
        if is_cheque {
            update!(transaction {
                used_amount: price(0.0)?,
                usable_amount: price(0.0)?,
                usable_pending: price(leftover)?,
            })
            .await?;
        } else {
            if leftover > 0.001 {
                credit_note_service::issue_for_overpayment(customer.id, leftover, transaction.id).await?;
            }
            update!(transaction {
                used_amount: price(allocated)?,
                usable_amount: price(0.0)?,
                usable_pending: price(0.0)?,
                status_id: status_id(Status::UTILIZED).await?,
            })
            .await?;
        }
        for invoice in &mut invoices {
            Box::pin(recompute_invoice_payment(invoice)).await?;
        }

        audit_log::record(
            "transaction.allocated",
            &transaction,
            json!({
                "amount": php::float_to_string(amount),
                "allocated": php::float_to_string(allocated),
                "leftover_credit": php::float_to_string(leftover),
            }),
        )
        .await?;

        Transaction::unscoped().find_or_fail(transaction.id).await
    })
    .await
}

/// Claims the payment for each invoice, and returns what was allocated and the invoices.
async fn allocate(
    transaction: &Transaction,
    customer: &Customer,
    amount: f64,
    allocations: &[Value],
) -> laravel::Result<(f64, Vec<Invoice>)> {
    let mut allocated = 0.0;
    let mut invoices = Vec::new();
    let mut seen = HashSet::new();
    for allocation in allocations {
        let invoice_id = sent_id(&allocation["invoice_id"]).unwrap_or_default();
        if !seen.insert(invoice_id) {
            return refuse("The same invoice cannot be allocated more than once.");
        }
        let part = php::round(mixed::float(&allocation["amount"]), 2);
        if part <= 0.0 {
            return Err(exceptions::invalid_argument(
                "Invoice allocation amounts must be positive.",
            ));
        }
        if allocated + part > amount + 0.001 {
            return refuse("Invoice allocations exceed the transaction amount.");
        }

        let invoice = Invoice::scoped()
            .await?
            .filter(Invoice::id.eq(invoice_id))
            .filter(Invoice::customer_id.eq(customer.id))
            .lock_for_update()
            .first()
            .await?;
        let Some(mut invoice) = invoice else {
            return refuse("Selected invoice does not belong to the transaction customer.");
        };
        let balance = php::float(invoice.balance.clone());
        if balance <= 0.001 {
            return refuse(format!("Invoice {} is already paid.", invoice.invoice_number));
        }
        if part > balance + 0.001 {
            return refuse(format!(
                "Allocation exceeds the balance on invoice {}.",
                invoice.invoice_number
            ));
        }

        create_claim(transaction, &mut invoice, part).await?;
        allocated += part;
        invoices.push(invoice);
    }

    Ok((allocated, invoices))
}

/// Pays an invoice, or a part of it, with one or more methods. It never takes more than the balance.
pub async fn settle_invoice(invoice: &mut Invoice, splits: &[Value]) -> laravel::Result<Settlement> {
    if Some(invoice.payment_status_id) == Status::id_of(Status::CTX_INVOICE_PAYMENT, Status::PAID).await? {
        return refuse("Invoice is already paid.");
    }

    shared::transaction(async |_| {
        refresh(invoice).await?;
        let balance = php::float(invoice.balance.clone());
        let total: f64 = splits.iter().map(|split| mixed::float(&split["amount"])).sum();
        if total > balance + 0.001 {
            return refuse(format!(
                "Payment of Rs. {} exceeds the outstanding balance of Rs. {} on invoice {}. Overpayment is not \
                 allowed.",
                php::number_format(total, 2),
                php::number_format(balance, 2),
                invoice.invoice_number
            ));
        }

        let mut settlement = Settlement {
            shortfall: (balance - total).max(0.0),
            ..Settlement::default()
        };
        for split in splits {
            let (transaction, claim) = Box::pin(settle_split(invoice, split)).await?;
            settlement.transactions.push(transaction);
            settlement.claims.push(claim);
        }
        Box::pin(recompute_invoice_payment(invoice)).await?;

        Ok(settlement)
    })
    .await
}

async fn settle_split(invoice: &mut Invoice, split: &Value) -> laravel::Result<(Transaction, TransactionClaim)> {
    let code = mixed::text(&split["method"]);
    let method = PaymentMethod::find_active_by_code(&code)
        .await?
        .ok_or_else(|| exceptions::invalid_argument(format!("Unknown or unavailable method: {code}")))?;
    check_tender(&method, split, invoice.branch_id).await?;
    let amount = mixed::float(&split["amount"]);

    if method.code == PaymentMethod::CREDIT {
        draw_credit(invoice, split, amount).await?;
        let transaction = create_settlement_transaction(invoice, &method, split).await?;
        let claim = create_claim(&transaction, invoice, amount).await?;

        return Ok((transaction, claim));
    }

    let transaction = create_settlement_transaction(invoice, &method, split).await?;
    let claim = create_claim(&transaction, invoice, amount).await?;
    card_machine_service::record_payment(&transaction, Some(invoice)).await?;
    record_settlement(invoice, &method, amount).await?;

    Ok((transaction, claim))
}

/// Spends the credit note that the split names, or else the customer's credit.
async fn draw_credit(invoice: &Invoice, split: &Value, amount: f64) -> laravel::Result<()> {
    if truthy(&split["credit_note_id"]) {
        let id = sent_id(&split["credit_note_id"]).unwrap_or_default();
        let note = CreditNote::scoped().await?.find_or_fail(id).await?;
        credit_note_service::claim(&note, invoice, Some(amount)).await?;

        return Ok(());
    }

    let customer: Option<Customer> = lazy::one_with_trashed(invoice.customer.try_loaded(), invoice.customer_id).await?;
    let customer = customer
        .ok_or_else(|| exceptions::exception("TypeError", "Customer credit can only pay the invoice of a customer."))?;
    customer_credit_service::debit(&customer, amount, invoice, None).await?;

    Ok(())
}

/// Which method paid how much, for the reports of a till's closing.
async fn record_settlement(invoice: &Invoice, method: &PaymentMethod, amount: f64) -> laravel::Result<()> {
    let user_id = context::current().user_id();
    create!(InvoiceSettlement {
        tenant_id: invoice.tenant_id,
        branch_id: invoice.branch_id,
        invoice_id: invoice.id,
        payment_method_id: method.id,
        pos_session_id: invoice.pos_session_id,
        amount: price(amount)?,
        created_by: user_id,
        updated_by: user_id,
    })
    .await?;

    Ok(())
}

/// Records what a customer had already paid on an invoice from before this system. The payment
/// carries the invoice's date, so it doesn't count as collected today.
pub async fn record_legacy_opening_settlement(invoice: &mut Invoice, amount: f64) -> laravel::Result<Transaction> {
    let method = PaymentMethod::find_by_code(PaymentMethod::OTHER)
        .await?
        .ok_or_else(|| exceptions::runtime("The \"other\" payment method lookup is missing."))?;

    let mut transaction = create!(Transaction {
        transaction_number: document_number_service::next("transaction").await?,
        customer_id: invoice.customer_id,
        branch_id: invoice.branch_id,
        payment_method_id: method.id,
        status_id: status_id(Status::UTILIZED).await?,
        amount: price(amount)?,
        used_amount: price(amount)?,
        usable_amount: price(0.0)?,
        usable_pending: price(0.0)?,
        note: "Opening settlement — paid before the legacy invoice was entered into the system.",
        taken_on: invoice.created_at,
    })
    .await?;
    shared::table("transactions")
        .filter(col("id").eq(transaction.id))
        .update(values! { created_at: invoice.created_at, updated_at: invoice.created_at })
        .await?;
    transaction.created_at = invoice.created_at;
    transaction.updated_at = invoice.created_at;

    create_claim(&transaction, invoice, amount).await?;
    record_settlement(invoice, &method, amount).await?;
    recompute_invoice_payment(invoice).await?;

    Ok(transaction)
}

/// Confirms a pending cheque. What it wasn't allocated to becomes a credit note.
pub async fn approve_transaction(transaction: &mut Transaction) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *transaction = Transaction::unscoped().find_or_fail(transaction.id).await?;
        if !has_status(transaction, &[Status::PENDING]).await? {
            return refuse("Transaction is not pending.");
        }

        let claims = claims_of(transaction).await?;
        let claimed = claimed(&claims);
        let amount = php::float(transaction.amount.clone());
        update!(transaction {
            status_id: status_id(Status::APPROVED).await?,
            usable_amount: transaction.amount.clone(),
            usable_pending: price(0.0)?,
            used_amount: price(claimed)?,
        })
        .await?;

        let leftover = php::round(amount - claimed, 2);
        if let Some(customer_id) = transaction.customer_id.filter(|_| leftover > 0.001) {
            credit_note_service::issue_for_overpayment(customer_id, leftover, transaction.id).await?;
            update!(transaction {
                usable_amount: price(0.0)?
            })
            .await?;
        }
        if claimed + leftover.max(0.0) >= amount - 0.001 {
            update!(transaction {
                status_id: status_id(Status::UTILIZED).await?
            })
            .await?;
        }
        recompute_invoices_of(&claims).await?;

        audit_log::record("transaction.approved", &*transaction, json!({})).await?;

        Ok(())
    })
    .await
}

/// Rejects a payment that bounced, also one that was confirmed before. Its claims stay for the
/// history, but no longer count as paid.
pub async fn reject_transaction(transaction: &mut Transaction, reason: Option<&str>) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *transaction = Transaction::unscoped().find_or_fail(transaction.id).await?;
        if !has_status(transaction, &[Status::PENDING, Status::APPROVED, Status::UTILIZED]).await? {
            return refuse("Only pending or confirmed transactions can be rejected.");
        }
        assert_no_overpayment_credit_note(transaction, "rejected").await?;

        update!(transaction {
            status_id: status_id(Status::REJECTED).await?,
            used_amount: price(0.0)?,
            usable_amount: price(0.0)?,
            usable_pending: price(0.0)?,
        })
        .await?;
        recompute_invoices_of(&claims_of(transaction).await?).await?;

        audit_log::record("transaction.rejected", &*transaction, json!({ "reason": reason })).await?;

        Ok(())
    })
    .await
}

/// Takes back a confirmation or a rejection: the payment is pending again.
pub async fn revert_transaction_to_pending(transaction: &mut Transaction) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *transaction = Transaction::unscoped().find_or_fail(transaction.id).await?;
        if !has_status(transaction, &[Status::APPROVED, Status::UTILIZED, Status::REJECTED]).await? {
            return refuse("Only confirmed or rejected transactions can be reverted to pending.");
        }
        assert_no_overpayment_credit_note(transaction, "reverted").await?;

        let claims = claims_of(transaction).await?;
        let unclaimed = php::round(php::float(transaction.amount.clone()) - claimed(&claims), 2);
        update!(transaction {
            status_id: status_id(Status::PENDING).await?,
            used_amount: price(0.0)?,
            usable_amount: price(0.0)?,
            usable_pending: price(unclaimed.max(0.0))?,
        })
        .await?;
        recompute_invoices_of(&claims).await?;

        audit_log::record("transaction.reverted_to_pending", &*transaction, json!({})).await?;

        Ok(())
    })
    .await
}

/// The credit note that a confirmation issued may be spent already, so it has to be voided by hand
/// before the payment is taken back.
async fn assert_no_overpayment_credit_note(transaction: &Transaction, action: &str) -> laravel::Result<()> {
    let is_live = Status::code.ne(Status::VOID) & Status::visible().await?;
    let note = CreditNote::scoped()
        .await?
        .filter(CreditNote::note.like(format!("%overpayment on transaction #{}", transaction.id)))
        .filter(CreditNote::status.exists_where(is_live))
        .first()
        .await?;

    match note {
        Some(note) => refuse(format!(
            "This transaction issued credit note {} for its unallocated amount when it was confirmed. Void that \
             credit note first, then it can be {action}.",
            note.cn_number
        )),
        None => Ok(()),
    }
}

/// Every payment passes here, so a form that was tampered with can't leave a required field out.
async fn check_tender(method: &PaymentMethod, data: &Value, branch_id: Option<u64>) -> laravel::Result<()> {
    if let Some(problem) = PaymentMethod::validate_required_fields(&method.code, data).await? {
        return refuse(problem);
    }
    if method.code == PaymentMethod::CARD {
        card_machine_service::machine_for_payment(&data["card_machine_id"], branch_id, true).await?;
    }

    Ok(())
}

async fn create_settlement_transaction(
    invoice: &Invoice,
    method: &PaymentMethod,
    split: &Value,
) -> laravel::Result<Transaction> {
    let is_cheque = method.code == PaymentMethod::CHEQUE;
    let amount = php::round(mixed::float(&split["amount"]), 2);
    let status = if is_cheque { Status::PENDING } else { Status::UTILIZED };
    let custom_fields = Some(&split["custom_fields"]).filter(|fields| !fields.is_null());

    create!(Transaction {
        transaction_number: document_number_service::next("transaction").await?,
        customer_id: invoice.customer_id,
        branch_id: invoice.branch_id,
        payment_method_id: method.id,
        card_machine_id: card_machine_id(method, split, invoice.branch_id).await?,
        status_id: status_id(status).await?,
        amount: price(amount)?,
        used_amount: price(if is_cheque { 0.0 } else { amount })?,
        usable_amount: price(0.0)?,
        usable_pending: price(if is_cheque { amount } else { 0.0 })?,
        custom_fields: custom_fields.map(|fields| PhpJson(fields.clone())),
        ..Details {
            taken_on: clock::now(),
            ..details(split)?
        }
    })
    .await
}

/// The card machine that a payment names. Only a card payment has one.
async fn card_machine_id(method: &PaymentMethod, data: &Value, branch_id: Option<u64>) -> laravel::Result<Option<u64>> {
    if method.code != PaymentMethod::CARD {
        return Ok(None);
    }
    let machine = card_machine_service::machine_for_payment(&data["card_machine_id"], branch_id, false).await?;

    Ok(machine.map(|machine| machine.id))
}

async fn create_claim(
    transaction: &Transaction,
    invoice: &mut Invoice,
    amount: f64,
) -> laravel::Result<TransactionClaim> {
    create!(TransactionClaim {
        claim_number: document_number_service::next("claim").await?,
        transaction_id: transaction.id,
        invoice_id: invoice.id,
        amount: price(amount)?,
        created_by: context::current().user_id(),
    })
    .await
}

/// Deletes a payment of an invoice. Its row stays, marked as deleted. A payment with credit has to
/// be undone from the credit note's side.
pub async fn void_invoice_payment(invoice: &mut Invoice, claim: &TransactionClaim) -> laravel::Result<()> {
    if claim.invoice_id != invoice.id {
        return refuse("That payment does not belong to this invoice.");
    }

    shared::transaction(async |_| {
        let mut transaction = Transaction::with_trashed()
            .await?
            .find_or_fail(claim.transaction_id)
            .await?;
        if transaction.deleted_at.is_some() {
            return refuse("That payment is already deleted.");
        }
        let method = method_code(&transaction).await?;
        if method.as_deref() == Some(PaymentMethod::CREDIT) {
            return refuse("A credit payment cannot be deleted here — void or adjust the credit note instead.");
        }
        let is_shared = TransactionClaim::scoped()
            .await?
            .filter(TransactionClaim::transaction_id.eq(transaction.id))
            .filter(TransactionClaim::id.ne(claim.id))
            .exists()
            .await?;
        if is_shared {
            return refuse("That payment is allocated across multiple invoices — void it from Transactions instead.");
        }

        transaction.trash().await?;
        Box::pin(recompute_invoice_payment(invoice)).await?;

        audit_log::record(
            "invoice.payment_voided",
            &*invoice,
            json!({
                "reference": invoice.invoice_number,
                "method": method.as_deref().unwrap_or("payment"),
                "amount": format!("Rs. {}", php::number_format(php::float(claim.amount.clone()), 2)),
            }),
        )
        .await?;

        refresh(invoice).await
    })
    .await
}

/// Replaces every payment of an invoice, for a cashier who corrects what was handed over. If a new
/// split is refused, the old payments stay as they were.
pub async fn replace_invoice_payments(invoice: &mut Invoice, splits: &[Value]) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let claims = TransactionClaim::scoped()
            .await?
            .filter(TransactionClaim::invoice_id.eq(invoice.id))
            .filter(TransactionClaim::transaction.exists_where(Transaction::visible().await?))
            .get()
            .await?;
        for claim in &claims {
            Box::pin(void_invoice_payment(invoice, claim)).await?;
        }
        refresh(invoice).await?;

        if splits.is_empty() {
            Box::pin(recompute_invoice_payment(invoice)).await?;
        } else {
            Box::pin(settle_invoice(invoice, splits)).await?;
        }

        refresh(invoice).await
    })
    .await
}

/// Works out again what the invoice has been paid, from its confirmed payments, and saves it with
/// the balance and the payment status.
pub async fn recompute_invoice_payment(invoice: &mut Invoice) -> laravel::Result<()> {
    refresh(invoice).await?;

    let counted = [status_id(Status::APPROVED).await?, status_id(Status::UTILIZED).await?];
    let confirmed = Transaction::visible().await? & Transaction::status_id.is_in(counted);
    let claims = TransactionClaim::scoped()
        .await?
        .filter(TransactionClaim::invoice_id.eq(invoice.id))
        .filter(TransactionClaim::transaction.exists_where(confirmed))
        .get()
        .await?;

    let net_total = php::float(invoice.net_total.clone());
    let paid = claimed(&claims);
    let status = if paid <= 0.001 {
        Status::UNPAID
    } else if paid >= net_total - 0.001 {
        Status::PAID
    } else {
        Status::PARTIAL
    };
    let payment_status_id = Status::id_of(Status::CTX_INVOICE_PAYMENT, status)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no invoice payment status \"{status}\".")))?;
    update!(invoice {
        paid_amount: price(paid)?,
        balance: price((net_total - paid).max(0.0))?,
        payment_status_id,
    })
    .await?;
    refresh(invoice).await?;

    // PHP reads the status before the change from an attribute that doesn't exist, so the loyalty
    // service never learns it.
    Box::pin(loyalty_service::on_payment_status_changed(invoice, None, status)).await
}

async fn recompute_invoices_of(claims: &[TransactionClaim]) -> laravel::Result<()> {
    for claim in claims {
        let invoice: Option<Invoice> = lazy::one(None, claim.invoice_id).await?;
        if let Some(mut invoice) = invoice {
            Box::pin(recompute_invoice_payment(&mut invoice)).await?;
        }
    }

    Ok(())
}

async fn claims_of(transaction: &Transaction) -> laravel::Result<Vec<TransactionClaim>> {
    TransactionClaim::scoped()
        .await?
        .filter(TransactionClaim::transaction_id.eq(transaction.id))
        .get()
        .await
}

/// What the claims add up to, in cents, so that no float error builds up: the database adds
/// decimals too.
fn claimed(claims: &[TransactionClaim]) -> f64 {
    let total: Decimal = claims.iter().map(|claim| claim.amount.clone()).sum();

    php::float(total)
}

/// `$invoice->refresh()`.
async fn refresh(invoice: &mut Invoice) -> laravel::Result<()> {
    *invoice = Invoice::unscoped().find_or_fail(invoice.id).await?;

    Ok(())
}

async fn has_status(transaction: &Transaction, codes: &[&str]) -> laravel::Result<bool> {
    let status: Option<Status> = lazy::one(None, transaction.status_id).await?;

    Ok(status.is_some_and(|status| codes.contains(&status.code.as_str())))
}

async fn method_code(transaction: &Transaction) -> laravel::Result<Option<String>> {
    let method: Option<PaymentMethod> = lazy::one(None, transaction.payment_method_id).await?;

    Ok(method.map(|method| method.code))
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_TRANSACTION, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no transaction status \"{code}\".")))
}

fn details(data: &Value) -> laravel::Result<Details> {
    let text = |key: &str| Some(&data[key]).filter(|value| !value.is_null()).map(mixed::text);

    Ok(Details {
        reference: text("reference"),
        note: text("note"),
        taken_on: if data["taken_on"].is_null() {
            clock::now()
        } else {
            any_time(&data["taken_on"]).ok_or_else(|| unreadable_date(&data["taken_on"]))?
        },
        cheque_number: text("cheque_number"),
        cheque_bank: text("cheque_bank"),
        cheque_branch_code: text("cheque_branch_code"),
        cheque_date: optional_date(&data["cheque_date"])?,
    })
}

/// An id that was sent, whatever its type.
fn sent_id(value: &Value) -> Option<u64> {
    mixed::id(value)
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
