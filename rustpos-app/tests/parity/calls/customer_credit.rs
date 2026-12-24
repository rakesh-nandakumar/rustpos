//! `CustomerCreditService`, `CustomerCreditLimitService` and `CreditNoteService`.

use app::models::customers::Customer;
use app::models::returns::{CreditNote, ReturnDoc};
use app::models::sales::Invoice;
use app::services::{credit_note_service, customer_credit_limit_service, customer_credit_service};
use app::support::reference::Reference;
use app::tenancy::Scoped;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

pub async fn credit(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let note: Option<String> = match method {
        "credit" | "debit" => args.to(3, "note"),
        _ => None,
    };
    let written = async {
        let customer: Customer = args.model(0, "customer").await?;
        let amount = args.float(1, "amount");
        let reference = reference(args, 2, "reference").await?;

        if method == "credit" {
            customer_credit_service::credit(&customer, amount, reference, note.as_deref()).await
        } else {
            customer_credit_service::debit(&customer, amount, reference, note.as_deref()).await
        }
    };

    match method {
        "credit" | "debit" => Some(written.await.map(|row| args::model(&row))),
        "balance" => json(
            async {
                let customer: Customer = args.model(0, "customer").await?;

                customer_credit_service::balance(&customer).await
            }
            .await,
        ),
        _ => None,
    }
}

pub async fn limit(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let customer: Option<Customer> = match args.optional_model(0, "customer").await {
        Ok(customer) => customer,
        Err(error) => return Some(Err(error)),
    };

    match method {
        "assertWithinLimit" => json(
            customer_credit_limit_service::assert_within_limit(
                customer.as_ref(),
                args.float(1, "resultingBalance"),
                args.to::<Option<bool>>(2, "atTill").unwrap_or_default(),
            )
            .await,
        ),
        "tillCreditFor" => json(customer_credit_limit_service::till_credit_for(customer.as_ref()).await),
        _ => None,
    }
}

pub async fn credit_note(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    use credit_note_service as service;

    let done = async {
        match method {
            "issueForOverpayment" => {
                service::issue_for_overpayment(
                    args.to(0, "customerId"),
                    args.float(1, "amount"),
                    args.to(2, "transactionId"),
                )
                .await
            }
            "issueForCheckoutOverpayment" => {
                let invoice: Invoice = args.model(2, "invoice").await?;

                service::issue_for_checkout_overpayment(args.to(0, "customerId"), args.float(1, "amount"), &invoice)
                    .await
            }
            "issueForReturn" => {
                let return_doc: ReturnDoc = args.model(0, "return").await?;

                service::issue_for_return(&return_doc, args.float(1, "amount")).await
            }
            "issueRemainder" => {
                service::issue_remainder(
                    args.to(0, "customerId"),
                    args.float(1, "amount"),
                    args.to(2, "sourceInvoiceId"),
                )
                .await
            }
            "createManualDraft" => {
                let note: Option<String> = args.to(2, "note");

                service::create_manual_draft(args.to(0, "customerId"), args.float(1, "amount"), note.as_deref()).await
            }
            "issue" => service::issue(&mut args.model::<CreditNote>(0, "cn").await?).await,
            "claim" => {
                let note: CreditNote = args.model(0, "cn").await?;
                let invoice: Invoice = args.model(1, "invoice").await?;

                service::claim(&note, &invoice, args.optional_float(2, "amount")).await
            }
            "void" => service::void(&mut args.model::<CreditNote>(0, "cn").await?, &args.text(1, "reason")).await,
            _ => {
                let note: CreditNote = args.model(0, "cn").await?;

                service::void_and_reclaim(&note, &args.text(1, "reason")).await
            }
        }
    };

    match method {
        "issueForOverpayment"
        | "issueForCheckoutOverpayment"
        | "issueForReturn"
        | "issueRemainder"
        | "createManualDraft"
        | "issue"
        | "claim"
        | "void"
        | "voidAndReclaim" => Some(done.await.map(|note| args::model(&note))),
        _ => None,
    }
}

/// PHP's `?Model $reference`, of the classes that the scenarios use.
async fn reference(args: &Args, index: usize, name: &str) -> laravel::Result<Reference> {
    Ok(match args.get(index, name)["$model"].as_str() {
        None => Reference::NONE,
        Some(CreditNote::PHP_CLASS) => (&args.model::<CreditNote>(index, name).await?).into(),
        Some(Invoice::PHP_CLASS) => (&args.model::<Invoice>(index, name).await?).into(),
        Some(class) => panic!("no reference to {class} is adapted"),
    })
}
