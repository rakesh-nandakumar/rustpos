//! `App\Filament\Widgets`: the two cards that greet whoever opens the dashboard.

use admin::prelude::*;
use admin::widget::{Widget, WidgetKind};

use services::pwa::tenant_branding;

use crate::panels::look;
use crate::tenancy::context;

pub struct AccountBannerWidget;

#[async_trait]
impl Widget for AccountBannerWidget {
    fn name(&self) -> &'static str {
        "account-banner-widget"
    }

    fn kind(&self) -> WidgetKind {
        WidgetKind::View
    }

    fn sort(&self) -> i32 {
        -200
    }

    fn column_span(&self) -> Value {
        "full".into()
    }

    fn view(&self) -> Option<&'static str> {
        Some("filament.widgets.account-banner")
    }

    async fn view_data(&self, _cx: &Cx) -> laravel::Result<Value> {
        let Some(user) = context::current().user() else {
            return Ok(json!({ "user": null }));
        };
        let colors = tenant_branding::current_theme().await?.filament_colors();
        let gray = colors
            .0
            .iter()
            .find(|(name, _)| *name == "gray")
            .map(|(_, ramp)| ramp.clone())
            .unwrap_or_default();
        let url = admin::panel::current()?.url().await?;

        Ok(json!({
            "user": true,
            "filament_get_user_name": user.name,
            "filament_get_user_avatar_url": look::avatar(&user.name, &gray),
            "filament_has_profile": true,
            "filament_get_profile_url": format!("{url}/profile"),
            "filament_get_logout_url": format!("{url}/logout"),
        }))
    }
}

pub struct ClockWidget;

#[async_trait]
impl Widget for ClockWidget {
    fn name(&self) -> &'static str {
        "clock-widget"
    }

    fn kind(&self) -> WidgetKind {
        WidgetKind::View
    }

    fn sort(&self) -> i32 {
        -150
    }

    fn column_span(&self) -> Value {
        "full".into()
    }

    fn view(&self) -> Option<&'static str> {
        Some("filament.widgets.clock-widget")
    }

    async fn view_data(&self, _cx: &Cx) -> laravel::Result<Value> {
        let context = context::current();

        Ok(json!({ "timezone": context.timezone().await?, "locale_tag": context.locale_tag().await? }))
    }
}
