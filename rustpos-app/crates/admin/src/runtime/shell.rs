//! What surrounds a page: `Filament\Navigation\NavigationManager`, the brand and the user menu.

use std::collections::HashMap;

use serde::Serialize;
use serde_json::{Map, Value, json};

use crate::action::Action;
use crate::cx::Cx;
use crate::page::Page;
use crate::panel::{self, Panel};
use crate::resource::{Badge, Navigation, Resource};

use super::host::Host;
use super::locate::page_name;
use super::pages::draw_actions;

/// What the application's panel provider sets: its brand, colours and render hooks.
#[derive(Default)]
pub struct Look {
    pub brand: Brand,
    /// The theme's CSS variables.
    pub css: String,
    /// The HTML of the hooks in `<head>`.
    pub head: String,
    /// The HTML of the other render hooks, by name: `topbarEnd`.
    pub hooks: Map<String, Value>,
    /// `->assets([Js::make(..)])`: scripts that run once the page is drawn, by their address.
    pub scripts: Vec<String>,
    pub user: Option<Account>,
    pub notifications_url: Option<String>,
    pub unsaved_changes_alerts: bool,
}

#[derive(Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Brand {
    pub name: String,
    pub logo: Option<String>,
    pub logo_height: Option<String>,
    pub favicon: Option<String>,
}

pub struct Account {
    pub name: String,
    pub email: String,
    pub avatar: String,
    /// `getUserMenuItems()`, in order.
    pub menu: Vec<Action>,
}

/// The `Shell` of `KIT.md`, around the screen named `screen`.
pub async fn shell(screen: &str, look: Look) -> laravel::Result<Value> {
    let panel = panel::current()?;
    let user = match look.user {
        Some(user) => json!({
            "name": user.name,
            "email": user.email,
            "avatar": user.avatar,
            "menu": draw_menu(&user.menu).await?,
        }),
        None => Value::Null,
    };

    Ok(json!({
        "id": panel.id,
        "url": panel.url().await?,
        "brand": look.brand,
        "css": look.css,
        "head": look.head,
        "navigation": navigation(panel, screen).await?,
        "user": user,
        "hooks": look.hooks,
        "scripts": look.scripts,
        "notificationsUrl": look.notifications_url,
        "spa": panel.spa,
        "unsavedChangesAlerts": look.unsaved_changes_alerts,
    }))
}

async fn draw_menu(menu: &[Action]) -> laravel::Result<Vec<Value>> {
    let cx = Cx::new(json!({}), json!({}), "");
    let menu: Vec<Action> = menu
        .iter()
        .map(|action| action.clone().prop("view", "grouped"))
        .collect();

    draw_actions(&menu, &cx).await
}

/// A menu item before it has its place.
struct Item {
    navigation: Navigation,
    url: String,
    active: bool,
    badge: Option<Badge>,
}

impl Item {
    fn node(&self, children: Vec<Value>) -> Value {
        let badge = self.badge.as_ref();

        json!({
            "label": self.navigation.label,
            "icon": self.navigation.icon,
            "url": self.url,
            "active": self.active,
            "badge": badge.map(|badge| &badge.text),
            "badgeColor": badge.map(|badge| &badge.color),
            "badgeTooltip": badge.map(|badge| &badge.tooltip),
            "children": children,
        })
    }
}

/// The groups of the menu, with the items that the user may open.
async fn navigation(panel: &Panel, screen: &str) -> laravel::Result<Vec<Value>> {
    let mut items = Vec::new();
    for page in &panel.pages {
        items.extend(page_item(*page, screen).await?);
    }
    for resource in &panel.resources {
        items.extend(resource_item(*resource, screen).await?);
    }

    Ok(arrange(items, &panel.navigation_groups))
}

async fn page_item(page: &'static dyn Page, screen: &str) -> laravel::Result<Option<Item>> {
    let Some(navigation) = page.navigation() else {
        return Ok(None);
    };
    let host = Host {
        page: Some(page),
        ..Host::default()
    };
    let cx = Cx::new(json!({}), json!({}), "").hosted(host);
    if !page.should_register_navigation().await? || !page.can_access(&cx).await? {
        return Ok(None);
    }

    Ok(Some(Item {
        navigation,
        url: panel::page_url(page.slug()).await?,
        active: screen.strip_prefix("pages.") == Some(page_name(page)),
        badge: None,
    }))
}

async fn resource_item(resource: &'static dyn Resource, screen: &str) -> laravel::Result<Option<Item>> {
    let config = resource.config();
    let Some(navigation) = config.navigation.filter(|_| resource.has_page("index")) else {
        return Ok(None);
    };
    if !resource.should_register_navigation().await? || !resource.can_view_any().await? {
        return Ok(None);
    }

    Ok(Some(Item {
        navigation,
        url: resource.url("index", None).await?,
        active: screen.rsplit_once('.').is_some_and(|(slug, _)| slug == config.slug),
        badge: resource.navigation_badge().await?,
    }))
}

/// Items by their sort, then by group: those without one, the panel's groups in its order, and
/// the rest as they come.
fn arrange(mut items: Vec<Item>, order: &[&'static str]) -> Vec<Value> {
    items.sort_by_key(|item| item.navigation.sort);
    let mut groups: Vec<(Option<&'static str>, Vec<Item>)> = Vec::new();
    for item in items {
        let label = item.navigation.group;
        match groups.iter_mut().find(|(group, _)| *group == label) {
            Some((_, items)) => items.push(item),
            None => groups.push((label, vec![item])),
        }
    }
    groups.sort_by_key(|(label, _)| match label {
        None => 0,
        Some(label) => 1 + order.iter().position(|group| group == label).unwrap_or(order.len()),
    });

    groups
        .into_iter()
        .map(|(label, items)| (label, nest(items)))
        .filter(|(_, items)| !items.is_empty())
        .map(|(label, items)| json!({ "label": label, "icon": null, "collapsible": true, "items": items }))
        .collect()
}

/// Puts each item with a parent under it. One whose parent isn't there isn't shown.
fn nest(items: Vec<Item>) -> Vec<Value> {
    let (parents, children): (Vec<_>, Vec<_>) = items.into_iter().partition(|item| item.navigation.parent.is_none());
    let mut by_parent: HashMap<&str, Vec<Value>> = HashMap::new();
    for child in children {
        let parent = child.navigation.parent.unwrap_or_default();
        by_parent.entry(parent).or_default().push(child.node(Vec::new()));
    }

    parents
        .into_iter()
        .map(|parent| parent.node(by_parent.remove(parent.navigation.label).unwrap_or_default()))
        .collect()
}
