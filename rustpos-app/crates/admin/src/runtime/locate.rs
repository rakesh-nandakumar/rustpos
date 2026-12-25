//! Finding a screen by the name in its snapshot.

use futures_util::future::BoxFuture;
use laravel::str::Str;
use serde_json::Value;

use crate::cx::Cx;
use crate::page::Page;
use crate::panel::{self, Panel};
use crate::registry;
use crate::resource::Resource;
use crate::screen::Screen;
use crate::value::State;
use crate::widget::Widget;

use super::host::{Host, label_of_class};
use super::pages::PageScreen;
use super::relation_managers::RelationScreen;
use super::widgets::WidgetScreen;

pub(crate) struct Located {
    pub screen: Box<dyn Screen>,
    pub host: Host,
}

/// The screen named `departments.edit`, `pages.dashboard`, `widgets.low-stock-widget` or
/// `suppliers.relations.products`, in the current panel only.
pub(crate) async fn screen(name: &str, params: &Value) -> laravel::Result<Located> {
    let panel = panel::current()?;
    if let Some(page) = page(panel, name) {
        return Ok(page);
    }
    if let Some(widget) = name.strip_prefix("widgets.") {
        return widget_of(panel, widget, params)
            .await?
            .ok_or_else(|| laravel::abort(404));
    }
    if let Some((resource, relation)) = name.split_once(".relations.") {
        return relation_of(panel, resource, relation, params).await;
    }
    let screen = panel.screens.iter().find(|screen| screen.name() == name);

    screen
        .map(|screen| Located {
            screen: Box::new(*screen),
            host: Host::default(),
        })
        .ok_or_else(|| laravel::abort(404))
}

fn page(panel: &Panel, name: &str) -> Option<Located> {
    if let Some(slug) = name.strip_prefix("pages.") {
        let page = panel.pages.iter().find(|page| page_name(**page) == slug)?;
        return Some(located(*page, name, ""));
    }
    let (slug, route) = name.rsplit_once('.')?;
    let resource = panel.resources.iter().find(|resource| resource.config().slug == slug)?;
    let route = resource.pages().into_iter().find(|page| page.name == route)?;

    Some(located(route.page, name, route.path))
}

/// The dashboard has no slug.
pub(crate) fn page_name(page: &dyn Page) -> &'static str {
    match page.slug() {
        "" => "dashboard",
        slug => slug,
    }
}

/// The page alone, for what doesn't depend on its address.
pub(crate) fn screen_of(page: &'static dyn Page) -> Box<dyn Screen> {
    located(page, page_name(page), "").screen
}

fn located(page: &'static dyn Page, name: &str, path: &'static str) -> Located {
    Located {
        screen: Box::new(PageScreen {
            page,
            name: name.to_owned(),
            path,
        }),
        host: host_of(page),
    }
}

fn host_of(page: &'static dyn Page) -> Host {
    match page.resource() {
        Some(resource) => Host {
            page: Some(page),
            ..host_of_resource(resource)
        },
        None => Host {
            page: Some(page),
            ..Host::default()
        },
    }
}

fn host_of_resource(resource: &'static dyn Resource) -> Host {
    let config = resource.config();

    Host {
        resource: Some(resource),
        model: config.model,
        label: config.label.to_owned(),
        plural_label: config.plural_label.to_owned(),
        ..Host::default()
    }
}

/// The page that a widget or a relation manager is on, with its record, once the user may see it.
fn owner_of(params: &Value) -> BoxFuture<'_, laravel::Result<(&'static dyn Page, Cx)>> {
    Box::pin(async move {
        let owner = page(panel::current()?, &params.at("page").text()).ok_or_else(|| laravel::abort(404))?;
        let page = owner.host.page.ok_or_else(|| laravel::abort(404))?;
        let mut state = params.at("table").clone();
        crate::value::set(&mut state, "record", params.at("record").clone());
        let cx = Cx::new(state, params.clone(), owner.screen.operation()).hosted(owner.host);
        owner.screen.boot(&cx).await?;
        owner.screen.authorize(&cx).await?;

        Ok((page, cx))
    })
}

async fn widget_of(panel: &'static Panel, name: &str, params: &Value) -> laravel::Result<Option<Located>> {
    let (page, cx) = owner_of(params).await?;
    let mut widgets: Vec<&'static dyn Widget> = page.header_widgets(&cx).await?;
    widgets.extend(page.footer_widgets(&cx).await?);
    widgets.extend(panel.widgets.iter().chain(&panel.embedded_widgets).copied());

    Ok(widgets
        .into_iter()
        .find(|widget| widget.name() == name)
        .map(|widget| Located {
            screen: Box::new(WidgetScreen {
                widget,
                record: cx.screen_record(),
            }),
            host: Host::default(),
        }))
}

async fn relation_of(panel: &Panel, slug: &str, name: &str, params: &Value) -> laravel::Result<Located> {
    let missing = || laravel::abort(404);
    let resource = panel
        .resources
        .iter()
        .find(|resource| resource.config().slug == slug)
        .ok_or_else(missing)?;
    let relation = resource
        .relations()
        .into_iter()
        .find(|relation| relation.relationship() == name);
    let relation = relation.ok_or_else(missing)?;
    let (page, cx) = owner_of(params).await?;
    if page.resource().map(|owner| owner.config().slug) != Some(slug) {
        return Err(missing());
    }
    let owner = cx.screen_record().ok_or_else(missing)?;
    let model = registry::model(owner.class())?.relation(name)?.class;
    let label = label_of_class(model);

    Ok(Located {
        host: Host {
            page: Some(page),
            relation: Some(relation),
            model,
            plural_label: label.plural(),
            label,
            record_title: relation.record_title().map(str::to_owned),
            ..Host::default()
        },
        screen: Box::new(RelationScreen {
            relation,
            resource: *resource,
            page: page.kind(),
            owner,
        }),
    })
}

/// The page's own handle, for a widget that reads the page's table: `InteractsWithPageTable`.
pub(crate) async fn page_of_widget(cx: &Cx) -> laravel::Result<(PageScreen, Cx)> {
    let (page, page_cx) = owner_of(cx.params()).await?;
    let screen = PageScreen {
        page,
        name: cx.param("page").text(),
        path: "",
    };

    Ok((screen, page_cx))
}
