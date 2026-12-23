//! `Filament\Panel`: the tenant panel at `/{tenant}/app` and Master Control at `/admin`.

use std::sync::OnceLock;

use crate::page::Page;
use crate::record::Record;
use crate::resource::{Resource, Route};
use crate::value::State;
use crate::widget::Widget;

use data::support::exceptions;
use data::tenancy::context;

/// What a panel has. Its look and its menu's order are in the application's `panels` module.
pub struct Panel {
    /// `app` or `admin`.
    pub id: &'static str,
    /// The path after the tenant's: `app`.
    pub path: &'static str,
    /// Whether the address starts with the tenant's slug.
    pub tenant: bool,
    pub resources: Vec<&'static dyn Resource>,
    pub pages: Vec<&'static dyn Page>,
    pub widgets: Vec<&'static dyn Widget>,
    /// `->navigationGroups([..])`, in their order.
    pub navigation_groups: Vec<&'static str>,
}

static PANELS: OnceLock<Vec<Panel>> = OnceLock::new();

/// Gives the kit its panels. The application calls it once, when it starts.
pub fn install(panels: Vec<Panel>) {
    // A second application in the same test process installs the same panels.
    let _ = PANELS.set(panels);
}

/// The panel of the current request: Master Control in the central context, else the tenant's.
pub fn current() -> laravel::Result<&'static Panel> {
    let central = context::current().is_central();

    PANELS
        .get()
        .and_then(|panels| panels.iter().find(|panel| panel.tenant != central))
        .ok_or_else(|| exceptions::logic("no panel is installed for this context"))
}

impl Panel {
    /// The panel's address: `/acme/app`.
    pub async fn url(&self) -> laravel::Result<String> {
        if !self.tenant {
            return Ok(format!("/{}", self.path));
        }
        let tenant = context::current().tenant().await?;
        let tenant = tenant.ok_or_else(|| exceptions::logic("the tenant panel has no tenant"))?;

        Ok(format!("/{}/{}", tenant.slug, self.path))
    }
}

/// `Resource::getUrl($page, ['record' => $record])`.
pub(crate) async fn resource_url(
    slug: &str,
    routes: &[Route],
    page: &str,
    record: Option<&Record>,
) -> laravel::Result<String> {
    let route = routes
        .iter()
        .find(|route| route.name == page)
        .ok_or_else(|| exceptions::logic(format!("the resource [{slug}] has no page [{page}]")))?;
    let key = record.map(|record| record.key().text()).unwrap_or_default();
    let path = route.path.replace("{record}", &key);

    Ok(format!("{}/{slug}{}", current()?.url().await?, path.trim_end_matches('/')))
}

/// A page's address, by its slug: `Pos::getUrl()`.
pub async fn page_url(slug: &str) -> laravel::Result<String> {
    Ok(format!("{}/{slug}", current()?.url().await?).trim_end_matches('/').to_owned())
}
