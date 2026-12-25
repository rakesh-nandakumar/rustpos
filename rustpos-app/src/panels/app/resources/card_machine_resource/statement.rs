//! `MovementsRelationManager` and `SettlementsRelationManager`: a machine's statement and its
//! settlements. Both are read-only: the ledger is only ever added to.

use admin::prelude::*;

use super::CardMachineResource;
use crate::models::sales::{CardMachineMovement, CardMachineSettlement, Invoice};
use crate::panels::app::support::{currency_code, filters};
use crate::support::{php, reason_options};
use crate::tenancy::scope::Without;

fn owner_id(cx: &Cx) -> u64 {
    cx.any_record().and_then(|record| record.key().id()).unwrap_or_default()
}

pub struct MovementsRelationManager;

#[async_trait]
impl RelationManager for MovementsRelationManager {
    fn relationship(&self) -> &'static str {
        "movements"
    }

    fn title(&self) -> &'static str {
        "Statement"
    }

    async fn can_view_for_record(&self, owner: &Record, page: PageKind) -> laravel::Result<bool> {
        Ok(page == PageKind::ViewRecord && CardMachineResource.can_view(owner).await?)
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table> {
        let machine = owner_id(cx);

        Ok(Table::new()
            .query(move |_| async move {
                let movements = CardMachineMovement::scoped().await?;

                Ok(movements
                    .filter(CardMachineMovement::card_machine_id.eq(machine))
                    .into())
            })
            .computed(
                "balance_after",
                format!(
                    "SELECT SUM(CASE WHEN m2.type = '{}' THEN m2.amount ELSE -m2.amount END) FROM card_machine_movements AS m2 WHERE m2.card_machine_id = card_machine_movements.card_machine_id AND m2.id <= card_machine_movements.id",
                    CardMachineMovement::IN
                ),
            )
            .with(["creator"])
            .default_sort_desc("id")
            .empty_state_heading("Nothing on this machine yet")
            .empty_state_description("Card payments taken on it at the till, card refunds, settlements and adjustments appear here.")
            .columns([
                TextColumn::make("created_at").label("When").date_format("d M Y, H:i").sortable(),
                TextColumn::make("source")
                    .label("Entry")
                    .badge()
                    .format_state_using(|cx: Cx| entry_label(&cx.record::<CardMachineMovement>()))
                    .color(|cx: Cx| entry_color(&cx.record::<CardMachineMovement>().source)),
                TextColumn::make("note")
                    .label("Details")
                    .wrap()
                    .description(|cx: Cx| async move { Ok(cx.record::<CardMachineMovement>().reference.clone()) })
                    .url(|cx: Cx| async move { invoice_url(&cx.record::<CardMachineMovement>()).await })
                    .placeholder("—"),
                TextColumn::make("in")
                    .label("In")
                    .state(|cx: Cx| amount_if(&cx.record::<CardMachineMovement>(), CardMachineMovement::IN))
                    .money(|_: Cx| currency_code())
                    .color("success")
                    .placeholder(""),
                TextColumn::make("out")
                    .label("Out")
                    .state(|cx: Cx| amount_if(&cx.record::<CardMachineMovement>(), CardMachineMovement::OUT))
                    .money(|_: Cx| currency_code())
                    .color("danger")
                    .placeholder(""),
                TextColumn::make("balance_after")
                    .label("Balance")
                    .money(|_: Cx| currency_code())
                    .weight("bold"),
                TextColumn::make("creator.name").label("By").placeholder("—").toggleable(),
            ])
            .filters([
                SelectFilter::make("source")
                    .label("Entry")
                    .options(pairs(CardMachineMovement::SOURCE_LABELS.iter().copied())),
                filters::date::<CardMachineMovement>("created_at", "Date range"),
                filters::user("created_by", "creator", "Done by"),
            ]))
    }
}

fn entry_label(movement: &CardMachineMovement) -> String {
    if movement.source == CardMachineMovement::SOURCE_REFUND && movement.r#type == CardMachineMovement::IN {
        return "Card refund reversed".to_owned();
    }
    let known = CardMachineMovement::SOURCE_LABELS
        .iter()
        .find(|(source, _)| *source == movement.source);

    known.map_or_else(|| movement.source.clone(), |(_, label)| (*label).to_owned())
}

