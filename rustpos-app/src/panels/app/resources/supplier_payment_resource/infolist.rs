//! What the view action of a payment shows.

use admin::prelude::*;

use super::{attachment_link, status_label};
use crate::models::purchasing::SupplierPayment;
use crate::panels::app::support::currency_code;
use crate::support::json::values;

pub fn infolist() -> Schema {
    Schema::components([
        Section::make("Payment").columns(2).column_span_full().schema([
            TextEntry::make("payment_number"),
            TextEntry::make("supplier.name").label("Supplier"),
            TextEntry::make("branch.name").label("Branch"),
            TextEntry::make("paymentMethod.name").label("Payment method"),
            TextEntry::make("amount").money(|_: Cx| currency_code()),
            TextEntry::make("status")
                .badge()
                .format_state_using(|cx: Cx| status_label(&cx.state().text())),
            TextEntry::make("payment_date").date(),
            TextEntry::make("settled_date")
                .date()
                .placeholder("Awaiting settlement"),
            TextEntry::make("reference").placeholder("-"),
            TextEntry::make("invoice_reference").placeholder("-"),
            TextEntry::make("payee").placeholder("-"),
            TextEntry::make("bank_name").placeholder("-"),
            TextEntry::make("bank_account").placeholder("-"),
        ]),
        Section::make("Cheque")
            .visible_when(|cx: Cx| async move { cx.record::<SupplierPayment>().is_cheque().await })
            .columns(2)
            .column_span_full()
            .schema([
                TextEntry::make("cheque_number"),
                TextEntry::make("cheque_bank"),
                TextEntry::make("cheque_branch").placeholder("-"),
                TextEntry::make("cheque_date").label("Maturity date").date(),
            ]),
        Section::make("Payment method details")
            .visible_when(|cx: Cx| {
                let payment = cx.record::<SupplierPayment>();

                payment.custom_fields.as_ref().is_some_and(|fields| fields.0.filled())
            })
            .columns(2)
            .column_span_full()
            .schema(custom_entries),
        Section::make("Evidence and audit")
            .columns(2)
            .column_span_full()
            .schema([
                TextEntry::make("status_reason").placeholder("-"),
                TextEntry::make("notes").placeholder("-"),
                TextEntry::make("attachment_path")
                    .label("Payment evidence")
                    .format_state_using(|cx: Cx| async move { attachment_link(Some(&cx.state().text())).await })
                    .placeholder("No evidence attached"),
                TextEntry::make("creator.name").label("Recorded by"),
                TextEntry::make("created_at").date_time(),
                TextEntry::make("updater.name").label("Last updated by"),
                TextEntry::make("updated_at").date_time(),
            ]),
    ])
}

/// One entry for each value that the payment has of its method's own fields.
async fn custom_entries(cx: Cx) -> laravel::Result<Vec<Component>> {
    let payment = cx.record::<SupplierPayment>();
    let method = crate::models::lookups::PaymentMethod::scoped()
        .await?
        .find(payment.payment_method_id)
        .await?;
    let definitions = method.and_then(|method| method.fields);
    let definitions = definitions
        .as_ref()
        .and_then(|fields| values(&fields.0))
        .unwrap_or_default();
    let stored = payment.custom_fields.as_ref().and_then(|fields| fields.0.as_object());

    Ok(stored
        .into_iter()
        .flatten()
        .map(|(key, value)| {
            let field = definitions.iter().rev().find(|field| field["key"].text() == *key);
            let label = field.and_then(|field| field["label"].as_str());
            let label = label.map_or_else(|| key.replace('_', " "), str::to_owned);
            let entry = TextEntry::make(format!("custom_fields.{key}"))
                .label(label)
                .state(value.clone())
                .placeholder("-");

            match field.is_some_and(|field| field["type"] == "file") {
                true => {
                    entry.format_state_using(|cx: Cx| async move { attachment_link(Some(&cx.state().text())).await })
                }
                false => entry,
            }
        })
        .collect())
}
