//! `App\Filament\Resources\ChequeAccountResource` and its page: the bank accounts that cheques are
//! written on. An account that has cheques is switched off, not deleted.

use std::collections::BTreeSet;

use admin::prelude::*;

use crate::models::cheques::{Cheque, ChequeAccount};
use crate::panels::app::concerns::{standard_table_defaults, table_info_box};
use crate::services::{audit_log, cheque_leaf, cheque_service};
use crate::support::cheque::sri_lankan_banks;

pub struct ChequeAccountResource;

#[async_trait]
impl Resource for ChequeAccountResource {
    fn config(&self) -> Config {
        Config {
            model: ChequeAccount::PHP_CLASS,
            slug: "cheque-accounts",
            label: "bank account",
            plural_label: "Bank Accounts",
            module: ChequeAccount::MODULE,
            record_title: Some("account_number"),
            navigation: Some(Navigation {
                label: "Bank Accounts",
                icon: "heroicon-o-building-library",
                group: Some("Cheque Writer"),
                sort: 3,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ManageChequeAccounts)]
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            Select::make("bank_key")
                .label("Bank")
                .required()
                .live()
                .options(bank_groups())
                .after_state_updated(|cx: Cx| async move {
                    let century = sri_lankan_banks::layout(&cx.state().text())["century"].clone();
                    cx.set("century_printed", century);

                    Ok(())
                })
                .column_span_full(),
            TextInput::make("bank_name")
                .label("Name of the bank")
                .max_length(100)
                .column_span_full()
                .visible_when(|cx: Cx| cx.get("bank_key") == sri_lankan_banks::OTHER)
                .required_when(|cx: Cx| cx.get("bank_key") == sri_lankan_banks::OTHER),
            TextInput::make("account_number").label("Account number").required().max_length(40),
            TextInput::make("branch_name").label("Branch").max_length(100),
            TextInput::make("account_name").label("Account name").max_length(100),
            TextInput::make("last_cheque_number")
                .label("Last cheque number used")
                .rules("digits_between:1,12")
                .helper_text("The next cheque is numbered from here. Change it when you start a new cheque book."),
            Textarea::make("seal_text")
                .label("Company seal")
                .rows(3)
                .max_length(200)
                .column_span_full()
                .placeholder(|_cx: Cx| async move { cheque_leaf::default_seal().await })
                .helper_text("Printed above the signature when Company Seal is ticked. Up to four lines."),
            Toggle::make("century_printed")
                .label("The leaf already has “20” printed in the year boxes")
                .column_span_full()
                .helper_text("Then only the last two figures of the year are printed. Look at a leaf to be sure: banks change them."),
            Toggle::make("is_active").label("Active").default(true),
        ])
        .columns(2))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .description(table_info_box("The accounts your cheques are drawn on. The bank decides where each part is printed on its cheque; use Printer setup on the Write Cheque page to line it up with your printer.")?)
            .columns([
                TextColumn::make("account_number").label("Account number").searchable().sortable(),
                TextColumn::make("bank_name").label("Bank").searchable().sortable(),
                TextColumn::make("branch_name").label("Branch").searchable().placeholder("-"),
                TextColumn::make("account_name")
                    .label("Account name")
                    .searchable()
                    .placeholder("-")
                    .toggled_hidden_by_default(),
                TextColumn::make("last_cheque_number").label("Last print no.").placeholder("-"),
                TextColumn::make("cheques_count").label("Cheques written").counts("cheques").sortable(),
                IconColumn::make("is_active").label("Active").boolean(),
            ])
            .record_actions([
                EditAction::make().using(edit).fill_form(|cx: Cx| async move { Ok(edit_data(&cx)) }),
                DeleteAction::make().before(before_delete).after(deleted),
            ])
            .filters([
                SelectFilter::make("bank_name")
                    .label("Bank")
                    .options(bank_options)
                    .searchable(),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .default_sort("bank_name")
            .empty_state_heading("No bank accounts yet")
            .empty_state_description("Add the account your cheque book belongs to."))
    }
}

/// The edit form starts with the account's columns, and with the count of its cheques that the row
/// showed (PHP's `withCount`), so the form's data has `cheques_count` too.
fn edit_data(cx: &Cx) -> Value {
    let Some(record) = cx.any_record() else {
        return Value::Null;
    };
    let mut data = record.attributes();
    if let Some(admin::record::Related::Value(count)) = record.related("cheques_count") {
        data["cheques_count"] = count.clone();
    }

    data
}

/// `->using(saveAccount($record, $data))` of the edit action.
async fn edit(cx: Cx) -> laravel::Result<Option<Record>> {
    let account = cheque_service::save_account(Some(&*cx.record::<ChequeAccount>()), cx.data()).await?;

    Ok(Some(Record::new(account)))
}

/// `->using(saveAccount(new ChequeAccount, $data))` of the page's create action.
async fn create(cx: Cx) -> laravel::Result<Option<Record>> {
    let account = cheque_service::save_account(None, cx.data()).await?;

    Ok(Some(Record::new(account)))
}

/// An account that has cheques is kept: the user is told to switch it off instead.
async fn before_delete(cx: Cx) -> laravel::Result<()> {
    let account = cx.record::<ChequeAccount>();
    let written = Cheque::scoped()
        .await?
        .filter(Cheque::cheque_account_id.eq(account.id))
        .exists()
        .await?;
    if written {
        Notification::make()
            .danger()
            .title("This account has cheques written on it")
            .body("Switch it off instead, so its cheques stay in Cheque Details.".to_owned())
            .send(&cx);

        return Err(cx.cancel());
    }

    Ok(())
}

async fn deleted(cx: Cx) -> laravel::Result<()> {
    let account = cx.record::<ChequeAccount>();
    audit_log::record(
        "cheque_account.deleted",
        &*account,
        json!({ "account": account.label() }),
    )
    .await?;

    Ok(())
}

/// The bank select's options: the Central Bank's groups, each with its banks.
pub(super) fn bank_groups() -> Value {
    let groups = sri_lankan_banks::grouped_options().into_iter().map(|(label, banks)| {
        let banks: Vec<Value> = banks.into_iter().map(|(key, name)| json!([key, name])).collect();

        json!([label, banks])
    });

    groups.collect()
}

/// The banks that the accounts have, each once, in order.
async fn bank_options(_cx: Cx) -> laravel::Result<Value> {
    let rows = ChequeAccount::scoped()
        .await?
        .order_by(ChequeAccount::bank_name.asc())
        .get()
        .await?;
    let banks: BTreeSet<String> = rows.into_iter().map(|row| row.bank_name).collect();

    Ok(banks.into_iter().map(|bank| json!([bank, bank])).collect())
}

pub struct ManageChequeAccounts;

#[async_trait]
impl Page for ManageChequeAccounts {
    fn kind(&self) -> PageKind {
        PageKind::ManageRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ChequeAccountResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            Action::make("write")
                .label("Write Cheque")
                .icon("heroicon-o-pencil-square")
                .color("gray")
                .visible_when(|_: Cx| async {
                    Ok(allows(&format!("{}.access", Cheque::MODULE)).await?
                        && allows(&format!("{}.create", Cheque::MODULE)).await?)
                })
                .url(|_: Cx| async move { Ok(format!("{}/write-cheque", admin::panel::current()?.url().await?)) }),
            CreateAction::make().label("Add bank account").using(create),
        ])
    }
}
