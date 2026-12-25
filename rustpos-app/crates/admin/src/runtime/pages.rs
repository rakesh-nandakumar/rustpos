//! `Filament\Resources\Pages` and `Filament\Pages\Page` as screens.

use async_trait::async_trait;
use laravel::db::col;
use serde_json::{Map, Value, json};

use crate::action::Action;
use crate::cx::{Cx, Halt};
use crate::notification::Notification;
use crate::page::{Page, PageKind};
use crate::record::Record;
use crate::registry;
use crate::resource::Resource;
use crate::schema::Schema;
use crate::screen::Screen;
use crate::table::Table;
use crate::value::{self, State};

use super::embed::embed;
use super::host::title_case;
use super::mounted::validate;
use super::{tables, url};

pub(crate) struct PageScreen {
    pub page: &'static dyn Page,
    /// `departments.edit`.
    pub name: String,
    /// `/{record}/edit`.
    pub path: &'static str,
}

impl PageScreen {
    fn kind(&self) -> PageKind {
        self.page.kind()
    }

    pub fn resource(&self) -> Option<&'static dyn Resource> {
        self.page.resource()
    }

    fn has_record(&self) -> bool {
        self.path.contains("{record}")
    }

    /// `static::getResource()`, on the pages that can't be without one.
    fn own_resource(&self) -> laravel::Result<&'static dyn Resource> {
        self.resource()
            .ok_or_else(|| data::support::exceptions::logic(format!("the page [{}] has no resource", self.name)))
    }

    /// `resolveRecord($key)`: a row outside the resource's query is a 404.
    async fn load_record(&self, cx: &Cx) -> laravel::Result<()> {
        let known = cx.property("record");
        let key = if known.filled() {
            known
        } else {
            cx.param("record").clone()
        };
        let missing = || laravel::abort(404);
        let id = key.text().parse::<i64>().map_err(|_| missing())?;
        let resource = self.own_resource()?;
        let model = resource.model()?;
        let query = resource
            .query()
            .await?
            .filter(col(format!("{}.{}", model.table, model.key)).eq(id));
        let record = query.rows(0, Some(1)).await?.pop().ok_or_else(missing)?;
        cx.set_property("record", record.key());
        cx.set_record(record);

        Ok(())
    }

    // Schemas.

    async fn form(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        let form = match (self.page.form(cx).await?, self.kind(), self.resource()) {
            (Some(form), ..) => form,
            (None, PageKind::CreateRecord | PageKind::EditRecord | PageKind::ViewRecord, Some(resource)) => {
                resource.form(cx).await?.with_two_columns()
            }
            _ => return Ok(None),
        };
        let mut form = self.owned(form, cx);
        if form.state_path.is_empty() {
            form.state_path = "data".to_owned();
        }
        if self.kind() == PageKind::ViewRecord {
            form.props.set("disabled", crate::props::dynamic(true));
        }

        Ok(Some(form))
    }

    async fn infolist(&self, cx: &Cx) -> laravel::Result<Option<Schema>> {
        let infolist = match (self.page.infolist(cx).await?, self.kind(), self.resource()) {
            (Some(infolist), ..) => Some(infolist),
            (None, PageKind::ViewRecord, Some(resource)) => resource.infolist(cx).await?,
            _ => None,
        };

        Ok(infolist
            .filter(|infolist| !infolist.components.is_empty())
            .map(|infolist| self.owned(infolist.with_two_columns(), cx)))
    }

    /// The schema with the page's record and operation.
    fn owned(&self, mut schema: Schema, cx: &Cx) -> Schema {
        schema.record = cx.screen_record();
        schema.model = cx.host().model;
        schema.operation = self.operation();
        schema
    }

    async fn required_form(&self, cx: &Cx) -> laravel::Result<Schema> {
        let form = self.form(cx).await?;

        Ok(form
            .unwrap_or_else(|| Schema::components([]).state_path("data"))
            .named("form"))
    }

    /// `fillForm()`, with its hooks.
    async fn fill_form(&self, cx: &Cx) -> laravel::Result<()> {
        self.page.before_fill(cx).await?;
        let data = match (self.kind(), cx.screen_record()) {
            (PageKind::EditRecord | PageKind::ViewRecord, Some(record)) => {
                Some(self.page.mutate_form_data_before_fill(cx, record.attributes()).await?)
            }
            _ => None,
        };
        self.required_form(cx).await?.fill(cx, data).await?;

        self.page.after_fill(cx).await
    }

    // Saving.

    /// `create(another: ..)`.
    async fn create(&self, cx: &Cx, another: bool) -> laravel::Result<()> {
        let resource = self.own_resource()?;
        let kept = match another {
            true => self.page.preserve_form_data_when_creating_another(&cx.property("data")),
            false => Value::Null,
        };

        self.page.before_validate(cx).await?;
        let form = self.required_form(cx).await?;
        validate(&form, cx).await?;
        let data = form.dehydrate(cx).await?;
        self.page.after_validate(cx).await?;
        let data = self.page.mutate_form_data_before_create(cx, data).await?;
        let cx = &cx.with_action(data.clone(), Value::Null);
        self.page.before_create(cx).await?;
        let record = match self.page.handle_record_creation(cx, &data).await? {
            Some(record) => record,
            None => (resource.model()?.create)(data).await?,
        };
        cx.set_record(record);
        self.required_form(cx).await?.save_relationships(cx).await?;
        self.page.after_create(cx).await?;

        self.notify(cx, "Created").await?;
        if !another {
            return self.leave(cx, self.redirect_after_create(cx, resource).await?).await;
        }
        cx.forget_record();
        self.fill_form(cx).await?;
        for (name, value) in value::entries(&kept) {
            cx.set_property(&format!("data.{name}"), value);
        }

        Ok(())
    }

    async fn redirect_after_create(&self, cx: &Cx, resource: &dyn Resource) -> laravel::Result<String> {
        if let Some(url) = self.page.redirect_url(cx).await? {
            return Ok(url);
        }
        let record = cx.screen_record().ok_or_else(|| laravel::abort(404))?;
        if resource.has_page("view") && resource.can_view(&record).await? {
            return resource.url("view", Some(&record)).await;
        }
        if resource.has_page("edit") && resource.can_edit(&record).await? {
            return resource.url("edit", Some(&record)).await;
        }

        resource.url("index", None).await
    }

    /// `save()`.
    async fn save(&self, cx: &Cx) -> laravel::Result<()> {
        self.page.before_validate(cx).await?;
        let form = self.required_form(cx).await?;
        validate(&form, cx).await?;
        let data = form.dehydrate(cx).await?;
        self.page.after_validate(cx).await?;
        self.page.before_save(cx).await?;
        form.save_and_reload_relationships(cx).await?;
        let data = self.page.mutate_form_data_before_save(cx, data).await?;
        let cx = &cx.with_action(data.clone(), Value::Null);
        let record = cx.screen_record().ok_or_else(|| laravel::abort(404))?;
        let saved = match self.page.handle_record_update(cx, &record, &data).await? {
            Some(record) => record,
            None => (registry::model(record.class())?.update)(record, data).await?,
        };
        cx.set_record(saved);
        self.page.after_save(cx).await?;

        self.notify(cx, "Saved").await?;

        self.leave(cx, self.redirect_after_save(cx).await?).await
    }

    /// The page stays open, unless saving took away the right to edit the row.
    async fn redirect_after_save(&self, cx: &Cx) -> laravel::Result<String> {
        if let Some(url) = self.page.redirect_url(cx).await? {
            return Ok(url);
        }
        let resource = self.own_resource()?;
        let record = cx.screen_record().ok_or_else(|| laravel::abort(404))?;
        if resource.can_edit(&record).await? {
            return Ok(String::new());
        }
        if resource.has_page("view") && resource.can_view(&record).await? {
            return resource.url("view", Some(&record)).await;
        }

        resource.url("index", None).await
    }

    async fn leave(&self, cx: &Cx, url: String) -> laravel::Result<()> {
        if !url.is_empty() {
            let stays = url::is_in_app(&url);
            cx.redirect(url, stays);
        }

        Ok(())
    }

    async fn notify(&self, cx: &Cx, title: &str) -> laravel::Result<()> {
        let own = match self.kind() {
            PageKind::CreateRecord => self.page.created_notification(cx).await?,
            _ => self.page.saved_notification(cx).await?,
        };
        if let Some(notification) = own.unwrap_or_else(|| Some(Notification::make().success().title(title))) {
            notification.send(cx);
        }

        Ok(())
    }

    // Drawing.

    /// `getFormActions()`.
    async fn form_actions(&self, cx: &Cx) -> laravel::Result<Vec<Action>> {
        let mut actions = match self.kind() {
            PageKind::CreateRecord => vec![Action::make("create").label("Create").submit("form")],
            PageKind::EditRecord => vec![Action::make("save").label("Save changes").submit("form")],
            _ => return self.page.form_actions(cx, Vec::new()).await,
        };
        actions[0] = actions[0].clone().key_bindings(json!(["mod+s"]));
        if self.kind() == PageKind::CreateRecord && self.page.can_create_another() {
            actions.push(
                Action::make("createAnother")
                    .label("Create & create another")
                    .prop("call", "createAnother")
                    .key_bindings(json!(["mod+shift+s"]))
                    .color("gray"),
            );
        }
        let previous = match cx.property("previousUrl").filled_text() {
            Some(url) => url,
            None => self.own_resource()?.url("index", None).await?,
        };
        let back = format!("document.referrer ? window.history.back() : {}", url::opens(&previous));
        actions.push(
            Action::make("cancel")
                .label("Cancel")
                .alpine_click_handler(back)
                .color("gray"),
        );

        self.page.form_actions(cx, actions).await
    }

    /// `getRecordTitle()`.
    async fn record_title(&self, cx: &Cx) -> laravel::Result<String> {
        cx.host().title_of(cx.screen_record().as_ref()).await
    }

    async fn title(&self, cx: &Cx) -> laravel::Result<String> {
        if let Some(title) = self.page.title(cx).await? {
            return Ok(title);
        }
        let host = cx.host();

        Ok(match self.kind() {
            PageKind::ListRecords | PageKind::ManageRecords => title_case(&host.plural_label),
            PageKind::CreateRecord => format!("Create {}", title_case(&host.label)),
            PageKind::EditRecord => format!("Edit {}", self.record_title(cx).await?),
            PageKind::ViewRecord => format!("View {}", self.record_title(cx).await?),
            PageKind::Dashboard => "Dashboard".to_owned(),
            PageKind::Page => {
                let name = self.name.rsplit(['.', '/']).next().unwrap_or_default();
                title_case(&name.replace('-', " "))
            }
        })
    }

    async fn breadcrumbs(&self, cx: &Cx, title: &str) -> laravel::Result<Vec<Value>> {
        let crumb = |label: &str, url: Option<String>| json!({ "label": label, "url": url });
        let Some(resource) = self.resource() else {
            return Ok(Vec::new());
        };
        // `ManageRecords` has only its own crumb, which is empty.
        if self.kind() == PageKind::ManageRecords {
            return Ok(vec![crumb("", None)]);
        }
        let index = resource.url("index", None).await?;
        let mut crumbs = vec![crumb(&title_case(resource.config().plural_label), Some(index))];
        if let Some(record) = cx.screen_record().filter(|_| resource.config().record_title.is_some()) {
            let label = self.record_title(cx).await?;
            let url = if resource.has_page("view") && resource.can_view(&record).await? {
                Some(resource.url("view", Some(&record)).await?)
            } else if resource.has_page("edit") && resource.can_edit(&record).await? {
                Some(resource.url("edit", Some(&record)).await?)
            } else {
                None
            };
            crumbs.push(crumb(&label, url));
        }
        let own = match self.kind() {
            PageKind::ListRecords => "List",
            PageKind::CreateRecord => "Create",
            PageKind::EditRecord => "Edit",
            PageKind::ViewRecord => "View",
            _ => title,
        };
        crumbs.push(crumb(own, None));

        Ok(crumbs)
    }

    /// `getRecordSubNavigation($page)`: the record's own pages, on each of them.
    async fn sub_navigation(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        let (Some(resource), Some(record)) = (self.resource(), cx.screen_record()) else {
            return Ok(Vec::new());
        };
        let routes = resource.pages();
        let mut items = Vec::new();
        for name in resource.record_sub_navigation() {
            let Some(route) = routes.iter().find(|route| route.name == name) else {
                continue;
            };
            let allowed = match route.page.kind() {
                PageKind::EditRecord => resource.can_edit(&record).await?,
                PageKind::ViewRecord => resource.can_view(&record).await?,
                _ => resource.can_view_any().await?,
            };
            if !allowed || !route.page.can_access(cx).await? {
                continue;
            }
            let (label, icon) = match route.page.kind() {
                PageKind::EditRecord => ("Edit", "heroicon-o-pencil-square"),
                PageKind::ViewRecord => ("View", "heroicon-o-eye"),
                _ => ("", ""),
            };
            let own = route.page.navigation().unwrap_or_default();
            let or = |text: &'static str, default| if text.is_empty() { default } else { text };
            items.push(json!({
                "label": or(own.label, label),
                "icon": Some(or(own.icon, icon)).filter(|icon| !icon.is_empty()),
                "url": resource.url(name, Some(&record)).await?,
                "active": self.path == route.path,
            }));
        }

        Ok(items)
    }

    /// The tabs above a table, and which one is open.
    async fn tabs(&self, cx: &Cx) -> laravel::Result<Value> {
        let tabs = self.page.tabs(cx).await?;
        if tabs.is_empty() {
            return Ok(Value::Null);
        }
        let items: Vec<Value> = tabs
            .into_iter()
            .map(|tab| {
                json!({
                    "key": tab.key, "label": tab.label, "badge": tab.badge, "badgeColor": tab.badge_color,
                    "icon": tab.icon,
                })
            })
            .collect();

        Ok(json!({ "active": cx.property("activeTab"), "items": items }))
    }

    /// The form, the infolist, the table, or the page's own content.
    async fn content(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        if let Some(content) = self.page.content(cx).await? {
            return self.owned(content, cx).named("content").render(cx).await;
        }
        if let Some(infolist) = self.infolist(cx).await? {
            return infolist.named("infolist").render(cx).await;
        }
        if let Some(form) = self.form(cx).await? {
            return form.named("form").render(cx).await;
        }

        Ok(match self.table(cx).await? {
            Some(table) => vec![json!({ "type": "EmbeddedTable", "key": "table", "table": table.render(cx).await? })],
            None => Vec::new(),
        })
    }

    /// The page's own view, and the screens inside it. The view only marks their places, so that it
    /// stays the same while they change.
    async fn html(&self, cx: &Cx) -> laravel::Result<(Option<String>, Vec<Value>)> {
        let Some(view) = self.page.view() else {
            return Ok((None, Vec::new()));
        };
        let mut data = cx.snapshot();
        let mut screens = Vec::new();
        for (key, screen, params) in self.page.embedded_screens(cx).await? {
            data[key.replace('-', "_")] = format!(r#"<div data-embedded="{key}" wire:ignore></div>"#).into();
            screens.push(embed(cx, key, screen, params, false).await?);
        }
        for (name, value) in value::entries(&self.page.view_data(cx).await?) {
            data[name] = value;
        }

        Ok((Some(super::views::render(view, &data)?), screens))
    }
}

