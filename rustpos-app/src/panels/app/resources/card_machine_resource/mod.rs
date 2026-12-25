//! `App\Filament\Resources\CardMachineResource` and its pages. `CardMachineService` works out and
//! writes every figure; the screens only ask it.

mod statement;
mod view;

use admin::prelude::*;

use self::statement::{MovementsRelationManager, SettlementsRelationManager};
use crate::models::Branch;
use crate::models::sales::{CardMachine, CardMachineMovement};
use crate::panels::app::concerns::{
    changes, standard_export_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::exports::CardMachineExporter;
use crate::panels::app::support::{currency_code, selects};
use crate::services::{audit_log, card_machine_service};
use crate::support::reason_options::{self, Options};
use crate::support::{clock, exceptions, php};
use crate::tenancy::context;

pub struct CardMachineResource;

#[async_trait]
impl Resource for CardMachineResource {
    fn config(&self) -> Config {
        Config {
            model: CardMachine::PHP_CLASS,
            slug: "card-machines",
            label: "Card Machine",
            plural_label: "Card Machines",
            module: "pos_card_machines",
            record_title: Some("name"),
            navigation: Some(Navigation {
                label: "Card Machines",
                icon: "heroicon-o-credit-card",
                group: Some("Point of Sale"),
                sort: 11,
                ..Navigation::default()
            }),
            exporter: Some(&CardMachineExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListCardMachines),
            route("create", "/create", &CreateCardMachine),
            route("view", "/{record}", &ViewCardMachine),
            route("edit", "/{record}/edit", &EditCardMachine),
        ]
    }

    fn relations(&self) -> Vec<&'static dyn RelationManager> {
        vec![&MovementsRelationManager, &SettlementsRelationManager]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Card machine")
            .description("A card machine is a bank card terminal at the counter. Once a branch has one, every card payment at its tills names the machine it was taken on, so each machine's takings can be checked against what the bank settles.")
            .schema([
                TextInput::make("identifier")
                    .label("Identifier")
                    .disabled()
                    .dehydrated_when(false)
                    .placeholder("Generated automatically")
                    .helper_text("A short code for this machine in reports. Assigned when the machine is saved."),
                TextInput::make("name")
                    .required()
                    .max_length(100)
                    .placeholder("Front counter")
                    .helper_text("What the cashier sees when asked which machine a card was paid on."),
                selects::relation_select("branch_id", "branch", "name")
                    .relationship_query::<Branch, _>(|_: Cx, query: Builder<Branch>| {
                        query.filter(Branch::is_active.eq(true))
                    })
                    .label("Branch")
                    .required()
                    .helper_text("The branch whose tills use this machine."),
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
            ])
            .columns(2)]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&CardMachineResource, &cx).await })
            .empty_state_heading("No card machines yet")
            .empty_state_description("Add the bank card terminals at your counters. Until a branch has one, card payments there are taken without naming a machine.")
            .description(table_info_box("The card terminals at your branches and what each is expected to hold: every card payment taken on it, less payments reversed, card refunds and what has been settled to the bank. Click a machine for its statement and settlements, to record a settlement or to adjust its balance.")?)
            .computed(
                "expected_balance",
                format!(
                    "SELECT COALESCE(SUM(CASE WHEN type = '{}' THEN amount ELSE -amount END), 0) FROM card_machine_movements WHERE card_machine_movements.card_machine_id = card_machines.id",
                    CardMachineMovement::IN
                ),
            )
            .computed(
                "last_settled_at",
                "SELECT MAX(settled_at) FROM card_machine_settlements WHERE card_machine_settlements.card_machine_id = card_machines.id",
            )
            .columns([
                TextColumn::make("identifier").searchable().sortable(),
                TextColumn::make("name")
                    .searchable()
                    .sortable()
                    .description(|cx: Cx| async move { Ok(cx.record::<CardMachine>().provider.clone()) }),
                TextColumn::make("branch.name").label("Branch").placeholder("—"),
                TextColumn::make("terminal_id").label("TID").placeholder("—").toggleable(),
                TextColumn::make("expected_balance")
                    .label("Expected balance")
                    .money(|_: Cx| currency_code())
                    .sortable()
                    .weight("bold"),
                TextColumn::make("last_settled_at")
                    .label("Last settled")
                    .date_format("d M Y, H:i")
                    .placeholder("Never")
                    .sortable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .default_sort("name")
            .filters([
                SelectFilter::make("branch_id").label("Branch").relationship("branch", "name"),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .header_actions(standard_export_actions(&CardMachineResource))
            .record_actions([settle_action(), EditAction::make(), delete_action()]))
    }
}

async fn expected(cx: &Cx) -> laravel::Result<f64> {
    card_machine_service::expected_balance(cx.record::<CardMachine>().id, None).await
}

/// `Perm::can('pos_card_machines', $action) && ! $record->trashed()`.
async fn may(cx: &Cx, action: &str) -> laravel::Result<bool> {
    Ok(allows(&format!("pos_card_machines.{action}")).await? && cx.record::<CardMachine>().deleted_at.is_none())
}

fn delete_action() -> Action {
    DeleteAction::make().before(|cx: Cx| async move {
        // A machine still holding money the bank has not settled cannot leave the books.
        if expected(&cx).await?.abs() > 0.001 {
            Notification::make()
                .title("Settle this machine first")
                .body("It still has an expected balance. Record its settlement (or adjust it to nothing) before deleting it — or switch it off instead.".to_owned())
                .danger()
                .send(&cx);

            return Err(cx.halt());
        }
        let machine = cx.record::<CardMachine>();
        let context = json!({
            "name": machine.name,
            "description": format!("Deleted card machine \"{}\".", machine.name),
        });
        audit_log::record("card_machine.deleted", &*machine, context).await?;

        Ok(())
    })
}

fn options(list: &'static Options) -> Value {
    pairs(list.iter().copied())
}

fn reason_is_other(cx: &Cx) -> bool {
    cx.get("reason") == reason_options::OTHER
}

fn note_field() -> Component {
    Textarea::make("note")
        .label(|cx: Cx| async move {
            Ok(if reason_is_other(&cx) {
                "Describe the reason"
            } else {
                "Note"
            })
        })
        .required_when(|cx: Cx| async move { Ok(reason_is_other(&cx)) })
        .max_length(500)
        .rows(2)
}

/// The amount typed, when it is a number.
fn typed_amount(cx: &Cx) -> Option<f64> {
    let value = cx.get("settled_amount");

    php::is_numeric(&value.text()).then(|| php::round(value.float(), 2))
}

async fn differs(cx: Cx) -> laravel::Result<bool> {
    match typed_amount(&cx) {
        Some(typed) => Ok((typed - expected(&cx).await?).abs() > 0.001),
        None => Ok(false),
    }
}

/// "Settle": a batch settled to the bank (or money withdrawn) off the machine, against what it was
/// expected to hold.
fn settle_action() -> Action {
    Action::make("settle")
        .label("Settle")
        .icon("heroicon-o-building-library")
        .color("success")
        .visible_when(|cx: Cx| async move { may(&cx, "settle").await })
        .modal_heading(|cx: Cx| async move { Ok(format!("Settle {}", cx.record::<CardMachine>().name)) })
        .modal_description("Record a batch settled to the bank, or money withdrawn off this machine. Enter the total from the terminal's settlement slip; any difference from the expected balance needs a reason.")
        .modal_submit_action_label("Record settlement")
        .fill_form(|cx: Cx| async move {
            let expected = expected(&cx).await?;

            Ok(json!({
                "settled_amount": php::number_format_with(expected.max(0.0), 2, ".", ""),
                "settled_at": clock::now().strftime("%Y-%m-%d %H:%M:%S").to_string(),
            }))
        })
        .schema([
            Text::make(|cx: Cx| async move {
                let expected = expected(&cx).await?;

                Ok(format!(
                    "Expected balance: {}",
                    admin::format::money(expected, &currency_code().await?)
                ))
            })
            .weight("bold"),
            TextInput::make("settled_amount")
                .label("Settled amount")
                .helper_text("The total the terminal / bank settled.")
                .numeric()
                .min_value(0)
                .required()
                .live_on_blur(),
            Select::make("reason")
                .label("Reason for the difference")
                .options(options(reason_options::card_machine_variance()))
                .visible_when(differs)
                .required_when(differs)
                .live(),
            Toggle::make("carry_forward")
                .label("Leave the shortfall on the machine for the next settlement")
                .helper_text("Use this when the missing amount will be in the next batch (a sale after the cut-off). Otherwise it is written off as a variance.")
                .visible_when(|cx: Cx| async move {
                    match typed_amount(&cx) {
                        Some(typed) => Ok(typed < expected(&cx).await? - 0.001),
                        None => Ok(false),
                    }
                }),
            note_field(),
            TextInput::make("batch_number").label("Batch number").max_length(50),
            TextInput::make("fee_amount")
                .label("Bank commission (optional)")
                .helper_text("The bank's charge (MDR) taken off the settlement. It does not change the machine's balance.")
                .numeric()
                .min_value(0),
            TextInput::make("bank_reference").label("Bank reference").max_length(100),
            DateTimePicker::make("settled_at")
                .label("Settled on")
                .required()
                .max_date(|_: Cx| format!("{} 23:59:59", clock::today())),
        ])
        .action(|cx: Cx| async move {
            let machine = cx.record::<CardMachine>();
            let settlement = match card_machine_service::settle(&machine, &cx.data()).await {
                Ok(settlement) => settlement,
                Err(error) => return Err(on_field(error, "settled_amount")),
            };
            let variance = php::float(settlement.variance.clone());
            let body = if variance.abs() > 0.001 {
                let left = match php::float(settlement.carried_forward.clone()) > 0.0 {
                    true => " left on the machine for the next settlement.",
                    false => " written off.",
                };
                format!("Difference of {}{left}", php::number_format(variance, 2))
            } else {
                "The machine balanced.".to_owned()
            };
            Notification::make()
                .title(format!("Settlement {} recorded", settlement.settlement_number))
                .body(body)
                .success()
                .send(&cx);

            Ok(())
        })
}

/// `catch (RuntimeException $e)`: the service's message goes under the modal's field.
fn on_field(error: laravel::Error, field: &str) -> laravel::Error {
    match exceptions::is(&error, "RuntimeException") {
        true => exceptions::invalid(format!("mountedActions.0.data.{field}"), error.to_string()),
        false => error,
    }
}

/// "Adjust balance": a correction by hand, always with a reason.
fn adjust_action() -> Action {
    Action::make("adjust")
        .label("Adjust balance")
        .icon("heroicon-o-adjustments-horizontal")
        .color("gray")
        .visible_when(|cx: Cx| async move { may(&cx, "adjust").await })
        .modal_heading(|cx: Cx| async move { Ok(format!("Adjust {}", cx.record::<CardMachine>().name)) })
        .modal_description("Correct what this machine is expected to hold — for a card sale taken on the terminal but never rung through the POS, one voided on the terminal, or one recorded on the wrong machine.")
        .schema([
            Select::make("direction")
                .label("Adjustment")
                .options(pairs([
                    (CardMachineMovement::IN, "Add to the machine"),
                    (CardMachineMovement::OUT, "Take off the machine"),
                ]))
                .required(),
            TextInput::make("amount").numeric().min_value(0.01).required(),
            Select::make("reason")
                .options(options(reason_options::card_machine_adjustment()))
                .required()
                .live(),
            note_field(),
        ])
        .action(|cx: Cx| async move {
            let machine = cx.record::<CardMachine>();
            let data = cx.data();
            let text = |field: &str| data.get(field).filter(|value| !value.is_null()).map(|value| value.filled_text().unwrap_or_default());
            let outcome = card_machine_service::adjust(
                &machine,
                &text("direction").unwrap_or_default(),
                crate::support::mixed::float(&data["amount"]),
                text("reason").as_deref(),
                text("note").as_deref(),
            )
            .await;
            if let Err(error) = outcome {
                return Err(on_field(error, "amount"));
            }
            Notification::make().title("Balance adjusted").success().send(&cx);

            Ok(())
        })
}

struct ListCardMachines;

#[async_trait]
impl Page for ListCardMachines {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CardMachineResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make().label("New card machine")])
    }
}

