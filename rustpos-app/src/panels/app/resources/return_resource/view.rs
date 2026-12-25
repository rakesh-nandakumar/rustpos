//! `ViewReturn`: the return and its lines, to read and to print.

use admin::prelude::*;

use super::{ReturnResource, status_color};
use crate::models::lookups::{Status, UnitOfMeasure};
use crate::models::returns::{ReturnDoc, ReturnItem};
use crate::models::sales::InvoiceItem;
use crate::panels::app::support::currency_code;
use crate::panels::app::support::return_flow::print_url;
use crate::support::{lazy, php, quantity};

pub struct ViewReturn;

#[async_trait]
impl Page for ViewReturn {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ReturnResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            print_action("print80", "Print 80 mm", "thermal80"),
            print_action("printA4", "Print A4", "a4"),
        ])
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(Schema::components([
            Section::make(())
                .schema([
                    TextEntry::make("return_number").label("Return #"),
                    TextEntry::make("customer.business_name")
                        .label("Customer")
                        .placeholder("Walk-in"),
                    TextEntry::make("branch.name").label("Branch").placeholder("—"),
                    TextEntry::make("status.name")
                        .label("Status")
                        .badge()
                        .color(|cx: Cx| async move {
                            let status: Option<Status> = lazy::one(None, cx.record::<ReturnDoc>().status_id).await?;

                            status_color(status.as_ref()).await
                        }),
                    TextEntry::make("refundMethod.name")
                        .label("Refund method")
                        .placeholder("—"),
                    TextEntry::make("total").money(|_: Cx| currency_code()),
                    TextEntry::make("refund_amount")
                        .label("Refunded")
                        .money(|_: Cx| currency_code()),
                    TextEntry::make("exchange_cash_back")
                        .label("Given back in cash (exchange)")
                        .money(|_: Cx| currency_code())
                        .visible_when(|cx: Cx| {
                            let given = cx.record::<ReturnDoc>().exchange_cash_back.clone();
                            given.is_some_and(|given| php::float(given) > 0.0)
                        }),
                    TextEntry::make("creator.name").label("Processed by").placeholder("—"),
                    TextEntry::make("created_at").date_time(),
                    TextEntry::make("note").column_span_full().placeholder("—"),
                ])
                .columns(3),
            Section::make("Items").schema([RepeatableEntry::make("items")
                .schema([
                    TextEntry::make("product.name").label("Product").state(product_name),
                    TextEntry::make("invoice.invoice_number")
                        .label("Invoice")
                        .placeholder("—"),
                    TextEntry::make("reason.name").label("Reason").placeholder("—"),
                    TextEntry::make("quantity").format_state_using(|cx: Cx| async move {
                        let unit: Option<UnitOfMeasure> =
                            lazy::one_with_trashed(None, cx.record::<ReturnItem>().unit_id).await?;

                        Ok(quantity::format(cx.state().float(), unit.as_ref()))
                    }),
                    TextEntry::make("unit_price").money(|_: Cx| currency_code()),
                    TextEntry::make("discount_amount").money(|_: Cx| currency_code()),
                    TextEntry::make("grand_total").money(|_: Cx| currency_code()),
                    TextEntry::make("is_add_back_to_stock")
                        .label("Restocked")
                        .format_state_using(|cx: Cx| if cx.state().truthy() { "Yes" } else { "No" }),
                    TextEntry::make("is_in_return_box")
                        .label("Return Box")
                        .format_state_using(|cx: Cx| if cx.state().truthy() { "Held separately" } else { "No" }),
                    TextEntry::make("reason_note")
                        .label("Why not restocked")
                        .placeholder("—")
                        .column_span_full(),
                ])
                .columns(4)
                .column_span_full()]),
        ])))
    }
}

fn print_action(name: &str, label: &'static str, paper: &'static str) -> Action {
    Action::make(name)
        .label(label)
        .icon("heroicon-o-printer")
        .url(move |cx: Cx| async move { print_url(cx.record::<ReturnDoc>().id, paper).await })
        .open_url_in_new_tab()
        .visible_when(|cx: Cx| cx.record::<ReturnDoc>().deleted_at.is_none())
}

/// What the invoice called it, or else the product's name now.
async fn product_name(cx: Cx) -> laravel::Result<String> {
    let line = cx.record::<ReturnItem>();
    let sold: Option<InvoiceItem> = lazy::one(None, line.invoice_item_id).await?;
    if let Some(sold) = sold {
        return Ok(sold.product_name);
    }
    let product: Option<crate::models::catalog::Product> = lazy::one_with_trashed(None, line.product_id).await?;

    Ok(product.map_or_else(|| "Unlisted item".to_owned(), |product| product.name))
}
