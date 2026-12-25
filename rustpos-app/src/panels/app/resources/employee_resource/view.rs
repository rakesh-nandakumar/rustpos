//! `ViewEmployee`: who the employee is, and what their sales earned.

use admin::prelude::*;

use super::{EmployeeResource, invoices_of, money, percent, sale_points};
use crate::models::people::Employee;
use crate::models::sales::Invoice;
use crate::panels::app::support::currency_symbol;
use crate::services::pos_settings;

pub struct ViewEmployee;

#[async_trait]
impl Page for ViewEmployee {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&EmployeeResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![EditAction::make()])
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(Schema::components([details_section(), performance_section()])))
    }
}

fn details_section() -> Component {
    Section::make("Identity and personal details").columns(3).schema([
        TextEntry::make("employee_id").label("Employee ID"),
        TextEntry::make("full_name")
            .label("Name")
            .state(|cx: Cx| cx.record::<Employee>().full_name()),
        TextEntry::make("date_of_birth").date().placeholder("—"),
        TextEntry::make("gender").placeholder("—"),
        TextEntry::make("marital_status").placeholder("—"),
        TextEntry::make("nic").label("NIC").placeholder("—"),
        TextEntry::make("nationality").placeholder("—"),
        TextEntry::make("religion").placeholder("—"),
        TextEntry::make("blood_group").placeholder("—"),
        TextEntry::make("is_active")
            .label("Status")
            .format_state_using(|cx: Cx| if cx.state().truthy() { "Active" } else { "Inactive" }),
    ])
}

fn performance_section() -> Component {
    Section::make("Sales performance")
        .columns(3)
        .schema([
            TextEntry::make("kpi_points")
                .label("Sale points")
                .state(|cx: Cx| async move { sale_points(&cx.record::<Employee>()).await }),
            TextEntry::make("sale_count")
                .label("Sales contributed")
                .state(|cx: Cx| async move {
                    let invoices = Invoice::scoped().await?;
                    let invoices = invoices.filter(invoices_of(cx.record::<Employee>().id));

                    Ok(invoices.count().await?.to_string())
                }),
            TextEntry::make("commission_balance")
                .label("Sales commission balance")
                .state(|cx: Cx| async move {
                    let balance = cx.record::<Employee>().commission_balance().await?;

                    Ok(format!("{}{}", currency_symbol().await?, money(balance)))
                })
                .helper_text(|_: Cx| async {
                    let rate = pos_settings::employee_commission_rate().await?;

                    Ok(match rate > 0.0 {
                        true => format!(
                            "Earned at {} of each sale now, shared with the other employees on it. Each sale keeps the rate it was made at.",
                            percent(rate)
                        ),
                        false => "No commission rate is set now (Master Control → POS). Sales made while one was set keep what they earned.".to_owned(),
                    })
                }),
        ])
}