struct CreateCardMachine;

#[async_trait]
impl Page for CreateCardMachine {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CardMachineResource)
    }

    async fn mutate_form_data_before_create(&self, _cx: &Cx, mut data: Value) -> laravel::Result<Value> {
        assert_branch_accessible(&data).await?;
        // The model issues the identifier.
        if let Some(data) = data.as_object_mut() {
            data.remove("identifier");
        }

        Ok(data)
    }

    async fn after_create(&self, cx: &Cx) -> laravel::Result<()> {
        let machine = cx.record::<CardMachine>();
        let branch = match machine.branch_id {
            Some(id) => Branch::scoped().await?.find(id).await?.map(|branch| branch.name),
            None => None,
        };
        let context = json!({
            "name": machine.name,
            "identifier": machine.identifier,
            "branch": branch,
            "description": format!("Created card machine \"{}\".", machine.name),
        });
        audit_log::record("card_machine.created", &*machine, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        view_url(cx).await
    }
}

async fn assert_branch_accessible(data: &Value) -> laravel::Result<()> {
    if let Some(branch) = data["branch_id"].id() {
        laravel::abort_unless(context::current().can_access_branch(branch).await?, 403)?;
    }

    Ok(())
}

async fn view_url(cx: &Cx) -> laravel::Result<Option<String>> {
    CardMachineResource
        .url("view", cx.any_record().as_ref())
        .await
        .map(Some)
}

