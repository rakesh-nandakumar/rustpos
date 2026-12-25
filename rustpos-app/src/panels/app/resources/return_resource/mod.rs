//! `App\Filament\Resources\ReturnResource` and its pages. A return is booked and refunded in one
//! step, so it has no states to move through and no edit page; deleting it undoes both.

mod create;
mod form;
mod view;

use admin::prelude::*;
use laravel::model::{Model, Relation};

use crate::models::User;
use crate::models::lookups::Status;
use crate::models::returns::{ReturnDoc, ReturnItem};
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::support::{currency_code, document_number, filters, statuses, till_filter};
use crate::services::return_service;
use crate::tenancy::context;

use create::CreateReturn;
use view::ViewReturn;

pub struct ReturnResource;

#[async_trait]
impl Resource for ReturnResource {
    fn config(&self) -> Config {
        Config {
            model: ReturnDoc::PHP_CLASS,
            slug: "returns",
            label: "return doc",
            plural_label: "return docs",
            module: "isms_returns",
            record_title: Some("return_number"),
            navigation: Some(Navigation {
                label: "Returns",
                icon: "heroicon-o-arrow-uturn-left",
                group: Some("Sales"),
                sort: 40,
                ..Navigation::default()
            }),
            exporter: None,
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListReturns),
            route("create", "/create", &CreateReturn),
            route("view", "/{record}", &ViewReturn),
        ]
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_view(&self, record: &Record) -> laravel::Result<bool> {
        let is_own = record.get("created_by").id() == context::current().user_id();

        Ok(self.module_allows("view").await? && (can_view_all().await? || is_own))
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(form::schema())
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&ReturnResource, &cx).await })
            .empty_state_heading("No returns yet")
            .empty_state_description("Returns logged at the till will appear here.")
            .description(table_info_box("Customer returns, raised and credited in one step. Each return shows what was taken back, how the customer was refunded (cash or credit note), and whether the goods went back to stock. Search by return number or customer, filter by status or who processed it, and click a row to view the detail. Deleting a return reverses the stock movement and the credit issued.")?)
            .query(|_: Cx| async {
                let returns = ReturnDoc::with_trashed().await?;

                Ok(match can_view_all().await? {
                    true => returns,
                    false => returns.filter(ReturnDoc::created_by.eq(context::current().user_id())),
                }
                .into())
            })
            .computed("total_items", items_where("1 = 1"))
            .computed("stocked_items", items_where("return_items.is_add_back_to_stock = TRUE"))
            .with(["status"])
            .columns([
                document_number("return_number")
                    .label("Return #")
                    .searchable()
                    .sortable(),
                TextColumn::make("customer.business_name")
                    .label("Customer")
                    .searchable()
                    .placeholder("Walk-in"),
                TextColumn::make("branch.name").label("Branch").placeholder("—"),
                TextColumn::make("status.name")
                    .label("Status")
                    .badge()
                    .color(|cx: Cx| async move { status_color(cx.related::<Status>("status").as_deref()).await }),
                TextColumn::make("refundMethod.name").label("Refund").placeholder("—"),
                TextColumn::make("total").money(|_: Cx| currency_code()).sortable(),
                TextColumn::make("refund_amount")
                    .label("Refunded")
                    .money(|_: Cx| currency_code())
                    .sortable(),
                TextColumn::make("total_items").label("Items"),
                TextColumn::make("stocked_items").label("Restocked"),
                TextColumn::make("creator.name")
                    .label("Processed by")
                    .placeholder("—")
                    .toggleable(),
                TextColumn::make("deleted_at")
                    .label("Deleted")
                    .date_time()
                    .placeholder("—")
                    .toggled_hidden_by_default(),
                TextColumn::make("created_at").date_time().sortable(),
            ])
            .default_sort_desc("created_at")
            .filters([
                SelectFilter::make("status")
                    .options(|_: Cx| statuses::options(Status::CTX_RETURN))
                    .query(|cx: Cx, query: Builder<ReturnDoc>| async move {
                        let code = cx.data().at("value");
                        if !code.truthy() {
                            return Ok(query);
                        }
                        let chosen = Status::code.eq(code.text()) & Status::visible().await?;

                        Ok(query.filter(ReturnDoc::status.exists_where(chosen)))
                    }),
                SelectFilter::make("rep")
                    .label("Processed by")
                    .visible_when(|_: Cx| can_view_all())
                    .options(|_: Cx| processors())
                    .query(|cx: Cx, query: Builder<ReturnDoc>| match cx.data().at("value").id() {
                        Some(user) => query.filter(ReturnDoc::created_by.eq(user)),
                        None => query,
                    }),
                till_filter::make(|query: Builder<ReturnDoc>, till| async move {
                    Ok(query.filter(ReturnDoc::id.is_in(till_filter::return_ids(till).await?)))
                }),
                SelectFilter::make("customer_id")
                    .label("Customer")
                    .relationship("customer", "business_name")
                    .searchable()
                    .preload(),
                SelectFilter::make("branch_id")
                    .label("Branch")
                    .relationship("branch", "name")
                    .searchable()
                    .preload(),
                SelectFilter::make("refund_method_id")
                    .label("Refund method")
                    .relationship("refundMethod", "name")
                    .searchable()
                    .preload(),
                Filter::make("created_at")
                    .label("Date")
                    .schema([
                        DatePicker::make("from").label("From").inline_label_when(false),
                        DatePicker::make("to").label("To").inline_label_when(false),
                    ])
                    .columns(2)
                    .query(|cx: Cx, query: Builder<ReturnDoc>| async move { filters::whole_days(&cx, query, "created_at") }),
            ])
            .header_actions([
                export_button("export_csv", "Export CSV", "heroicon-o-document"),
                export_button("export_json", "Export JSON", "heroicon-o-code-bracket"),
                export_button("export_pdf", "Export PDF", "heroicon-o-arrow-down-tray"),
                export_button("print", "Print", "heroicon-o-printer").extra_attributes(json!({
                    "class": "native-styled-export-btn",
                    "onclick": "window.print()",
                })),
            ])
            .record_actions([
                Action::make("view")
                    .url(|cx: Cx| async move {
                        match cx.any_record() {
                            Some(record) => ReturnResource.url("view", Some(&record)).await.map(Some),
                            None => Ok(None),
                        }
                    })
                    .visible_when(|cx: Cx| async move {
                        match cx.any_record() {
                            Some(record) => Ok(!is_trashed(&record) && ReturnResource.can_view(&record).await?),
                            None => Ok(false),
                        }
                    }),
                Action::make("delete")
                    .label("Delete")
                    .color("danger")
                    .requires_confirmation()
                    .visible_when(|cx: Cx| async move {
                        match cx.any_record() {
                            Some(record) => Ok(!is_trashed(&record) && ReturnResource.can_delete(&record).await?),
                            None => Ok(false),
                        }
                    })
                    .action(|cx: Cx| async move {
                        let mut return_doc = (*cx.record::<ReturnDoc>()).clone();
                        match return_service::delete(&mut return_doc).await {
                            Ok(()) => Notification::make()
                                .title("Return deleted and stock/credit reversed.")
                                .success(),
                            Err(error) => Notification::make().title(error.to_string()).danger(),
                        }
                        .send(&cx);

                        Ok(())
                    }),
            ]))
    }
}

