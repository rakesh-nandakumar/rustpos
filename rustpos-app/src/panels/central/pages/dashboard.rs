//! `App\Filament\Central\Pages\Dashboard`: where an operator lands.

use admin::prelude::*;

use crate::panels::central::operator;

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
        Ok(operator().is_some_and(|admin| admin.is_active))
    }
}
