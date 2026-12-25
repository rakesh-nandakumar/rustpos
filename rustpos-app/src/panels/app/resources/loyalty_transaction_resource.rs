//! `App\Filament\Resources\LoyaltyTransactionResource` and its page: the read-only points ledger.

use admin::prelude::*;
use laravel::model::Relation;

use crate::models::customers::Customer;
use crate::models::loyalty::LoyaltyPointTransaction;
use crate::panels::app::concerns::{
    standard_export_actions, standard_export_bulk_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::exports::LoyaltyPointTransactionExporter;
use crate::panels::app::support::filters;
use crate::support::php;

pub struct LoyaltyTransactionResource;

#[async_trait]
impl Resource for LoyaltyTransactionResource {
    fn config(&self) -> Config {
        Config {
            model: LoyaltyPointTransaction::PHP_CLASS,
            slug: "loyalty-transactions",
            label: "loyalty point transaction",
            plural_label: "loyalty point transactions",
            module: "isms_loyalty",
            record_title: None,
            navigation: Some(Navigation {
                label: "Points History",
                icon: "heroicon-o-clock",
                group: Some("Promotions & Loyalty"),
                sort: 21,
                ..Navigation::default()
            }),
            exporter: Some(&LoyaltyPointTransactionExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListLoyaltyTransactions)]
    }

    // `canCreate`, `canEdit`, `canDelete`, `canDeleteAny`: rows are written only by the loyalty service.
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

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&LoyaltyTransactionResource, &cx).await })
            .empty_state_heading("No loyalty transactions yet")
            .empty_state_description("Points earned and spent will appear here.")
            .description(table_info_box("The full history of loyalty points: every earn, redemption, expiry, adjustment and reversal, with the balance left after each one and the invoice or reason behind it. Rows are written automatically by the loyalty system — this screen is read-only, so nothing can be created, edited or deleted here. Search by customer, filter by type or date range, sort by any column, and export the list.")?)
            .columns([
                TextColumn::make("created_at").label("Date").date_time().sortable(),
                TextColumn::make("customer.business_name").label("Customer").searchable().placeholder("—"),
                TextColumn::make("type.name")
                    .label("Type")
                    .badge()
                    .color(|cx: Cx| {
                        if php::float(cx.record::<LoyaltyPointTransaction>().points.clone()) >= 0.0 {
                            "success"
                        } else {
                            "danger"
                        }
                    })
                    .placeholder("—"),
                TextColumn::make("points")
                    .label("Points")
                    .sortable()
                    .format_state_using(|cx: Cx| signed_points(cx.state().float())),
                TextColumn::make("balance_after").label("Balance after").sortable(),
                TextColumn::make("expires_at").label("Expires").date().placeholder("—"),
                TextColumn::make("invoice.invoice_number").label("Invoice").placeholder("—"),
                TextColumn::make("description").label("Description").limit(60).placeholder("—"),
                IconColumn::make("is_reversed").label("Reversed").boolean(),
            ])
            .default_sort_desc("created_at")
            .filters([
                Filter::make("customer")
                    .schema([TextInput::make("value").label("Customer")])
                    .query(|cx: Cx, query: Builder<LoyaltyPointTransaction>| async move {
                        let value = cx.data().at("value");
                        if !value.truthy() {
                            return Ok(query);
                        }
                        let found = Customer::business_name.like(format!("%{}%", value.text())) & Customer::visible().await?;

                        Ok(query.filter(LoyaltyPointTransaction::customer.exists_where(found)))
                    }),
                SelectFilter::make("loyalty_transaction_type_id")
                    .label("Type")
                    .relationship("type", "name"),
                Filter::make("issued_between")
                    .label("Date range")
                    .schema([
                        DatePicker::make("from").label("From"),
                        DatePicker::make("to").label("To"),
                    ])
                    .query(|cx: Cx, query: Builder<LoyaltyPointTransaction>| async move {
                        filters::whole_days(&cx, query, "created_at")
                    }),
                filters::toggle::<LoyaltyPointTransaction>("reversed", "Reversed only", |query| {
                    query.filter(LoyaltyPointTransaction::is_reversed.eq(true))
                }),
            ])
            .header_actions(standard_export_actions(&LoyaltyTransactionResource))
            .toolbar_actions(standard_export_bulk_actions(&LoyaltyTransactionResource)))
    }
}

/// `+` before a positive number, and no trailing zeros or point: `2124.85`, `+2124.85`, `0`.
fn signed_points(points: f64) -> String {
    let text = php::number_format_with(points, 2, ".", "");
    let text = text.trim_end_matches('0').trim_end_matches('.');

    match points > 0.0 {
        true => format!("+{text}"),
        false => text.to_owned(),
    }
}

pub struct ListLoyaltyTransactions;

#[async_trait]
impl Page for ListLoyaltyTransactions {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&LoyaltyTransactionResource)
    }
}
