//! `App\Filament\Resources\ChequeResource` and its page: Cheque Details, the register of every cheque
//! written from the Cheque Writer. A cheque is not edited once written: it is reprinted, or cancelled
//! and written again.

use admin::prelude::*;

use super::cheque_account_resource::bank_groups;
use crate::models::cheques::{Cheque, ChequeAccount};
use crate::panels::app::concerns::{standard_export_actions, standard_table_defaults, table_info_box};
use crate::panels::app::exports::ChequeExporter;
use crate::panels::app::support::{currency_code, filters, tenant_url};
use crate::services::cheque_service;
use crate::support::cheque::sri_lankan_banks;

pub struct ChequeResource;

#[async_trait]
impl Resource for ChequeResource {
    fn config(&self) -> Config {
        Config {
            model: Cheque::PHP_CLASS,
            slug: "cheques",
            label: "cheque",
            plural_label: "Cheque Details",
            module: Cheque::MODULE,
            record_title: Some("cheque_number"),
            navigation: Some(Navigation {
                label: "Cheque Details",
                icon: "heroicon-o-clipboard-document-list",
                group: Some("Cheque Writer"),
                sort: 2,
                ..Navigation::default()
            }),
            exporter: Some(&ChequeExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListCheques)]
    }

    // `canCreate`, `canEdit`, `canDelete`, `canDeleteAny`: cheques are written on the Write Cheque page only.
    async fn can_create(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    /// `canView()`: whoever may see the list may open a cheque.
    async fn can_view(&self, _record: &Record) -> laravel::Result<bool> {
        self.can_view_any().await
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(infolist()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .description(table_info_box("Every cheque written here, with the total of the cheques shown. Filter by bank, account or date. A wrong cheque is cancelled and written again; supplier payments and ledgers are not changed from here.")?)
            .columns([
                TextColumn::make("cheque_number").label("Cheque no.").searchable().sortable(),
                TextColumn::make("cheque_date").label("Cheque date").date().sortable(),
                TextColumn::make("payee").label("Pay").searchable().sortable().wrap(),
                TextColumn::make("amount")
                    .money(|_: Cx| currency_code())
                    .sortable()
                    .align_end()
                    .summarize([Sum::make()
                        .label("Issued total")
                        .money(|_: Cx| currency_code())
                        .query(|_cx: Cx, query: Builder<Cheque>| async move {
                            Ok(query.filter(Cheque::status.eq(Cheque::ISSUED)))
                        })]),
                TextColumn::make("bank_key")
                    .label("Bank")
                    .format_state_using(|cx: Cx| {
                        let key = cx.state().text();
                        match key == sri_lankan_banks::OTHER {
                            true => cx.record::<Cheque>().bank_name.clone(),
                            false => sri_lankan_banks::short_name(&key).to_owned(),
                        }
                    }),
                TextColumn::make("account_number")
                    .label("Account no.")
                    .searchable()
                    .description(|cx: Cx| cx.record::<Cheque>().branch_name.clone()),
                TextColumn::make("details").searchable().placeholder("-").wrap().toggled_hidden_by_default(),
                TextColumn::make("status")
                    .badge()
                    .format_state_using(|cx: Cx| status_label(&cx.state().text()))
                    .color(|cx: Cx| if cx.state().text() == Cheque::ISSUED { "success" } else { "danger" }),
                TextColumn::make("creator.name")
                    .label("Written by")
                    .placeholder("-")
                    .toggled_hidden_by_default(),
                TextColumn::make("created_at")
                    .label("Written at")
                    .date_time()
                    .sortable()
                    .toggled_hidden_by_default(),
            ])
            .filters([
                filters::text::<Cheque>("payee", "Payee", &["payee"], Some("Payee name")),
                SelectFilter::make("bank_key").label("Bank").options(bank_groups()),
                SelectFilter::make("cheque_account_id").label("Account").options(account_options),
                SelectFilter::make("status").options(pairs(Cheque::STATUSES.iter().copied())),
                Filter::make("cheque_date")
                    .columns(2)
                    .schema([
                        DatePicker::make("from").label("Date from"),
                        DatePicker::make("to").label("Date to"),
                    ])
                    .query(|cx: Cx, query: Builder<Cheque>| async move {
                        filters::whole_days(&cx, query, "cheque_date")
                    }),
                filters::amount::<Cheque>("amount", "Amount"),
                filters::user("created_by", "creator", "Written by"),
            ])
            .header_actions(standard_export_actions(&ChequeResource))
            .record_actions([
                ViewAction::make(),
                Action::make("reprint")
                    .label("Reprint")
                    .icon("heroicon-o-printer")
                    .color("gray")
                    .visible_when(|cx: Cx| async move { cheque_service::can_print(&cx.record::<Cheque>()).await })
                    .url(|cx: Cx| async move { tenant_url(&format!("/cheques/{}/print", cx.record::<Cheque>().id)).await })
                    .open_url_in_new_tab(),
                cancel_action(),
            ])
            .default_sort_desc("id")
            .empty_state_heading("No cheques written yet")
            .empty_state_description("Cheques printed from Write Cheque are listed here."))
    }
}

/// `Cheque::STATUSES[$state]`.
fn status_label(status: &str) -> String {
    Cheque::STATUSES
        .iter()
        .find(|(key, _)| *key == status)
        .map_or_else(|| status.to_owned(), |(_, label)| (*label).to_owned())
}

/// The bank accounts, by bank, each with its label.
async fn account_options(_cx: Cx) -> laravel::Result<Value> {
    let rows = ChequeAccount::scoped()
        .await?
        .order_by(ChequeAccount::bank_name.asc())
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|account| json!([account.id, account.label()]))
        .collect())
}

