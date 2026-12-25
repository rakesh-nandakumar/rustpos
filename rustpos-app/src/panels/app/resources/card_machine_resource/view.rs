//! `ViewCardMachine`'s infolist: what the machine is expected to hold, what has built up since it
//! was last settled, and that settlement.

use admin::prelude::*;

use crate::models::User;
use crate::models::sales::{CardMachine, CardMachineSettlement};
use crate::panels::app::support::currency_code;
use crate::services::card_machine_service::{self, SinceSettlement};
use crate::support::{php, reason_options};

pub async fn infolist(cx: &Cx) -> laravel::Result<Schema> {
    let pending = card_machine_service::since_last_settlement(&cx.record::<CardMachine>()).await?;
    let last = match &pending.last {
        Some(last) => last_settlement(last).await?,
        None => Vec::new(),
    };

    Ok(Schema::components([
        Section::make(())
            .schema([
                TextEntry::make("identifier"),
                TextEntry::make("name"),
                TextEntry::make("branch.name").label("Branch").placeholder("—"),
                TextEntry::make("provider").label("Bank / provider").placeholder("—"),
                TextEntry::make("terminal_id")
                    .label("Terminal ID (TID)")
                    .placeholder("—"),
                TextEntry::make("merchant_id")
                    .label("Merchant ID (MID)")
                    .placeholder("—"),
                IconEntry::make("is_active").label("Active").boolean(),
                TextEntry::make("notes")
                    .column_span_full()
                    .visible_when(|cx: Cx| async move {
                        let notes = cx.record::<CardMachine>().notes.clone();

                        Ok(notes.is_some_and(|notes| !notes.trim().is_empty()))
                    }),
            ])
            .columns(4)
            .column_span_full(),
        Grid::make(json!({ "default": 1, "lg": 2 })).column_span_full().schema([
            waiting(&pending),
            Section::make("Last settlement")
                .visible_when(pending.last.is_some())
                .schema(last),
        ]),
    ]))
}

fn money(name: &str, label: impl Into<String>, amount: f64) -> Component {
    TextEntry::make(name)
        .label(label.into())
        .state(amount)
        .money(|_: Cx| currency_code())
        .inline_label()
}

fn waiting(pending: &SinceSettlement) -> Component {
    let since = match &pending.last {
        Some(last) => format!(
            "Since settlement {} on {}.",
            last.settlement_number,
            last.settled_at.strftime("%d %b %Y, %H:%M")
        ),
        None => "This machine has never been settled.".to_owned(),
    };

    Section::make("Waiting to be settled").description(since).schema([
        money(
            "pending_brought_forward",
            "Left from the last settlement",
            pending.brought_forward,
        )
        .visible_when(pending.brought_forward.abs() > 0.001),
        money(
            "pending_sales",
            format!("Card sales ({})", pending.count),
            pending.sales,
        ),
        money("pending_reversals", "Payments reversed", 0.0 - pending.reversals.abs()),
        money("pending_refunds", "Card refunds", 0.0 - pending.refunds),
        money("pending_adjustments", "Adjustments", pending.adjustments)
            .visible_when(pending.adjustments.abs() > 0.001),
        money("pending_expected", "Expected balance", pending.expected)
            .weight("bold")
            .size("lg")
            .helper_text("What the next settlement should come to."),
        TextEntry::make("pending_since")
            .label("Oldest unsettled entry")
            .state(
                pending
                    .since
                    .map(|since| since.strftime("%Y-%m-%d %H:%M:%S").to_string()),
            )
            .date_format("d M Y, H:i")
            .placeholder("—")
            .inline_label(),
    ])
}

async fn last_settlement(last: &CardMachineSettlement) -> laravel::Result<Vec<Component>> {
    let variance = php::float(last.variance.clone());
    let carried = php::float(last.carried_forward.clone());
    let fee = php::float(last.fee_amount.clone());
    let color = match variance {
        variance if variance < -0.001 => "danger",
        variance if variance > 0.001 => "warning",
        _ => "success",
    };
    let outcome = if carried > 0.001 {
        "Shortfall left on the machine for the next settlement."
    } else if variance.abs() > 0.001 {
        "Written off."
    } else {
        "Balanced."
    };
    let recorded_by = match last.settled_by {
        Some(id) => User::scoped().await?.find(id).await?.map(|user| user.name),
        None => None,
    };

    Ok(vec![
        TextEntry::make("last_number")
            .label("Settlement")
            .state(last.settlement_number.clone())
            .inline_label(),
        TextEntry::make("last_batch")
            .label("Batch")
            .state(last.batch_number.clone())
            .placeholder("—")
            .inline_label(),
        money("last_expected", "Expected", php::float(last.expected_amount.clone())),
        money("last_settled", "Settled", php::float(last.settled_amount.clone())).weight("bold"),
        money("last_variance", "Variance", variance)
            .color(color)
            .helper_text(outcome),
        TextEntry::make("last_reason")
            .label("Reason")
            .state(reason_options::combine(
                last.reason.as_deref(),
                last.note.as_deref(),
                reason_options::card_machine_variance(),
            ))
            .placeholder("—")
            .inline_label(),
        money("last_fee", "Bank commission", fee).visible_when(fee > 0.0),
        money("last_net", "Net to bank", php::float(last.net_amount.clone())),
        TextEntry::make("last_by")
            .label("Recorded by")
            .state(recorded_by)
            .placeholder("—")
            .inline_label(),
    ])
}
