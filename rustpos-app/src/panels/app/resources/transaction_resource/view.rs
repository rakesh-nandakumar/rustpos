//! `ViewTransaction`'s infolist, and the lines of the list's CSV.

use admin::prelude::*;

use super::{method_code, status_color};
use crate::models::User;
use crate::models::customers::Customer;
use crate::models::lookups::{PaymentMethod, Status};
use crate::models::sales::Transaction;
use crate::panels::app::support::currency_code;

pub fn infolist() -> Schema {
    let money = |name: &str| TextEntry::make(name).money(|_: Cx| currency_code());

    Schema::components([
        Section::make(())
            .schema([
                TextEntry::make("transaction_number").label("Transaction #"),
                TextEntry::make("customer.business_name")
                    .label("Customer")
                    .placeholder("—"),
                TextEntry::make("branch.name").label("Branch").placeholder("—"),
                TextEntry::make("method.name").label("Method").placeholder("—"),
                TextEntry::make("status.name")
                    .label("Status")
                    .badge()
                    .color(|cx: Cx| async move { status_color(&cx).await }),
                money("amount"),
                money("usable_amount").label("Owed"),
                money("used_amount").label("Used"),
                money("usable_pending").label("Pending"),
                TextEntry::make("taken_on")
                    .label("Taken on")
                    .date_time()
                    .placeholder("—"),
                TextEntry::make("reference").placeholder("—"),
                TextEntry::make("creator.name").label("Recorded by").placeholder("—"),
                TextEntry::make("created_at").date_time(),
            ])
            .columns(3),
        Section::make("Cheque details")
            .visible_when(|cx: Cx| async move {
                let code = method_code(cx.record::<Transaction>().payment_method_id).await?;

                Ok(code.as_deref() == Some(PaymentMethod::CHEQUE))
            })
            .schema([
                TextEntry::make("cheque_number").label("Cheque #").placeholder("—"),
                TextEntry::make("cheque_bank").label("Bank").placeholder("—"),
                TextEntry::make("cheque_branch_code").label("Branch").placeholder("—"),
                TextEntry::make("cheque_date")
                    .label("Cheque date")
                    .date()
                    .placeholder("—"),
            ])
            .columns(4),
        Section::make("Settlements").schema([RepeatableEntry::make("claims")
            .schema([
                TextEntry::make("claim_number").label("Claim #"),
                TextEntry::make("invoice.invoice_number")
                    .label("Invoice")
                    .placeholder("—"),
                money("invoice.net_total").label("Invoiced total").placeholder("—"),
                money("amount").label("Net paid"),
                TextEntry::make("created_at").label("Date").date_time(),
            ])
            .columns(5)
            .column_span_full()]),
        Section::make("Note")
            .visible_when(|cx: Cx| async move {
                let note = cx.record::<Transaction>().note.clone();

                Ok(note.is_some_and(|note| !note.trim().is_empty()))
            })
            .schema([TextEntry::make("note").column_span_full()]),
    ])
}

/// The customer's, method's, status's and recorder's names.
pub async fn names(payment: &Transaction) -> laravel::Result<[String; 4]> {
    let customer = match payment.customer_id {
        Some(id) => Customer::scoped().await?.find(id).await?,
        None => None,
    };
    let method = PaymentMethod::scoped().await?.find(payment.payment_method_id).await?;
    let status = Status::scoped().await?.find(payment.status_id).await?;
    let creator = match payment.created_by {
        Some(id) => User::scoped().await?.find(id).await?,
        None => None,
    };

    Ok([
        customer
            .and_then(|customer| customer.business_name.into())
            .unwrap_or_default(),
        method.map(|method| method.name).unwrap_or_default(),
        status.map(|status| status.name).unwrap_or_default(),
        creator.map(|user| user.name).unwrap_or_default(),
    ])
}

/// One line as `fputcsv` writes it.
pub fn csv_line(fields: &[String]) -> String {
    let quoted: Vec<String> = fields
        .iter()
        .map(|field| {
            let needs = field.contains([',', '"', ' ', '\n', '\r', '\t', '\\']);
            match needs {
                true => format!("\"{}\"", field.replace('"', "\"\"")),
                false => field.clone(),
            }
        })
        .collect();

    format!("{}\n", quoted.join(","))
}
