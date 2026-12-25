//! `InvoicesRelationManager`: the invoices that an employee was on, each with their share of it
//! and the commission it earned them. Read-only, and voided invoices are left out.

use admin::prelude::*;
use laravel::db::col;

use super::{EmployeeResource, invoices_of, money, percent};
use crate::models::sales::Invoice;
use crate::panels::app::support::{currency_code, filters, till_filter};
use crate::support::{employee_commission, php};
use crate::tenancy::context;

pub struct InvoicesRelationManager;

#[async_trait]
impl RelationManager for InvoicesRelationManager {
    fn relationship(&self) -> &'static str {
        "invoices"
    }

    fn title(&self) -> &'static str {
        "Invoices"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("invoice_number")
    }

    async fn can_view_for_record(&self, owner: &Record, page: PageKind) -> laravel::Result<bool> {
        Ok(page == PageKind::ViewRecord && EmployeeResource.can_view(owner).await?)
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Table> {
        let employee = cx.any_record().and_then(|record| record.key().id()).unwrap_or_default();
        let of_the_pivot = |column: &str| {
            format!(
                "SELECT {column} FROM invoice_employees WHERE invoice_employees.invoice_id = invoices.id AND invoice_employees.employee_id = {employee}"
            )
        };

        Ok(Table::new()
            .query(move |_| async move { Ok(Invoice::scoped().await?.filter(invoices_of(employee)).into()) })
            .computed("pivot_contributor_count", of_the_pivot("contributor_count"))
            .computed("pivot_commission_rate", of_the_pivot("commission_rate"))
            .record_title_attribute("invoice_number")
            .columns([
                TextColumn::make("created_at").label("Date").date_time().sortable(),
                TextColumn::make("invoice_number")
                    .label("Invoice")
                    .searchable()
                    .url(|cx: Cx| async move { invoice_url(&cx.record::<Invoice>()).await }),
                TextColumn::make("branch.name").label("Branch").placeholder("—"),
                TextColumn::make("net_total")
                    .label("Invoice Total")
                    .money(|_: Cx| currency_code())
                    .align_end(),
                TextColumn::make("employees_on_sale")
                    .label("Employees on Sale")
                    .state(|cx: Cx| contributors(&cx))
                    .align_end(),
                TextColumn::make("share")
                    .label("Their Share")
                    .state(|cx: Cx| employee_commission::share(net_total(&cx), contributors(&cx)))
                    .money(|_: Cx| currency_code())
                    .align_end(),
                TextColumn::make("rate")
                    .label("Rate")
                    .state(|cx: Cx| rate(&cx))
                    .format_state_using(|cx: Cx| percent(cx.state().float()))
                    .placeholder("—")
                    .align_end(),
                TextColumn::make("commission")
                    .label("Commission")
                    .state(|cx: Cx| employee_commission::commission(net_total(&cx), contributors(&cx), rate(&cx)))
                    .format_state_using(|cx: Cx| money(cx.state().float()))
                    .align_end(),
            ])
            .with(["branch"])
            .default_sort_using(|_: Cx, query: Builder<Invoice>| {
                query
                    .order_by(col("invoices.created_at").desc())
                    .order_by(col("invoices.id").desc())
            })
            .filters([
                filters::date::<Invoice>("invoices.created_at", "Date"),
                till_filter::make(|query: Builder<Invoice>, till| async move {
                    Ok(query.filter(col("invoices.till_id").eq(till)))
                }),
            ])
            .empty_state_heading("No invoices yet")
            .empty_state_description("Sales this employee is selected on at the till appear here."))
    }
}

fn contributors(cx: &Cx) -> i64 {
    cx.any_record()
        .map_or(0, |invoice| invoice.get("pivot_contributor_count").int())
}

fn rate(cx: &Cx) -> Option<f64> {
    let rate = cx.any_record()?.get("pivot_commission_rate");

    rate.filled().then(|| rate.float())
}

fn net_total(cx: &Cx) -> f64 {
    php::float(cx.record::<Invoice>().net_total.clone())
}

/// The invoice's page, when the viewer may open it: `InvoiceResource::canView()`.
async fn invoice_url(invoice: &Invoice) -> laravel::Result<Option<String>> {
    if !allows("isms_invoices.view").await? {
        return Ok(None);
    }
    let own = invoice.created_by == context::current().user().map(|user| user.id);
    if !own && !allows("isms_invoices.view_all").await? {
        return Ok(None);
    }

    admin::panel::page_url(&format!("invoices/{}", invoice.id))
        .await
        .map(Some)
}
