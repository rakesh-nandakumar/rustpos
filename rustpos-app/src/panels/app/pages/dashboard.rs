//! `App\Filament\Pages\Dashboard`: where who may see it lands.

use admin::prelude::*;

pub struct Dashboard;

#[async_trait]
impl Page for Dashboard {
    fn kind(&self) -> PageKind {
        PageKind::Dashboard
    }

    fn navigation(&self) -> Option<Navigation> {
        Some(Navigation {
            label: "Dashboard",
            icon: "heroicon-o-home",
            sort: -2,
            ..Navigation::default()
        })
    }

    async fn can_access(&self, _cx: &Cx) -> laravel::Result<bool> {
        allows("dashboard.access").await
    }

    /// The banner widget greets the user instead.
    async fn heading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some(String::new()))
    }
}