/// The node of each action that shows.
pub(crate) async fn draw_actions(actions: &[Action], cx: &Cx) -> laravel::Result<Vec<Value>> {
    let mut nodes = Vec::new();
    for action in actions {
        nodes.extend(action.render(cx, &json!({})).await?);
    }

    Ok(nodes)
}

pub(crate) fn require(allowed: bool) -> laravel::Result<()> {
    if allowed { Ok(()) } else { Err(laravel::abort(403)) }
}

#[async_trait]
impl Screen for PageScreen {
    fn name(&self) -> String {
        self.name.clone()
    }

    fn operation(&self) -> &'static str {
        match self.kind() {
            PageKind::CreateRecord => "create",
            PageKind::EditRecord => "edit",
            PageKind::ViewRecord => "view",
            _ => "",
        }
    }

    async fn boot(&self, cx: &Cx) -> laravel::Result<()> {
        if self.has_record() {
            self.load_record(cx).await
        } else {
            Ok(())
        }
    }

    async fn authorize(&self, cx: &Cx) -> laravel::Result<()> {
        if let Some(resource) = self.resource() {
            require(resource.can_view_any().await?)?;
            match (self.kind(), cx.screen_record()) {
                (PageKind::CreateRecord, _) => require(resource.can_create().await?)?,
                (PageKind::EditRecord, Some(record)) => require(resource.can_edit(&record).await?)?,
                (PageKind::ViewRecord, Some(record)) => require(resource.can_view(&record).await?)?,
                _ => {}
            }
        }

        require(self.page.can_access(cx).await?)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        match self.kind() {
            PageKind::CreateRecord | PageKind::EditRecord => {
                self.fill_form(cx).await?;
                cx.set_property("previousUrl", cx.param("_previous").clone());
            }
            PageKind::ViewRecord if self.infolist(cx).await?.is_none() => self.fill_form(cx).await?,
            PageKind::ListRecords | PageKind::ManageRecords => {
                tables::read_address(cx);
                let first = self.page.tabs(cx).await?.into_iter().next().map(|tab| tab.key);
                let active = cx.param("tab").filled_text().or(first);
                cx.set_property("activeTab", json!(active));
            }
            _ => {}
        }
        if matches!(self.kind(), PageKind::EditRecord | PageKind::ViewRecord) {
            cx.set_property("activeRelationManager", cx.param("relation").clone());
        }
        self.page.mount(cx).await?;

        match self.table(cx).await? {
            Some(table) => table.mount(cx).await,
            None => Ok(()),
        }
    }

    async fn schemas(&self, cx: &Cx) -> laravel::Result<Vec<(&'static str, Schema)>> {
        let content = self.page.content(cx).await?.map(|content| self.owned(content, cx));
        let schemas = [
            ("content", content),
            ("infolist", self.infolist(cx).await?),
            ("form", self.form(cx).await?),
        ];

        Ok(schemas
            .into_iter()
            .filter_map(|(name, schema)| Some((name, schema?)))
            .collect())
    }

    async fn table(&self, cx: &Cx) -> laravel::Result<Option<Table>> {
        let table = match (self.page.table(cx).await?, self.kind(), self.resource()) {
            (Some(table), ..) => table,
            (None, PageKind::ListRecords | PageKind::ManageRecords, Some(resource)) => resource.table(cx).await?,
            _ => return Ok(None),
        };
        let tabs = self.page.tabs(cx).await?;

        tables::of_page(table, self, tabs, cx).await.map(Some)
    }

    async fn actions(&self, cx: &Cx) -> laravel::Result<Vec<Action>> {
        let mut actions = self.page.header_actions(cx).await?;
        actions.extend(self.page.actions(cx).await?);
        actions.extend(self.form_actions(cx).await?);

        Ok(actions)
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        if path == "activeTab" {
            cx.set_property("paginators.page", 1);
        }

        self.page.updated(cx, path).await
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        let saved = match (method, self.kind()) {
            ("create", PageKind::CreateRecord) => self.create(cx, arguments.first().is_some_and(State::truthy)).await,
            ("createAnother", PageKind::CreateRecord) => self.create(cx, true).await,
            ("save", PageKind::EditRecord) => self.save(cx).await,
            _ => return self.page.call(cx, method, arguments).await,
        };

        match saved {
            Err(error) if error.downcast_ref::<Halt>().is_some() => Ok(()),
            saved => saved,
        }
    }

    async fn render(&self, cx: &Cx) -> laravel::Result<Value> {
        let title = self.title(cx).await?;
        let heading = self.page.heading(cx).await?;
        let (html, screens) = self.html(cx).await?;
        let mut view = json!({
            "type": "page",
            "kind": self.kind(),
            "title": title,
            "heading": heading.as_ref().unwrap_or(&title),
            "subheading": self.page.subheading(cx).await?,
            "breadcrumbs": self.breadcrumbs(cx, &title).await?,
            "headerActions": draw_actions(&self.page.header_actions(cx).await?, cx).await?,
            "headerWidgets": self.widgets(cx, "header", self.page.header_widgets(cx).await?).await?,
            "headerWidgetsColumns": self.page.header_widgets_columns(),
            "footerWidgets": self.widgets(cx, "footer", self.page.footer_widgets(cx).await?).await?,
            "tabs": self.tabs(cx).await?,
            "content": self.content(cx).await?,
            "formActions": draw_actions(&self.form_actions(cx).await?, cx).await?,
            "stickyFormActions": self.page.form_actions_are_sticky(),
            "submit": match self.kind() {
                PageKind::CreateRecord => Some("create"),
                PageKind::EditRecord => Some("save"),
                _ => None,
            },
            "relationManagers": self.relation_managers(cx).await?,
            "subNavigation": self.sub_navigation(cx).await?,
            "maxContentWidth": self.page.max_content_width(),
            "html": html,
            "embedded": Some(screens).filter(|screens| !screens.is_empty()),
        });
        if self.kind() == PageKind::Dashboard && self.page.content(cx).await?.is_none() {
            view["content"] = self.widgets(cx, "dashboard", self.panel_widgets()?).await?.into();
        }

        Ok(without_nulls(view))
    }
}

pub(crate) fn without_nulls(view: Value) -> Value {
    match view {
        Value::Object(mut view) => {
            view.retain(|_, value| !value.is_null());
            view.into()
        }
        view => view,
    }
}

/// What a child screen of the page needs to find it again: `getWidgetData()`.
pub(crate) fn params_of_page(screen: &PageScreen, cx: &Cx) -> Map<String, Value> {
    let mut params = Map::new();
    params.insert("page".to_owned(), screen.name.clone().into());
    if let Some(record) = cx.screen_record() {
        params.insert("record".to_owned(), record_key(&record));
    }

    params
}

fn record_key(record: &Record) -> Value {
    record.key()
}
