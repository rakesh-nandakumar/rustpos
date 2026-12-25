//! `SupplierOverview`: the totals above the list, of the suppliers that it shows now.

use admin::prelude::*;
use laravel::numeric::Decimal;

use super::SupplierResource;
use crate::models::lookups::Status;
use crate::models::purchasing::Supplier;
use crate::panels::app::support::currency_code;
use crate::support::php;

pub struct SupplierOverview;

#[async_trait]
impl Widget for SupplierOverview {
    fn name(&self) -> &'static str {
        "supplier-overview"
    }

    fn kind(&self) -> WidgetKind {
        WidgetKind::View
    }

    fn column_span(&self) -> Value {
        "full".into()
    }

    fn polling_interval(&self) -> Option<&'static str> {
        Some("5s")
    }

    async fn can_view(&self) -> laravel::Result<bool> {
        SupplierResource.can_view_any().await
    }

    fn view(&self) -> Option<&'static str> {
        Some("filament.widgets.supplier-overview")
    }

    async fn view_data(&self, cx: &Cx) -> laravel::Result<Value> {
        let suppliers = admin::runtime::page_table_query(cx).await?.typed::<Supplier>();
        let active = Status::id_of(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE).await?;
        let balance = |query: Builder<Supplier>| async move {
            let sum = query.sum::<Decimal>(Supplier::outstanding_balance).await?;
            Ok::<_, laravel::Error>(sum.map_or(0.0, php::float))
        };
        let owed_to = balance(
            suppliers
                .clone()
                .filter(Supplier::outstanding_balance.gt(Decimal::from(0))),
        )
        .await?;
        let owed_by = -balance(
            suppliers
                .clone()
                .filter(Supplier::outstanding_balance.lt(Decimal::from(0))),
        )
        .await?;
        let active = match active {
            Some(active) => suppliers.clone().filter(Supplier::status_id.eq(active)).count().await?,
            None => 0,
        };
        let count = |count: u64| php::number_format(count as f64, 0);
        let currency = currency_code().await?;

        Ok(json!({ "cards": [
            {
                "label": "Total suppliers",
                "value": count(suppliers.count().await?),
                "description": "Suppliers in this list",
                "icon": "heroicon-o-building-storefront",
                "tone": "blue",
            },
            {
                "label": "Active suppliers",
                "value": count(active),
                "description": "Currently active",
                "icon": "heroicon-o-check-circle",
                "tone": "green",
            },
            {
                "label": "Owed to suppliers (debit)",
                "value": php::number_format(owed_to, 2),
                "currency": currency,
                "description": "Current balance, not necessarily overdue",
                "icon": "heroicon-o-arrow-up-right",
                "tone": "amber",
            },
            {
                "label": "Owed by suppliers (credit)",
                "value": php::number_format(owed_by, 2),
                "currency": currency,
                "description": "Current balance in your favour",
                "icon": "heroicon-o-arrow-down-left",
                "tone": "teal",
            },
        ] }))
    }
}
