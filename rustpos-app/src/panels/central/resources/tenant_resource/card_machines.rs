//! `CardMachinesRelationManager`: a business's bank card terminals, and what each should hold by
//! its ledger. Settlements and adjustments stay with the business's users, who have the slips.

use admin::prelude::*;
use laravel::db::{self, col};
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;

use super::relations::{active_branches, audit, branch_name, owner_id};
use crate::models::central::Tenant;
use crate::models::sales::{CardMachine, CardMachineMovement};
use crate::services::document_number_service;
use crate::support::{php, shared};
use crate::tenancy::context;

const DESCRIPTION: &str = "The bank card terminals of this tenant and what each is expected to hold: card payments taken on it, less reversals, card refunds and what has been settled to the bank. Settlements and balance adjustments are recorded by the tenant's own users.";

pub struct CardMachinesRelationManager;

#[async_trait]
impl RelationManager for CardMachinesRelationManager {
    fn relationship(&self) -> &'static str {
        "cardMachines"
    }

    fn title(&self) -> &'static str {
        "Card Machines"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            TextInput::make("identifier")
                .label("Identifier")
                .disabled()
                .placeholder("Generated automatically")
                .helper_text("Assigned automatically when the card machine is created."),
            TextInput::make("name")
                .required()
                .max_length(100)
                .placeholder("Front counter")
                .helper_text("What the cashier sees when asked which machine a card was paid on."),
            Select::make("branch_id")
                .label("Branch")
                .required()
                .options(|cx: Cx| async move { active_branches(owner_id(&cx)).await })
                .helper_text("The branch whose tills use this machine. Only active branches are listed.")
                .searchable(),
            TextInput::make("provider")
                .label("Bank / provider")
                .max_length(100)
                .placeholder("Commercial Bank"),
            TextInput::make("terminal_id")
                .label("Terminal ID (TID)")
                .max_length(50)
                .helper_text("Printed on every slip — matches a settlement to this machine."),
            TextInput::make("merchant_id").label("Merchant ID (MID)").max_length(50),
            Textarea::make("notes").max_length(500).rows(2).column_span_full(),
            Toggle::make("is_active")
                .label("Active")
                .default(true)
                .helper_text("ON: cashiers can pick this machine for a card payment. OFF: it is no longer offered; its balance and history stay."),
            Toggle::make("is_ta_machine")
                .label("Archive machine")
                .default(false)
                .helper_text("ON: a POS sale paid on this machine is automatically added to Archived Invoices and left out of normal invoice lists and reports."),
        ])
        .columns(2))
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table> {
        // The landlord has no currency of its own: the balances are in the business's.
        let currency = match cx.find_record::<Tenant>() {
            Some(tenant) => currency_of(&tenant).await?,
            None => "LKR".to_owned(),
        };

        Ok(Table::new()
            .description(DESCRIPTION)
            .columns([
                TextColumn::make("identifier").searchable().sortable(),
                TextColumn::make("name")
                    .searchable()
                    .description(|cx: Cx| cx.record::<CardMachine>().provider.clone()),
                TextColumn::make("branch.name").label("Branch").placeholder("—"),
                TextColumn::make("terminal_id").label("TID").placeholder("—").searchable(),
                TextColumn::make("merchant_id").label("MID").placeholder("—").toggleable(),
                TextColumn::make("expected_balance")
                    .label("Expected balance")
                    .state(|cx: Cx| async move {
                        Ok(expected_balance(&cx.record::<CardMachine>()).await?.to_string())
                    })
                    .money(currency)
                    .sortable_using(by_balance)
                    .weight("bold"),
                TextColumn::make("last_settled_at")
                    .label("Last settled")
                    .state(|cx: Cx| async move { last_settled(&cx.record::<CardMachine>()).await })
                    .date_format("d M Y, H:i")
                    .placeholder("Never")
                    .sortable_using(by_last_settlement),
                IconColumn::make("is_ta_machine").label("Archive").boolean().toggleable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .filters([
                SelectFilter::make("branch_id")
                    .label("Branch")
                    .relationship("branch", "name")
                    .searchable()
                    .preload(),
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("is_ta_machine").label("Archived-invoice machine"),
            ])
            .default_sort("name")
            .header_actions([CreateAction::make()
                .mutate_data_using(|cx| async move {
                    let number = document_number_service::next("card_machine");
                    let identifier = context::current()
                        .run_for_tenant(cx.record::<Tenant>(), number)
                        .await?;
                    let mut data = cx.data().clone();
                    data["identifier"] = identifier.into();

                    Ok(data)
                })
                .after(|cx| async move { record(&cx.record::<CardMachine>(), "card_machine.created").await })])
            .record_actions([
                EditAction::make()
                    .after(|cx| async move { record(&cx.record::<CardMachine>(), "card_machine.updated").await }),
                DeleteAction::make()
                    .before(|cx| async move {
                        // Money that the bank hasn't settled can't just leave the books.
                        let balance = expected_balance(&cx.record::<CardMachine>()).await?;
                        if php::float(balance).abs() <= 0.001 {
                            return Ok(());
                        }
                        Notification::make()
                            .title("This card machine still has an expected balance.")
                            .body("It must be settled (or adjusted to nothing) in the tenant's Card Machines before it is deleted — or switch it off instead.".to_owned())
                            .danger()
                            .send(&cx);

                        Err(cx.halt())
                    })
                    .after(|cx| async move { record(&cx.record::<CardMachine>(), "card_machine.deleted").await }),
            ]))
    }
}

async fn currency_of(tenant: &Tenant) -> laravel::Result<String> {
    let code = tenant.setting("locale.currency").await?;
    let code = code.as_str().map(str::trim).filter(|code| !code.is_empty());

    Ok(code.map_or_else(|| "LKR".to_owned(), str::to_uppercase))
}

/// Everything booked on the machine, less everything taken off it.
async fn expected_balance(machine: &CardMachine) -> laravel::Result<Decimal> {
    let movements = shared::table("card_machine_movements").filter(col("card_machine_id").eq(machine.id));
    let taken_on = movements
        .clone()
        .filter(col("type").eq(CardMachineMovement::IN))
        .sum::<Decimal>("amount")
        .await?;
    let taken_off = movements
        .filter(col("type").ne(CardMachineMovement::IN))
        .sum::<Decimal>("amount")
        .await?;

    Ok((taken_on.unwrap_or_default() - taken_off.unwrap_or_default()).round(2))
}

fn by_balance(cx: Cx, query: Builder<CardMachine>) -> Builder<CardMachine> {
    let incoming = CardMachineMovement::IN;
    let balance = shared::table("card_machine_movements")
        .select([db::raw!(
            "COALESCE(SUM(CASE WHEN type = {incoming} THEN amount ELSE -amount END), 0)"
        )])
        .filter(col("card_machine_movements.card_machine_id").eq(col("card_machines.id")));

    query.order_by(db::expr(balance).order(direction(&cx)))
}

async fn last_settled(machine: &CardMachine) -> laravel::Result<Option<String>> {
    let at = shared::table("card_machine_settlements")
        .filter(col("card_machine_id").eq(machine.id))
        .max::<DateTime>("settled_at")
        .await?;

    Ok(at.map(|at| at.strftime("%Y-%m-%d %H:%M:%S").to_string()))
}

fn by_last_settlement(cx: Cx, query: Builder<CardMachine>) -> Builder<CardMachine> {
    let latest = shared::table("card_machine_settlements")
        .select([col("settled_at").max()])
        .filter(col("card_machine_settlements.card_machine_id").eq(col("card_machines.id")));

    query.order_by(db::expr(latest).order(direction(&cx)))
}

async fn record(machine: &CardMachine, action: &str) -> laravel::Result<()> {
    let verb = match action {
        "card_machine.created" => "Created",
        "card_machine.deleted" => "Deleted",
        _ => "Updated",
    };
    let details = json!({
        "name": machine.name,
        "identifier": machine.identifier,
        "branch": branch_name(machine.branch_id).await?,
        "description": format!("{verb} card machine \"{}\".", machine.name),
    });

    audit(machine.tenant_id.unwrap_or_default(), action, machine, details).await
}
