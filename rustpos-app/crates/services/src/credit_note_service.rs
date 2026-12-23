//! `App\Services\CreditNoteService`: issues credit notes, spends them on invoices and voids them,
//! and keeps the customer's credit in step.

use laravel::model::{create, update};
use laravel::numeric::Decimal;
use serde_json::json;

use crate::models::lookups::Status;
use crate::models::returns::{CreditNote, ReturnDoc};
use crate::models::sales::Invoice;
use crate::support::{clock, exceptions, lazy, php, shared};
use crate::tenancy::Scoped;
use crate::{audit_log, customer_credit_service, document_number_service};

pub async fn issue_for_overpayment(customer_id: u64, amount: f64, transaction_id: u64) -> laravel::Result<CreditNote> {
    shared::transaction(async |_| {
        let cn = create!(CreditNote {
            cn_number: document_number_service::next("credit_note").await?,
            customer_id,
            status_id: status_id(Status::ISSUED).await?,
            amount: money(amount)?,
            note: format!("Auto-generated from overpayment on transaction #{transaction_id}"),
            issued_at: clock::now(),
        })
        .await?;
        credit_owner(
            &cn,
            amount,
            format!("Credit note {} issued from overpayment.", cn.cn_number),
        )
        .await?;

        audit_log::record(
            "credit_note.issued_overpayment",
            &cn,
            json!({
                "amount": php::float_to_string(amount),
                "transaction_id": transaction_id.to_string(),
            }),
        )
        .await?;

        Ok(cn)
    })
    .await
}

pub async fn issue_for_checkout_overpayment(
    customer_id: u64,
    amount: f64,
    invoice: &Invoice,
) -> laravel::Result<CreditNote> {
    let invoice_number = &invoice.invoice_number;

    shared::transaction(async |_| {
        let cn = create!(CreditNote {
            cn_number: document_number_service::next("credit_note").await?,
            customer_id,
            status_id: status_id(Status::ISSUED).await?,
            amount: money(amount)?,
            note: format!("Overpayment credit note from invoice {invoice_number}."),
            issued_at: clock::now(),
        })
        .await?;
        credit_owner(
            &cn,
            amount,
            format!(
                "Credit note {} issued from overpayment on {invoice_number}.",
                cn.cn_number
            ),
        )
        .await?;

        audit_log::record(
            "credit_note.issued_overpayment",
            &cn,
            json!({
                "amount": php::float_to_string(amount),
                "invoice_id": invoice.id.to_string(),
            }),
        )
        .await?;

        Ok(cn)
    })
    .await
}

pub async fn issue_for_return(return_doc: &ReturnDoc, amount: f64) -> laravel::Result<CreditNote> {
    let return_number = &return_doc.return_number;

    shared::transaction(async |_| {
        let cn = create!(CreditNote {
            cn_number: document_number_service::next("credit_note").await?,
            customer_id: return_doc.customer_id,
            return_id: return_doc.id,
            status_id: status_id(Status::ISSUED).await?,
            amount: money(amount)?,
            issued_at: clock::now(),
        })
        .await?;
        if amount > 0.0 {
            credit_owner(
                &cn,
                amount,
                format!("Credit note {} issued from return {return_number}.", cn.cn_number),
            )
            .await?;
        }

        audit_log::record(
            "credit_note.issued",
            &cn,
            json!({ "amount": php::float_to_string(amount), "return": return_number }),
        )
        .await?;

        Ok(cn)
    })
    .await
}

/// Issues a new credit note for credit that is carried forward, such as the unused part of the
/// notes redeemed at checkout. The customer's credit already holds this value, so it isn't added
/// again.
pub async fn issue_remainder(
    customer_id: u64,
    amount: f64,
    source_invoice_id: Option<u64>,
) -> laravel::Result<CreditNote> {
    let cn = create!(CreditNote {
        cn_number: document_number_service::next("credit_note").await?,
        customer_id,
        status_id: status_id(Status::ISSUED).await?,
        amount: money(amount)?,
        note: match source_invoice_id.filter(|id| *id != 0) {
            Some(id) => format!("Unused credit carried forward from invoice #{id}."),
            None => "Unused credit carried forward.".to_owned(),
        },
        issued_at: clock::now(),
    })
    .await?;

    audit_log::record(
        "credit_note.remainder_issued",
        &cn,
        json!({ "amount": php::float_to_string(amount) }),
    )
    .await?;

    Ok(cn)
}

pub async fn create_manual_draft(customer_id: u64, amount: f64, note: Option<&str>) -> laravel::Result<CreditNote> {
    let cn = create!(CreditNote {
        cn_number: document_number_service::next("credit_note").await?,
        customer_id,
        status_id: status_id(Status::DRAFT).await?,
        amount: money(amount)?,
        note: note.map(str::to_owned),
    })
    .await?;

    audit_log::record(
        "credit_note.draft_created",
        &cn,
        json!({ "amount": php::float_to_string(amount) }),
    )
    .await?;

    Ok(cn)
}

/// Issues a draft, and adds its value to the customer's credit.
pub async fn issue(cn: &mut CreditNote) -> laravel::Result<CreditNote> {
    if !has_status(cn, Status::DRAFT).await? {
        return refuse("Only draft credit notes can be issued.");
    }
    update!(cn {
        status_id: status_id(Status::ISSUED).await?,
        issued_at: clock::now(),
    })
    .await?;

    let amount = php::float(cn.amount.clone());
    if amount > 0.0 {
        credit_owner(cn, amount, format!("Manual credit note {} issued.", cn.cn_number)).await?;
    }

    audit_log::record("credit_note.issued", &*cn, json!({})).await?;

    Ok(cn.clone())
}

