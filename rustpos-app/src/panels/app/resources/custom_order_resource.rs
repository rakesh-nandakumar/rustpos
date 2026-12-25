//! `App\Filament\Resources\CustomOrderResource` and its page: every custom line of every sales order
//! in one work queue. A line is edited by opening its order.

use admin::prelude::*;
use admin::record::Related;
use laravel::db::{self, col};
use laravel::model::Relation;

use crate::models::customers::Customer;
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::models::sales::{SalesOrder, SalesOrderItem};
use crate::panels::app::concerns::{
    standard_export_actions, standard_export_bulk_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::exports::CustomOrderExporter;
use crate::panels::app::support::{currency_code, statuses};
use crate::services::app_settings;
use crate::support::{clock, quantity};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

pub struct CustomOrderResource;

#[async_trait]
impl Resource for CustomOrderResource {
    fn config(&self) -> Config {
        Config {
            model: SalesOrderItem::PHP_CLASS,
            slug: "custom-orders",
            label: "custom order",
            plural_label: "custom orders",
            module: "isms_custom_orders",
            record_title: Some("product_name"),
            navigation: Some(Navigation {
                label: "Custom Orders",
                icon: "heroicon-o-sparkles",
                group: Some("Sales"),
                sort: 20,
                ..Navigation::default()
            }),
            exporter: Some(&CustomOrderExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListCustomOrders)]
    }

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

    async fn can_view(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    /// A line whose order was deleted is no work that anybody still has to do.
    async fn query(&self) -> laravel::Result<Query> {
        let query = SalesOrderItem::scoped().await?;

        Ok(query
            .filter(SalesOrderItem::is_custom.eq(true))
            .has_where(SalesOrderItem::sales_order, SalesOrder::visible().await?)
            .into())
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        let warning_days = app_settings::sales_order_deadline_warning_days().await?;

        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&CustomOrderResource, &cx).await })
            .empty_state_heading("No custom orders yet")
            .empty_state_description("Made-to-order lines will appear here once taken.")
            .description(table_info_box("Every made-to-order item across all sales orders, in one work queue — what is being made, for whom, and when it is due. Rows come from the items entered on sales orders, and this list is read-only: edit a line by opening the order it belongs to. Filter by order status, customer or deadline, search by item or order number, sort by any column, and export the list to Excel, CSV or PDF.")?)
            .modify_query_using(|_: Cx, query: Builder<SalesOrderItem>| async move { own_orders(query).await })
            .with(["salesOrder.customer", "salesOrder.status", "salesOrder.branch", "unit"])
            .columns(columns(warning_days))
            // The order whose deadline is next comes first; those without one come last.
            .default_sort_using(|_: Cx, query: Builder<SalesOrderItem>| {
                query.order_by(db::raw!(
                    "(select coalesce(deadline_date, '9999-12-31') from sales_orders where sales_orders.id = sales_order_items.sales_order_id)"
                ))
            })
            .filters(filters(warning_days))
            .header_actions(standard_export_actions(&CustomOrderResource))
            .toolbar_actions(standard_export_bulk_actions(&CustomOrderResource))
            .record_actions([Action::make("openOrder")
                .label("Open order")
                .icon("heroicon-o-arrow-top-right-on-square")
                .url(|cx: Cx| async move {
                    match cx.related::<SalesOrder>("salesOrder") {
                        Some(order) => admin::panel::page_url(&format!("sales-orders/{}", order.id))
                            .await
                            .map(Some),
                        None => Ok(None),
                    }
                })
                .visible_when(|cx: Cx| async move {
                    Ok(cx.related::<SalesOrder>("salesOrder").is_some() && allows("isms_sales_orders.view").await?)
                })]))
    }
}

/// Without `view_all`, only the lines of the orders that the user took themselves.
async fn own_orders(query: Builder<SalesOrderItem>) -> laravel::Result<Builder<SalesOrderItem>> {
    if allows("isms_custom_orders.view_all").await? {
        return Ok(query);
    }
    let taken = SalesOrder::visible().await? & SalesOrder::created_by.eq(context::current().user_id());

    Ok(query.has_where(SalesOrderItem::sales_order, taken))
}

/// `$record->salesOrder->customer`, which the table loaded.
fn customer(cx: &Cx) -> Option<std::sync::Arc<Customer>> {
    match cx.any_record()?.related("salesOrder")? {
        Related::One(Some(order)) => match order.related("customer")? {
            Related::One(customer) => customer.as_ref()?.model(),
            _ => None,
        },
        _ => None,
    }
}

