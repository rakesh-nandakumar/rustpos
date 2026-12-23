//! `App\Services\MenuRenderer`: the part of the menu that a user may see.

use serde::Serialize;

use crate::models::central::Tenant;
use crate::models::promotions::DiscountAuthorization;
use crate::models::{MenuItem, User};
use crate::support::php;
use crate::tenancy::{Scoped, context};
use crate::{approval_passwords, cost_tracking, discount_limits, pos_settings};

/// Modules that stop making sense when the tenant runs in walk-in-only mode.
///
/// Only credit notes go. The customer directory stays in the menu deliberately: a walk-in business
/// still wants to look up past contacts and history, it just never attaches one to a sale.
const WALKIN_ONLY_HIDDEN_MODULES: &[&str] = &["isms_credit_notes"];

/// A link of the menu, or a group with at least one link.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct RenderedItem {
    pub id: u64,
    pub name: String,
    pub icon: Option<String>,
    pub href: Option<String>,
    pub route: Option<String>,
    pub children: Vec<RenderedItem>,
}

pub async fn for_user(user: &User) -> laravel::Result<Vec<RenderedItem>> {
    let items = MenuItem::scoped()
        .await?
        .filter(MenuItem::is_active.eq(true))
        .order_by(MenuItem::order)
        .order_by(MenuItem::id)
        .get()
        .await?;

    let mut hidden = Vec::new();
    if pos_settings::walkin_only().await? {
        hidden.extend(WALKIN_ONLY_HIDDEN_MODULES);
    }
    // Approval passwords only where the business uses them.
    if !pos_settings::approval_passwords_enabled().await? {
        hidden.push(approval_passwords::MODULE);
    }
    // Discount authorization codes only while the tills ask for them.
    if !discount_limits::enabled().await? {
        hidden.push(DiscountAuthorization::MODULE);
    }
    if !cost_tracking::enabled().await? {
        hidden.push("reports_sales_accumulation");
    }

    let menu = Menu {
        items,
        hidden,
        user,
        tenant: context::current().tenant().await?,
    };

    menu.below(None).await
}

struct Menu<'a, T> {
    items: Vec<MenuItem>,
    hidden: Vec<&'static str>,
    user: &'a User,
    tenant: Option<T>,
}

impl<T: std::ops::Deref<Target = Tenant>> Menu<'_, T> {
    async fn below(&self, parent_id: Option<u64>) -> laravel::Result<Vec<RenderedItem>> {
        let mut visible = Vec::new();
        for item in self.items.iter().filter(|item| item.parent_id == parent_id) {
            let children = Box::pin(self.below(Some(item.id))).await?;
            let shown = match &item.route_name {
                Some(_) => self.may_open(item).await?,
                None => !children.is_empty(),
            };
            if shown {
                visible.push(RenderedItem {
                    id: item.id,
                    name: item.name.clone(),
                    icon: item.icon.clone(),
                    href: self.href(item.route_name.as_deref()),
                    route: item.route_name.clone(),
                    children,
                });
            }
        }

        Ok(visible)
    }

    async fn may_open(&self, item: &MenuItem) -> laravel::Result<bool> {
        match item.module_key.as_deref() {
            None => Ok(true),
            Some(module) if self.hidden.contains(&module) => Ok(false),
            Some(module) => self.user.has_permission_to(&format!("{module}.access")).await,
        }
    }

    /// `route($name)` of a screen of the tenant's panel. The menu also names routes of an older
    /// app, which lead nowhere.
    fn href(&self, route: Option<&str>) -> Option<String> {
        let route = route.filter(|route| !php::empty(Some(route)))?;
        let screen = route.strip_prefix("filament.app.")?;
        let path = match screen.split_once('.')? {
            ("resources", resource) => resource.strip_suffix(".index").unwrap_or(resource),
            ("pages", page) => page,
            _ => return None,
        };

        Some(self.tenant.as_ref()?.url(&format!("/app/{}", path.replace('.', "/"))))
    }
}
