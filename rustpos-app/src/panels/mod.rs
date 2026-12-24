//! The two panels of point-filament: `app/Providers/Filament`. To add a resource, a page or a
//! widget, follow `CONVERTING.md`.

pub mod app;
pub mod central;
pub mod device_sessions;
mod look;
pub mod permission_picker;
pub mod report_date_range;

use admin::runtime::Look;
use laravel::session::Session;

use crate::tenancy::context;

/// Gives the kit its models and panels. The application calls it once, when it starts.
pub fn install() {
    registry::install();
    admin::panel::install(vec![app::panel(), central::panel()]);
}

/// The brand, colours and render hooks around the screen named `screen`.
pub async fn look(screen: &str, session: &Session) -> laravel::Result<Look> {
    match context::current().is_central() {
        true => central::look().await,
        false => app::look(screen, session).await,
    }
}