fn columns(warning_days: i64) -> Vec<Column> {
    vec![
        TextColumn::make("salesOrder.order_number")
            .label("Order #")
            .badge()
            .searchable()
            .sortable(),
        TextColumn::make("product_name")
            .label("Item")
            .searchable()
            .wrap()
            .weight("medium")
            .description(|cx: Cx| cx.record::<SalesOrderItem>().custom_description.clone()),
        TextColumn::make("custom_specification")
            .label("Exact details")
            .wrap()
            .line_clamp(3)
            .placeholder("—")
            .searchable()
            .toggleable(),
        TextColumn::make("salesOrder.customer.business_name")
            .label("Customer")
            .placeholder("—")
            .searchable()
            .description(|cx: Cx| customer(&cx).map(|customer| customer.phone.clone())),
        TextColumn::make("salesOrder.branch.name")
            .label("Branch")
            .placeholder("—")
            .toggleable(),
        TextColumn::make("quantity").sortable().format_state_using(|cx: Cx| {
            let unit = cx.related::<UnitOfMeasure>("unit");

            quantity::format(cx.state().float(), unit.as_deref())
        }),
        TextColumn::make("unit_price")
            .label("Unit price")
            .money(|_: Cx| currency_code()),
        TextColumn::make("line_total")
            .label("Line total")
            .money(|_: Cx| currency_code())
            .sortable(),
        TextColumn::make("salesOrder.status.name")
            .label("Order status")
            .badge()
            .color(|cx: Cx| async move {
                let code = match cx.any_record().and_then(|record| record.related("salesOrder").cloned()) {
                    Some(Related::One(Some(order))) => match order.related("status") {
                        Some(Related::One(Some(status))) => status.get("code").text(),
                        _ => String::new(),
                    },
                    _ => String::new(),
                };

                statuses::color_of(Status::CTX_SALES_ORDER, &code).await
            }),
        TextColumn::make("salesOrder.deadline_date")
            .label("Deadline")
            .date()
            .sortable()
            .placeholder("—")
            .badge()
            .color(move |cx: Cx| async move {
                let days = match cx.related::<SalesOrder>("salesOrder") {
                    Some(order) => order.days_to_deadline().await?,
                    None => None,
                };

                Ok(deadline_color(days, warning_days))
            })
            .description(|cx: Cx| async move {
                let days = match cx.related::<SalesOrder>("salesOrder") {
                    Some(order) => order.days_to_deadline().await?,
                    None => None,
                };

                Ok(days.map(deadline_note))
            }),
        TextColumn::make("salesOrder.order_date")
            .label("Ordered")
            .date()
            .sortable()
            .toggleable(),
    ]
}

/// `SalesOrderResource::deadlineColor()`.
fn deadline_color(days: Option<i64>, warning_days: i64) -> &'static str {
    let Some(days) = days else {
        return "gray";
    };
    if days < 0 || (warning_days > 0 && days <= warning_days) {
        return "danger";
    }

    match warning_days > 0 && days <= warning_days * 2 {
        true => "warning",
        false => "gray",
    }
}

/// `SalesOrderResource::deadlineNote()`.
fn deadline_note(days: i64) -> String {
    match days {
        days if days < 0 => format!("{} day(s) overdue", days.abs()),
        0 => "Due today".to_owned(),
        1 => "Due tomorrow".to_owned(),
        days => format!("In {days} days"),
    }
}

fn filters(warning_days: i64) -> Vec<Filter> {
    vec![
        SelectFilter::make("order_status")
            .label("Order status")
            .options(|_: Cx| statuses::options(Status::CTX_SALES_ORDER))
            .query(|cx: Cx, query: Builder<SalesOrderItem>| async move {
                let Some(code) = cx.data().at("value").filled_text() else {
                    return Ok(query);
                };
                let status = Status::code.eq(code) & Status::visible().await?;
                let order = SalesOrder::visible().await? & SalesOrder::status.exists_where(status);

                Ok(query.has_where(SalesOrderItem::sales_order, order))
            }),
        Filter::make("outstanding")
            .label("Still to make")
            .toggle()
            .default(true)
            .query(|_: Cx, query: Builder<SalesOrderItem>| async move {
                let order = SalesOrder::visible().await? & SalesOrder::open().await?;

                Ok(query.has_where(SalesOrderItem::sales_order, order))
            }),
        Filter::make("due_soon").label("Due soon or overdue").toggle().query(
            move |_: Cx, query: Builder<SalesOrderItem>| async move {
                let until = clock::today().checked_add(laravel::time::ToSpan::days(warning_days))?;
                let order = SalesOrder::visible().await?
                    & SalesOrder::open().await?
                    & col("sales_orders.deadline_date").is_not_null()
                    & col("sales_orders.deadline_date").le(until);

                Ok(query.has_where(SalesOrderItem::sales_order, order))
            },
        ),
        Filter::make("customer")
            .schema([TextInput::make("value").label("Customer name or phone")])
            .query(|cx: Cx, query: Builder<SalesOrderItem>| async move {
                let Some(value) = cx.data().at("value").filled_text() else {
                    return Ok(query);
                };
                let pattern = format!("%{value}%");
                let named = col("business_name").like(pattern.clone()) | col("phone").like(pattern);
                let trashed_too = Without {
                    soft_deletes: true,
                    ..Without::default()
                };
                let found = Customer::visible_without(trashed_too).await? & named;
                let order = SalesOrder::visible().await? & SalesOrder::customer.exists_where(found);

                Ok(query.has_where(SalesOrderItem::sales_order, order))
            }),
        Filter::make("deadline_date")
            .schema([
                DatePicker::make("deadline_from").label("Deadline from"),
                DatePicker::make("deadline_to").label("Deadline to"),
            ])
            .query(|cx: Cx, mut query: Builder<SalesOrderItem>| async move {
                for (field, from) in [("deadline_from", true), ("deadline_to", false)] {
                    let Some(day) = cx.data().at(field).filled_text() else {
                        continue;
                    };
                    let day: String = day.chars().take(10).collect();
                    let column = col("sales_orders.deadline_date");
                    let due = if from { column.ge(day) } else { column.le(day) };
                    let order = SalesOrder::visible().await? & due;
                    query = query.has_where(SalesOrderItem::sales_order, order);
                }

                Ok(query)
            }),
    ]
}

struct ListCustomOrders;

#[async_trait]
impl Page for ListCustomOrders {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&CustomOrderResource)
    }

    /// Custom lines are only entered on a sales order, so this leads to a new one.
    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            Action::make("newSalesOrder")
                .label("New sales order")
                .icon("heroicon-o-plus")
                .url(|_: Cx| async { admin::panel::page_url("sales-orders/create").await })
                .visible_when(|_: Cx| allows("isms_sales_orders.create")),
        ])
    }
}
