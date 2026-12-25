//! `App\Filament\Resources\LoyaltyBalanceResource` and its page: one row per customer's points, with
//! `AdjustLoyaltyPointsAction` on each row.

use admin::prelude::*;
use laravel::model::Relation;

use crate::models::customers::Customer;
use crate::models::loyalty::CustomerLoyaltyBalance;
use crate::panels::app::concerns::{standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::CustomerLoyaltyBalanceExporter;
use crate::support::php;

pub struct LoyaltyBalanceResource;

#[async_trait]
impl Resource for LoyaltyBalanceResource {
    fn config(&self) -> Config {
        Config {
            model: CustomerLoyaltyBalance::PHP_CLASS,
            slug: "loyalty-balances",
            label: "customer loyalty balance",
            plural_label: "Customer Loyalty Balances",
            module: "isms_loyalty",
            record_title: None,
            navigation: Some(Navigation {
                label: "Loyalty Balances",
                icon: "heroicon-o-star",
                group: Some("Promotions & Loyalty"),
                sort: 20,
                ..Navigation::default()
            }),
            exporter: Some(&CustomerLoyaltyBalanceExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![route("index", "/", &ListLoyaltyBalances)]
    }

    // `canCreate`, `canEdit`, `canDelete`, `canDeleteAny`: balances are written only by the loyalty service.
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
            .record_url(|cx: Cx| async move { standard_record_url(&LoyaltyBalanceResource, &cx).await })
            .empty_state_heading("No loyalty balances yet")
            .empty_state_description("Customers earn points once a loyalty program is active.")
            .description(table_info_box("One row per customer: the points they can spend now, what they have earned in total, and their current tier. Balances come from sales, redemptions and manual adjustments — this screen is read-only, so you cannot add or delete a balance here. Search by customer, filter by tier or points range, sort by any column, export the list, or use Adjust points to add or take away points for a customer.")?)
            .columns([
                TextColumn::make("customer.business_name").label("Customer").searchable().placeholder("—"),
                TextColumn::make("customer.phone").label("Phone").placeholder("—"),
                TextColumn::make("points_balance").label("Points").sortable(),
                TextColumn::make("lifetime_points").label("Lifetime").sortable(),
                TextColumn::make("tier.name").label("Tier").badge().placeholder("—"),
            ])
            // Matches the source's orderByDesc('points_balance').
            .default_sort_desc("points_balance")
            .filters([
                Filter::make("customer")
                    .schema([TextInput::make("value").label("Customer")])
                    .query(|cx: Cx, query: Builder<CustomerLoyaltyBalance>| async move {
                        let value = cx.data().at("value");
                        if !value.truthy() {
                            return Ok(query);
                        }
                        let found = Customer::business_name.like(format!("%{}%", value.text())) & Customer::visible().await?;

                        Ok(query.filter(CustomerLoyaltyBalance::customer.exists_where(found)))
                    }),
                Filter::make("points_balance")
                    .schema([
                        TextInput::make("from").label("Points from").numeric(),
                        TextInput::make("to").label("Points to").numeric(),
                    ])
                    .query(|cx: Cx, query: Builder<CustomerLoyaltyBalance>| async move {
                        let mut query = query;
                        if let Some(from) = points_limit(&cx, "from") {
                            query = query.filter(CustomerLoyaltyBalance::points_balance.ge(php::decimal(php::float_from_str(&from))?));
                        }
                        if let Some(to) = points_limit(&cx, "to") {
                            query = query.filter(CustomerLoyaltyBalance::points_balance.le(php::decimal(php::float_from_str(&to))?));
                        }

                        Ok(query)
                    }),
                SelectFilter::make("tier_id").label("Tier").relationship("tier", "name"),
            ])
            .header_actions([])
            .toolbar_actions([])
            .record_actions([adjust_points_action()]))
    }
}

/// A points limit as typed, when it is a number.
fn points_limit(cx: &Cx, name: &str) -> Option<String> {
    let text = cx.data().at(name).text();

    php::is_numeric(&text).then_some(text)
}

/// `AdjustLoyaltyPointsAction`: a correction with a reason. The loyalty service would write it.
fn adjust_points_action() -> Action {
    Action::make("adjust_loyalty_points")
        .label("Adjust points")
        .visible_when(|_: Cx| allows("isms_loyalty.manage"))
        .modal_heading("Adjust Loyalty Points")
        .modal_description("Add or remove points from this customer's balance.")
        .schema([
            TextInput::make("points")
                .numeric()
                .required()
                .label("Points")
                .helper_text("How many points to add (positive) or take away (negative, e.g. -50)."),
            TextInput::make("description")
                .required()
                .max_length(255)
                .label("Reason")
                .helper_text(
                    "Why the adjustment is being made — it is stored with the change so you can look it up later.",
                ),
        ])
        // PHP crashes on every confirmed submit, after validation and before any write: its action reads
        // `$this` inside a closure made by a static method ("Using $this when not in object context").
        // Copied as it is, so the points are never written from here. See the report.
        .action(|_cx: Cx| async move { Err(laravel::abort(500)) })
}

pub struct ListLoyaltyBalances;

#[async_trait]
impl Page for ListLoyaltyBalances {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&LoyaltyBalanceResource)
    }
}
