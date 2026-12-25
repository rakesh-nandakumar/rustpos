//! `App\Filament\Actions\CommissionSettingsAction`: whether the workspace gives its employees
//! commission, and the percent of each sale. Each sale keeps the rate it was made at.

use admin::prelude::*;
use serde_json::Map;

use crate::models::central::TenantSetting;
use crate::services::{pos_settings, tenant_settings_writer};
use crate::support::php;
use crate::tenancy::context;

/// The button at the top of HRIS → Employee Master and HRIS → Employee Invoices.
pub fn commission_settings_action() -> Action {
    Action::make("commission_settings")
        .label(|_: Cx| summary())
        .icon("heroicon-o-receipt-percent")
        .color("gray")
        .visible_when(|_: Cx| async {
            Ok(pos_settings::employee_commission_enabled().await? && allows("hris_employees.edit").await?)
        })
        .modal_heading("Commission settings")
        .modal_description("The employees on a sale share its commission equally. Each sale keeps the rate it was made at, so a change here affects later sales only.")
        .modal_width("md")
        .modal_submit_action_label("Save")
        .fill_form(|_| async {
            let pos = pos_settings::for_current_tenant().await?;

            Ok(json!({
                "given": pos.employee_commission_given,
                "rate": TenantSetting::commission_rate(Some(pos.employee_commission_rate)),
            }))
        })
        .schema([
            Toggle::make("given")
                .label("Give commission")
                .live()
                .helper_text("Off: employees earn sale points only."),
            TextInput::make("rate")
                .label("Commission rate")
                .numeric()
                .min_value(0)
                .max_value(100)
                .step(0.0001)
                .suffix("%")
                .default(TenantSetting::POS_DEFAULTS.employee_commission_rate)
                .required_when(|cx: Cx| cx.get("given").truthy())
                .disabled_when(|cx: Cx| !cx.get("given").truthy())
                .dehydrated()
                .helper_text("A percent of each sale. At 0.05%, a sale of 10,000 earns 5.00."),
        ])
        .action(save)
}

/// The button's label: what the workspace gives now.
async fn summary() -> laravel::Result<String> {
    if !pos_settings::employee_commission_given().await? {
        return Ok("Commission: off".to_owned());
    }
    let pos = pos_settings::for_current_tenant().await?;
    let rate = TenantSetting::commission_rate(Some(pos.employee_commission_rate));
    let rate = php::number_format(rate, 4);

    Ok(format!(
        "Commission: {}%",
        rate.trim_end_matches('0').trim_end_matches('.')
    ))
}

async fn save(cx: Cx) -> laravel::Result<()> {
    let Some(tenant) = context::current().tenant().await? else {
        Notification::make().title("No workspace selected.").danger().send(&cx);

        return Ok(());
    };
    let data = cx.data();
    let rate = data.at("rate");
    let rate = php::is_numeric(&rate.text()).then(|| rate.float());

    let mut values = Map::new();
    values.insert("employee_commission_given".to_owned(), data.at("given").truthy().into());
    values.insert(
        "employee_commission_rate".to_owned(),
        TenantSetting::commission_rate(rate).into(),
    );
    tenant_settings_writer::write(&tenant, "pos", &values).await?;
    Notification::make()
        .title("Commission settings saved.")
        .success()
        .send(&cx);

    Ok(())
}
