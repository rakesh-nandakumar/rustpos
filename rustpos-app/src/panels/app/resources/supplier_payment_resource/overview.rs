//! `SupplierPaymentOverview`: the cheques that mature soon, and the totals of the listed payments.

use admin::prelude::*;
use laravel::db::col;
use laravel::numeric::Decimal;
use laravel::time::ToSpan;
use laravel::time::civil::Date;

use super::SupplierPaymentResource;
use crate::models::purchasing::{Supplier, SupplierPayment};
use crate::panels::app::support::currency_code;
use crate::support::{clock, php};

pub struct SupplierPaymentOverview;

#[async_trait]
impl Widget for SupplierPaymentOverview {
    fn name(&self) -> &'static str {
        "supplier-payment-overview"
    }

    fn kind(&self) -> WidgetKind {
        WidgetKind::View
    }

    fn column_span(&self) -> Value {
        "full".into()
    }

    async fn can_view(&self) -> laravel::Result<bool> {
        SupplierPaymentResource.can_view_any().await
    }

    fn view(&self) -> Option<&'static str> {
        Some("filament.widgets.supplier-payment-overview")
    }

    async fn view_data(&self, cx: &Cx) -> laravel::Result<Value> {
        let payments = admin::runtime::page_table_query(cx).await?.typed::<SupplierPayment>();
        let today = clock::today();
        let currency = currency_code().await?;
        let soon = today.checked_add(10.days())?;
        let alerts = payments
            .clone()
            .filter(col("status").eq("pending"))
            .filter(col("cheque_date").is_not_null())
            .filter(col("cheque_date").le(soon.to_string()))
            .with(SupplierPayment::supplier)
            .order_by(SupplierPayment::cheque_date.asc())
            .get()
            .await?;
        let (mut overdue, maturing): (Vec<_>, Vec<_>) = alerts
            .into_iter()
            .partition(|payment| payment.cheque_date.is_some_and(|date| date < today));
        overdue.sort_by_key(|payment| std::cmp::Reverse(payment.cheque_date));
        let cards = |payments: &[SupplierPayment]| -> laravel::Result<Vec<Value>> {
            payments
                .iter()
                .map(|payment| cheque_alert(payment, today, &currency))
                .collect()
        };
        let total = |query: Builder<SupplierPayment>| {
            let currency = currency.clone();
            async move {
                let sum = query.sum::<Decimal>(SupplierPayment::amount).await?;
                let sum = sum.map_or(0.0, php::float);

                Ok::<_, laravel::Error>(format!("{currency} {}", php::number_format(sum, 2)))
            }
        };
        let status = |status: &str| payments.clone().filter(col("status").eq(status.to_owned()));

        Ok(json!({
            "alert_count": overdue.len() + maturing.len(),
            "alert_groups": [
                { "label": "OVERDUE", "moreLabel": "more overdue", "limit": 2, "cheques": cards(&overdue)? },
                { "label": "MATURING SOON", "moreLabel": "more maturing soon", "limit": 3, "cheques": cards(&maturing)? },
            ],
            "kpis": [
                {
                    "label": "Paid / cleared",
                    "value": total(status("paid")).await?,
                    "tone": "success",
                },
                {
                    "label": "Pending payments",
                    "value": total(status("pending")).await?,
                    "tone": "neutral",
                },
                {
                    "label": "Pending cheques due",
                    "value": total(status("pending").filter(col("cheque_date").le(today.to_string()))).await?,
                    "tone": "danger",
                },
            ],
        }))
    }
}

fn cheque_alert(payment: &SupplierPayment, today: Date, currency: &str) -> laravel::Result<Value> {
    let maturity = payment.cheque_date.unwrap_or(today);
    let days = i64::from(today.until(maturity)?.get_days());
    let supplier: Option<&Supplier> = payment.supplier.try_loaded().and_then(Option::as_ref);
    let details = [&payment.cheque_bank, &payment.cheque_number, &payment.cheque_branch];
    let details: Vec<&str> = details
        .into_iter()
        .filter_map(|part| part.as_deref())
        .filter(|part| !php::empty(Some(part)))
        .collect();

    Ok(json!({
        "supplier": supplier.map_or("Unknown supplier", |supplier| supplier.name.as_str()),
        "payment_number": payment.payment_number,
        "details": details.join(" · "),
        "amount": format!("{currency} {}", php::number_format(php::float(payment.amount.clone()), 2)),
        "maturity_date": maturity.strftime("%d %b %Y").to_string(),
        "badge": match days {
            ..0 => format!("{}D OVERDUE", days.abs()),
            0 => "TODAY".to_owned(),
            _ => format!("{days}D LEFT"),
        },
        "tone": match days {
            ..=3 => "danger",
            4..=6 => "warning",
            _ => "success",
        },
    }))
}