struct EditCardMachine;

#[async_trait]
impl Page for EditCardMachine {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CardMachineResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        assert_branch_accessible(&data).await?;
        cx.keep("originalAttributes", only(&cx.record::<CardMachine>()));
        // PHP compares strictly with the value as the form gave it, before any cast.
        cx.keep("savedBranch", data["branch_id"].clone());

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let machine = cx.record::<CardMachine>();
        let fields = [
            "name",
            "branch_id",
            "provider",
            "terminal_id",
            "merchant_id",
            "is_active",
        ];
        let mut saved = only(&machine);
        saved["branch_id"] = cx.kept("savedBranch");
        let (changed, changes) = changes(&cx.kept("originalAttributes"), &saved, &fields);
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let context = json!({
            "name": machine.name,
            "changed": changed,
            "changes": changes,
            "description": format!("Updated card machine \"{}\"{list}.", machine.name),
        });
        audit_log::record("card_machine.updated", &*machine, context).await?;

        Ok(())
    }

    async fn redirect_url(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        view_url(cx).await
    }
}

fn only(machine: &CardMachine) -> Value {
    json!({
        "name": machine.name,
        "branch_id": machine.branch_id,
        "provider": machine.provider,
        "terminal_id": machine.terminal_id,
        "merchant_id": machine.merchant_id,
        "is_active": machine.is_active,
    })
}

struct ViewCardMachine;

#[async_trait]
impl Page for ViewCardMachine {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CardMachineResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![settle_action(), adjust_action(), EditAction::make()])
    }

    async fn infolist(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        view::infolist(cx).await.map(Some)
    }
}