fn entry_color(source: &str) -> &'static str {
    match source {
        CardMachineMovement::SOURCE_SALE => "success",
        CardMachineMovement::SOURCE_SETTLEMENT => "info",
        CardMachineMovement::SOURCE_VARIANCE | CardMachineMovement::SOURCE_REVERSAL => "danger",
        _ => "gray",
    }
}

fn amount_if(movement: &CardMachineMovement, direction: &str) -> Option<f64> {
    (movement.r#type == direction).then(|| php::float(movement.amount.clone()))
}

/// The invoice behind a movement, when the viewer's scopes still show it.
async fn invoice_url(movement: &CardMachineMovement) -> laravel::Result<Option<String>> {
    let Some(id) = movement.invoice_id else {
        return Ok(None);
    };
    if Invoice::scoped().await?.find(id).await?.is_none() {
        return Ok(None);
    }

    admin::panel::page_url(&format!("invoices/{id}")).await.map(Some)
}

pub struct SettlementsRelationManager;

#[async_trait]
impl RelationManager for SettlementsRelationManager {
    fn relationship(&self) -> &'static str {
        "settlements"
    }

    fn title(&self) -> &'static str {
        "Settlements"
    }

    async fn can_view_for_record(&self, owner: &Record, page: PageKind) -> laravel::Result<bool> {
        Ok(page == PageKind::ViewRecord && CardMachineResource.can_view(owner).await?)
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table> {
        let machine = owner_id(cx);

        Ok(Table::new()
            // The machine is the scope here: its settlements follow it whatever branch the viewer
            // has pinned.
            .query(move |_| async move {
                let settlements = CardMachineSettlement::scoped_without(Without {
                    branch: true,
                    ..Without::default()
                })
                .await?;

                Ok(settlements
                    .filter(CardMachineSettlement::card_machine_id.eq(machine))
                    .into())
            })
            .with(["settledBy"])
            .default_sort_desc("id")
            .empty_state_heading("No settlements yet")
            .empty_state_description("Use \"Record settlement\" when the machine's batch is settled to the bank.")
            .columns([
                TextColumn::make("settlement_number").label("Settlement").searchable(),
                TextColumn::make("settled_at")
                    .label("Settled on")
                    .date_format("d M Y, H:i")
                    .sortable(),
                TextColumn::make("batch_number").label("Batch").placeholder("—"),
                TextColumn::make("expected_amount")
                    .label("Expected")
                    .money(|_: Cx| currency_code()),
                TextColumn::make("settled_amount")
                    .label("Settled")
                    .money(|_: Cx| currency_code())
                    .weight("bold"),
                TextColumn::make("variance")
                    .money(|_: Cx| currency_code())
                    .color(|cx: Cx| {
                        let variance = php::float(cx.record::<CardMachineSettlement>().variance.clone());

                        match variance {
                            variance if variance < -0.001 => "danger",
                            variance if variance > 0.001 => "warning",
                            _ => "success",
                        }
                    })
                    .description(|cx: Cx| {
                        let carried = php::float(cx.record::<CardMachineSettlement>().carried_forward.clone());

                        (carried > 0.001).then_some("Carried forward")
                    }),
                TextColumn::make("reason")
                    .label("Reason")
                    .state(|cx: Cx| {
                        let settlement = cx.record::<CardMachineSettlement>();

                        reason_options::combine(
                            settlement.reason.as_deref(),
                            settlement.note.as_deref(),
                            reason_options::card_machine_variance(),
                        )
                    })
                    .wrap()
                    .placeholder("—"),
                TextColumn::make("fee_amount")
                    .label("Commission")
                    .money(|_: Cx| currency_code())
                    .toggleable(),
                TextColumn::make("net_amount")
                    .label("Net to bank")
                    .money(|_: Cx| currency_code())
                    .toggleable(),
                TextColumn::make("bank_reference")
                    .label("Bank ref.")
                    .placeholder("—")
                    .toggled_hidden_by_default(),
                TextColumn::make("settledBy.name")
                    .label("By")
                    .placeholder("—")
                    .toggleable(),
            ])
            .filters([
                filters::date::<CardMachineSettlement>("settled_at", "Date range"),
                filters::user("settled_by", "settledBy", "Settled by"),
                filters::toggle(
                    "has_variance",
                    "With a difference",
                    |query: Builder<CardMachineSettlement>| {
                        query.filter(CardMachineSettlement::variance.ne(laravel::numeric::Decimal::from(0)))
                    },
                ),
            ]))
    }
}