/// Cancels a cheque with a reason. Its number can be used again, and it stays in the list.
fn cancel_action() -> Action {
    Action::make("cancel")
        .label("Cancel")
        .icon("heroicon-o-x-circle")
        .color("danger")
        .visible_when(|cx: Cx| async move { Ok(!cx.record::<Cheque>().is_cancelled()) })
        .authorize(|_: Cx| allows("cheque_writer.cancel"))
        .modal_heading(|cx: Cx| async move { Ok(format!("Cancel cheque {}?", cx.record::<Cheque>().cheque_number)) })
        .modal_description("It stays in the list as cancelled, and its number can be used again. If the cheque has already been handed over, ask the bank to stop it as well.")
        .modal_submit_action_label("Cancel this cheque")
        .modal_cancel_action_label("Keep it")
        .schema([TextInput::make("reason").label("Why").required().max_length(255).autofocus()])
        .success_notification_title("Cheque cancelled")
        .action(|cx: Cx| async move {
            let cheque = cx.record::<Cheque>();
            cheque_service::cancel(&cheque, &cx.data().at("reason").text()).await?;

            Ok(())
        })
}

fn infolist() -> Schema {
    Schema::components([Section::make(()).columns(2).schema([
        TextEntry::make("cheque_number").label("Cheque no."),
        TextEntry::make("status")
            .badge()
            .format_state_using(|cx: Cx| status_label(&cx.state().text()))
            .color(|cx: Cx| {
                if cx.state().text() == Cheque::ISSUED {
                    "success"
                } else {
                    "danger"
                }
            }),
        TextEntry::make("payee").label("Pay"),
        TextEntry::make("cheque_date").label("Cheque date").date(),
        TextEntry::make("amount").money(|_: Cx| currency_code()),
        TextEntry::make("amount_in_words").label("Amount in words"),
        TextEntry::make("bank_name").label("Bank"),
        TextEntry::make("branch_name").label("Branch").placeholder("-"),
        TextEntry::make("account_number").label("Account number"),
        TextEntry::make("details").label("Cheque details").placeholder("-"),
        IconEntry::make("is_account_payee").label("Account pay only").boolean(),
        IconEntry::make("is_crossed").label("Crossed").boolean(),
        TextEntry::make("creator.name").label("Written by").placeholder("-"),
        TextEntry::make("created_at").label("Written at").date_time(),
        TextEntry::make("print_count").label("Times printed"),
        TextEntry::make("last_printed_at")
            .label("Last printed")
            .date_time()
            .placeholder("-"),
        TextEntry::make("cancel_reason")
            .label("Why it was cancelled")
            .visible_when(|cx: Cx| cx.record::<Cheque>().is_cancelled()),
        TextEntry::make("canceller.name")
            .label("Cancelled by")
            .visible_when(|cx: Cx| cx.record::<Cheque>().is_cancelled())
            .placeholder("-"),
    ])])
}

pub struct ListCheques;

#[async_trait]
impl Page for ListCheques {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ChequeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            Action::make("write")
                .label("Write Cheque")
                .icon("heroicon-o-pencil-square")
                .visible_when(|_: Cx| async {
                    Ok(allows(&format!("{}.access", Cheque::MODULE)).await?
                        && allows(&format!("{}.create", Cheque::MODULE)).await?)
                })
                .url(|_: Cx| async move { Ok(format!("{}/write-cheque", admin::panel::current()?.url().await?)) }),
        ])
    }
}