/// `ReturnController`'s gate: without it, a user sees only the returns that they made.
async fn can_view_all() -> laravel::Result<bool> {
    allows("isms_returns.view_all").await
}

fn is_trashed(record: &Record) -> bool {
    record.get("deleted_at").filled()
}

/// `withCount(['items' => ..])`.
fn items_where(condition: &str) -> String {
    let table = ReturnItem::META.table;

    format!("SELECT COUNT(*) FROM {table} WHERE {table}.return_id = returns.id AND {condition}")
}

/// `StatusLookup::colorOf(Status::CTX_RETURN, $record->status?->code ?? '')`.
async fn status_color(status: Option<&Status>) -> laravel::Result<String> {
    statuses::color_of(Status::CTX_RETURN, status.map_or("", |status| status.code.as_str())).await
}

/// The buttons that PHP draws above the list, which do nothing there either.
fn export_button(name: &str, label: &'static str, icon: &'static str) -> Action {
    Action::make(name)
        .label(label)
        .icon(icon)
        .extra_attributes(json!({ "class": "native-styled-export-btn" }))
}

/// Everyone who made a return.
async fn processors() -> laravel::Result<Value> {
    let made = ReturnDoc::scoped()
        .await?
        .filter(ReturnDoc::created_by.is_not_null())
        .select_column(ReturnDoc::created_by);
    let users = User::scoped()
        .await?
        .filter(User::id.is_in(made))
        .order_by(User::name.asc())
        .get()
        .await?;

    Ok(pairs(users.into_iter().map(|user| (user.id, user.name))))
}

pub struct ListReturns;

#[async_trait]
impl Page for ListReturns {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ReturnResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make()])
    }
}