/// Spends some or all of a credit note on an invoice.
///
/// A note is a store of value, not a coupon: it can be drawn down over several invoices until
/// it's used up. Without an `amount` it spends what is left on the note. More than that is
/// refused rather than capped, because the caller must have miscounted somewhere.
///
/// The note stays issued while it has value left ([`CreditNote::spendable`]), and becomes claimed
/// once it's fully spent.
///
/// This records the draw-down only. The invoice's payment belongs to the payment service, which
/// calls this as it books a `credit` tender. It must never touch the invoice's discount or total:
/// the note is how part of the sale was paid.
pub async fn claim(cn: &CreditNote, invoice: &Invoice, amount: Option<f64>) -> laravel::Result<CreditNote> {
    shared::transaction(async |_| {
        // Locked while the applied amount is read and written: two checkouts that spend the same
        // note at once would otherwise overdraw it.
        let mut cn = CreditNote::scoped()
            .await?
            .lock_for_update()
            .find_or_fail(cn.id)
            .await?;
        let number = cn.cn_number.clone();

        if !has_status(&cn, Status::ISSUED).await? {
            return refuse(format!("Credit note {number} is not available to spend."));
        }
        if cn.customer_id != invoice.customer_id {
            return refuse("Credit note belongs to a different customer.");
        }

        let remaining = cn.remaining_amount();
        let claimed = php::round(amount.unwrap_or(remaining), 2);
        if claimed <= 0.001 {
            return refuse("The amount to apply must be greater than zero.");
        }
        if claimed > remaining + 0.001 {
            return refuse(format!(
                "Credit note {number} only has Rs. {} left; Rs. {} was requested.",
                php::number_format(remaining, 2),
                php::number_format(claimed, 2)
            ));
        }

        let customer = lazy::one_with_trashed(invoice.customer.try_loaded(), invoice.customer_id).await?;
        if let Some(customer) = customer {
            let note = format!("Credit note {number} applied to invoice {}.", invoice.invoice_number);
            customer_credit_service::debit(&customer, claimed, invoice, Some(&note)).await?;
        }

        let applied = php::round(cn.applied_amount.clone().map_or(0.0, php::float) + claimed, 2);
        let fully_spent = applied >= php::float(cn.amount.clone()) - 0.001;
        update!(cn {
            applied_amount: money(applied)?,
            status_id: if fully_spent {
                status_id(Status::CLAIMED).await?
            } else {
                cn.status_id
            },
            // The last invoice it was spent on. The audit log and the customer's credit ledger
            // hold the others.
            claimed_invoice_id: invoice.id,
            claimed_at: if fully_spent { Some(clock::now()) } else { cn.claimed_at },
        })
        .await?;

        audit_log::record(
            "credit_note.claimed",
            &cn,
            json!({
                "invoice": invoice.invoice_number,
                "applied": php::number_format(claimed, 2),
                "remaining": php::number_format(cn.remaining_amount(), 2),
            }),
        )
        .await?;

        Ok(cn)
    })
    .await
}

/// Voids a note, and leaves the customer's credit as it is. See [`void_and_reclaim`].
pub async fn void(cn: &mut CreditNote, reason: &str) -> laravel::Result<CreditNote> {
    if has_status(cn, Status::CLAIMED).await? {
        return refuse(CLAIMED_ALREADY);
    }
    mark_void(cn, reason).await?;
    audit_log::record("credit_note.voided", &*cn, json!({ "reason": reason })).await?;

    Ok(cn.clone())
}

/// Voids a note, and takes its value back from the customer's credit.
pub async fn void_and_reclaim(cn: &CreditNote, reason: &str) -> laravel::Result<CreditNote> {
    shared::transaction(async |_| {
        let mut cn = CreditNote::scoped()
            .await?
            .lock_for_update()
            .find_or_fail(cn.id)
            .await?;
        if has_status(&cn, Status::CLAIMED).await? {
            return refuse(CLAIMED_ALREADY);
        }
        let applied = cn.applied_amount.clone().map_or(0.0, php::float);
        if applied > 0.001 {
            return refuse("Cannot void a credit note that has already been applied.");
        }

        mark_void(&mut cn, reason).await?;

        let amount = php::float(cn.amount.clone());
        if let Some(customer) = cn.owner().await?
            && amount > 0.0
            && amount - applied > 0.001
        {
            let note = format!("Credit note {} voided and reclaimed.", cn.cn_number);
            customer_credit_service::debit(&customer, amount - applied, &cn, Some(&note)).await?;
        }

        audit_log::record("credit_note.voided_reclaimed", &cn, json!({ "reason": reason })).await?;

        Ok(cn)
    })
    .await
}

const CLAIMED_ALREADY: &str = "Cannot void a claimed credit note. Reverse the invoice first.";

async fn mark_void(cn: &mut CreditNote, reason: &str) -> laravel::Result<()> {
    update!(cn {
        status_id: status_id(Status::VOID).await?,
        voided_at: clock::now(),
        void_reason: reason,
    })
    .await?;

    Ok(())
}

/// Adds the note's value to its customer's credit, if it has a customer.
async fn credit_owner(cn: &CreditNote, amount: f64, note: String) -> laravel::Result<()> {
    if let Some(customer) = cn.owner().await? {
        customer_credit_service::credit(&customer, amount, cn, Some(&note)).await?;
    }

    Ok(())
}

async fn has_status(cn: &CreditNote, code: &str) -> laravel::Result<bool> {
    Ok(cn.current_status().await?.is_some_and(|status| status.code == code))
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_CREDIT_NOTE, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no credit note status \"{code}\".")))
}

/// A calculated amount as the `decimal:2` columns hold it.
fn money(amount: f64) -> laravel::Result<Decimal> {
    Ok(php::decimal(amount)?.round(2))
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
