//! The component nodes of `KIT.md`, and the requests that a component answers.

use std::collections::HashSet;
use std::sync::Arc;

use futures_util::future::BoxFuture;
use serde_json::{Map, Value, json};

use super::tree::{Container, Node};
use super::{Kind, Schema, state};
use crate::action::Action;
use crate::cx::Cx;
use crate::runtime::embed::embed;
use crate::runtime::views;
use crate::table::cell;
use crate::value::{self, State, html_text};

/// Properties that only the server reads, or that are elsewhere in the node.
const KEPT_BACK: [&str; 47] = [
    "accepted",
    "afterOrEqual",
    "after",
    "alphaDash",
    "alphaNum",
    "before",
    "beforeOrEqual",
    "confirmed",
    "currentPassword",
    "defaultItems",
    "dehydrated",
    "dehydratedWhenHidden",
    "different",
    "directory",
    "disableOptionWhen",
    "disabled",
    "disk",
    "distinct",
    "gt",
    "gte",
    "hidden",
    "in",
    "itemLabel",
    "key",
    "lazy",
    "lt",
    "lte",
    "options",
    "orderColumn",
    "regex",
    "required",
    "requiredIf",
    "requiredWith",
    "same",
    "saved",
    "screen",
    "searchColumns",
    "separator",
    "storeFiles",
    "validationAttribute",
    "validationMessages",
    "view",
    "viewData",
    "visibility",
    "visible",
    "date",
    "money",
];

/// What the wrapper of an entry shows. Its `cell` has the rest.
const OF_ENTRY: [&str; 21] = [
    "columnSpan",
    "columnStart",
    "columns",
    "contained",
    "extraAttributes",
    "helperText",
    "hiddenJs",
    "hiddenLabel",
    "hint",
    "hintColor",
    "hintIcon",
    "hintIconTooltip",
    "id",
    "inlineLabel",
    "openUrlInNewTab",
    "placeholder",
    "tableColumns",
    "tooltip",
    "url",
    "verticalAlignment",
    "visibleJs",
];

impl Schema {
    /// The nodes of its visible components.
    pub async fn render(&self, cx: &Cx) -> laravel::Result<Vec<Value>> {
        draw(&self.root(cx).await?).await
    }

    /// `callSchemaComponent`: `getSearchResults`, `getOptionLabels`, an upload.
    pub async fn call(&self, cx: &Cx, key: &str, method: &str, arguments: &[Value]) -> laravel::Result<Value> {
        let Some(node) = find(self.root(cx).await?, key.to_owned()).await? else {
            return Ok(Value::Null);
        };
        let argument = arguments.first().cloned().unwrap_or_default();

        match (method, node.kind) {
            ("getSearchResults", Kind::Select) => node.search(&argument.text()).await,
            ("getOptionLabels", Kind::Select) => Ok(as_pairs(node.chosen().await?)),
            ("removeUploadedFile", Kind::FileUpload) if !node.disabled().await? => {
                node.cx
                    .forget_property(&super::tree::join(node.path(), &argument.text()));

                Ok(Value::Null)
            }
            // Every upload of the app keeps its files itself, so none of them has a stored one to show.
            ("loadStateFile" | "removeUploadedFile", Kind::FileUpload) => Ok(Value::Null),
            _ => Err(laravel::abort(404)),
        }
    }

    /// An action of the component with this key, its repeater row actions included, and the `Cx`
    /// that its closures get.
    pub async fn action(&self, cx: &Cx, key: &str, name: &str) -> laravel::Result<Option<(Action, Cx)>> {
        let Some(node) = find(self.root(cx).await?, key.to_owned()).await? else {
            return Ok(None);
        };
        if let Some(action) = node.find_action(name) {
            return Ok(Some((action, node.cx.clone())));
        }

        match (node.kind, name) {
            (Kind::Select, "createOption") => Ok(node
                .create_option_action()
                .await?
                .map(|action| (action, node.cx.without_record()))),
            (Kind::Repeater, name) => Ok(node.item_action(name).await?.map(|action| (action, node.cx.clone()))),
            _ => Ok(None),
        }
    }
}

fn as_pairs(choices: Vec<(Value, String)>) -> Value {
    choices
        .into_iter()
        .map(|(value, label)| json!([value, label]))
        .collect()
}

/// The visible component with this key.
fn find(container: Arc<Container>, key: String) -> BoxFuture<'static, laravel::Result<Option<Node>>> {
    Box::pin(async move {
        for node in container.nodes() {
            if node.hidden().await? {
                continue;
            }
            if node.place().await? == key {
                return Ok(Some(node));
            }
            for child in node.containers().await? {
                if let Some(node) = find(child, key.clone()).await? {
                    return Ok(Some(node));
                }
            }
        }

        Ok(None)
    })
}

/// The visible components of a schema.
fn draw(container: &Arc<Container>) -> BoxFuture<'_, laravel::Result<Vec<Value>>> {
    Box::pin(async move {
        let mut nodes = Vec::new();
        for node in container.nodes() {
            if !node.hidden().await? {
                nodes.extend(node.draw().await?);
            }
        }

        Ok(nodes)
    })
}

/// Sets a value that there is. HTML goes under the name with `Html`.
fn put(map: &mut Map<String, Value>, name: &str, value: Value) {
    if let Some(html) = html_text(&value) {
        map.insert(format!("{name}Html"), html.into());
    } else if !value.is_null() && value != "" {
        map.insert(name.to_owned(), value);
    }
}

impl Node {
    /// Its node, or `None` for an `Actions` whose actions are all hidden.
    async fn draw(&self) -> laravel::Result<Option<Value>> {
        let key = self.place().await?;
        let actions = self.draw_actions(&key).await?;
        if self.kind == Kind::Actions && actions.is_empty() {
            return Ok(None);
        }
        let mut node = Map::new();
        node.insert("type".to_owned(), json!(self.kind));
        node.insert("key".to_owned(), key.clone().into());
        if self.has_path() {
            node.insert("path".to_owned(), self.path().into());
        }
        if self.kind.is_field() || self.kind.is_entry() {
            put(&mut node, "label", self.label().await?);
        }
        if self.kind.is_field() {
            node.insert("required".to_owned(), self.flag("required").await?.into());
            node.insert("disabled".to_owned(), self.disabled().await?.into());
        }
        node.insert("props".to_owned(), self.draw_props().await?.into());
        if !actions.is_empty() {
            node.insert("actions".to_owned(), actions.into());
        }
        self.draw_content(&key, &mut node).await?;

        Ok(Some(node.into()))
    }

    async fn draw_props(&self) -> laravel::Result<Map<String, Value>> {
        let mut props = Map::new();
        let is_entry = self.kind.is_entry();
        for name in self.props.names() {
            if if is_entry {
                OF_ENTRY.contains(&name)
            } else {
                !KEPT_BACK.contains(&name)
            } {
                put(&mut props, name, self.prop(name).await?);
            }
        }
        if !matches!(self.kind, Kind::Tab | Kind::Tabs) {
            props.shift_remove("label");
            props.shift_remove("labelHtml");
        }

        Ok(props)
    }

    /// What only its kind of component has.
    async fn draw_content(&self, key: &str, node: &mut Map<String, Value>) -> laravel::Result<()> {
        match self.kind {
            Kind::Select | Kind::Radio | Kind::CheckboxList | Kind::ToggleButtons => self.draw_options(node).await?,
            Kind::Repeater => self.draw_repeater(key, node).await?,
            Kind::RepeatableEntry => {
                let mut rows = Vec::new();
                for item in self.containers().await? {
                    rows.push(row_node(&item, draw(&item).await?));
                }
                node.insert("rows".to_owned(), rows.into());
            }
            Kind::KeyValueEntry => {
                node.insert("pairs".to_owned(), self.key_values().await?);
            }
            Kind::TextEntry | Kind::IconEntry | Kind::Placeholder if !self.props.has("view") => {
                let kind = if self.kind == Kind::IconEntry {
                    "IconEntry"
                } else {
                    "TextEntry"
                };
                let cx = self.cx.with_state(self.entry_state().await?);
                let cell = cell::render(kind, &self.props, self.hooks.format.as_ref(), &cx).await?;
                // An empty entry's placeholder is its cell's: the wrapper doesn't say it again.
                if cell.get("placeholder").is_some()
                    && let Some(Value::Object(props)) = node.get_mut("props")
                {
                    props.shift_remove("placeholder");
                }
                node.insert("cell".to_owned(), cell);
            }
            Kind::EmbeddedTable => {
                if let Some(table) = self.host_table().await? {
                    node.insert("table".to_owned(), table);
                }
            }
            Kind::Embedded => {
                let screen = self.prop("screen").await?.text();
                let is_lazy = self.flag("lazy").await?;
                if let Value::Object(embedded) = embed(&self.cx, key, &screen, json!({}), is_lazy).await? {
                    node.extend(embedded);
                }
            }
            _ => {}
        }
        if self.props.has("view") {
            node.insert("html".to_owned(), self.draw_view(key).await?.into());
        }
        if !matches!(self.kind, Kind::Repeater | Kind::RepeatableEntry) && !self.children.is_empty() {
            let mut children = Vec::new();
            for container in self.containers().await? {
                children.extend(draw(&container).await?);
            }
            node.insert("children".to_owned(), children.into());
        }

        Ok(())
    }

    async fn draw_options(&self, node: &mut Map<String, Value>) -> laravel::Result<()> {
        let options = self.options().await?;
        if let Some(options) = &options {
            if self.props.has("disableOptionWhen") {
                let mut disabled = Vec::new();
                for (value, _) in super::options::flat(options) {
                    if self.is_option_disabled(&value).await? {
                        disabled.push(value);
                    }
                }
                node.insert("disabledOptions".to_owned(), disabled.into());
            }
            node.insert("options".to_owned(), options.clone());
        }
        if self.kind == Kind::Select && (options.is_none() || self.hooks.search.is_some()) {
            node.insert("selectedLabels".to_owned(), as_pairs(self.chosen().await?));
        }

        Ok(())
    }

    async fn draw_repeater(&self, key: &str, node: &mut Map<String, Value>) -> laravel::Result<()> {
        let mut rows = Vec::new();
        for row in self.containers().await? {
            let children = draw(&row).await?;
            let mut node = row_node(&row, children);
            if self.props.has("itemLabel") {
                let cx = self.cx.with_state(state::snapshot(&row).await?);
                if let Some(label) = self.props.text("itemLabel", &cx).await? {
                    node["label"] = label.into();
                }
            }
            rows.push(node);
        }
        node.insert("rows".to_owned(), rows.into());

        let context = json!({ "schemaComponent": key });
        let mut actions = Map::new();
        for name in ["add", "clone", "delete", "moveUp", "moveDown", "reorder"] {
            if let Some(action) = self.item_action(name).await?
                && let Some(action) = action.render(&self.cx, &context).await?
            {
                actions.insert(name.to_owned(), action);
            }
        }
        node.insert("itemActions".to_owned(), actions.into());

        Ok(())
    }

    /// Its actions by where they stand.
    async fn draw_actions(&self, key: &str) -> laravel::Result<Map<String, Value>> {
        let context = json!({ "schemaComponent": key });
        let mut places = Map::new();
        for (place, action) in &self.actions {
            let (view, size) = match (*place, self.kind) {
                ("prefix" | "suffix", _) => ("iconButton", "sm"),
                ("hint", _) | ("header" | "footer", Kind::Section | Kind::Callout) => ("link", "sm"),
                _ => ("button", "md"),
            };
            if let Some(node) = action.render_as(&self.cx, &context, view, size).await? {
                add(&mut places, place, node);
            }
        }
        if self.kind == Kind::Select
            && let Some(action) = self.create_option_action().await?
            && let Some(node) = action
                .render_as(&self.cx.without_record(), &context, "iconButton", "sm")
                .await?
        {
            add(&mut places, "suffix", node);
        }

        Ok(places)
    }

    /// A `KeyValueEntry`'s texts. Filament shows a value that isn't a scalar as JSON.
    async fn key_values(&self) -> laravel::Result<Value> {
        let state = self.entry_state().await?;
        let text = |value: &Value| match value {
            Value::Array(_) | Value::Object(_) => value.to_string(),
            value => value.text(),
        };

        Ok(value::entries(&state)
            .iter()
            .map(|(key, value)| json!([key, text(value)]))
            .collect())
    }

    /// The page's own table: `EmbeddedTable::make()`.
    async fn host_table(&self) -> laravel::Result<Option<Value>> {
        let Some(page) = self.cx.host().page else {
            return Ok(None);
        };

        match page.table(&self.cx).await? {
            Some(table) => table.render(&self.cx).await.map(Some),
            None => Ok(None),
        }
    }

    /// Its Jinja view, with the variables that `$getState()` and its like became.
    /// What the editors that draw their own rows show below them: the messages of the field and of
    /// everything in it, each once.
    fn errors_inside(&self) -> Vec<String> {
        let inside = format!("{}.", self.path());
        let mut messages = Vec::new();
        for (path, of_path) in self.cx.errors() {
            if path == self.path() || path.starts_with(&inside) {
                messages.extend(of_path);
            }
        }
        let mut seen = HashSet::new();
        messages.retain(|message: &String| seen.insert(message.clone()));

        messages
    }

    async fn draw_view(&self, key: &str) -> laravel::Result<String> {
        let Some(view) = self.props.text("view", &self.cx).await? else {
            return Ok(String::new());
        };
        let state = if self.kind.is_entry() {
            self.entry_state().await?
        } else {
            self.state()
        };
        let mut data = json!({
            "state": state,
            "get_state": state,
            "state_path": self.path(),
            "get_state_path": self.path(),
            "get_key": key,
            "get_id": key,
            "operation": self.cx.operation(),
            "record": self.cx.any_record().map(|record| record.to_json()),
            "errors": { "get_messages": { "filter_flatten_unique": self.errors_inside() } },
        });
        if self.kind.is_field() {
            let field = json!({
                "label": self.label().await?,
                "required": self.flag("required").await?,
                "helper_text": self.prop("helperText").await?,
                "hidden_label": self.flag("hiddenLabel").await?,
                "state_path": self.path(),
                "id": key,
                "errors": self.cx.errors().get(self.path()).cloned().unwrap_or_default(),
            });
            data["field"] = field;
            data["is_disabled"] = self.disabled().await?.into();
            data["get_field_wrapper_view"] = "field-wrapper".into();
            // `$applyStateBindingModifiers('wire:model')`.
            data["wire_model"] = match self.props.get("live", &self.cx).await? {
                Value::Null => "wire:model".into(),
                Value::Number(wait) => format!("wire:model.live.debounce.{wait}ms").into(),
                live if live == "blur" => "wire:model.blur".into(),
                _ => "wire:model.live".into(),
            };
        }
        if self.kind.is_entry() {
            data["entry"] = json!({ "get_state": state });
        }
        for (name, value) in value::entries(&self.props.get("viewData", &self.cx.with_state(state)).await?) {
            data[name] = value;
        }

        views::render(&view, &data)
    }
}

fn add(places: &mut Map<String, Value>, place: &str, node: Value) {
    let nodes = places.entry(place).or_insert_with(|| json!([]));
    if let Value::Array(nodes) = nodes {
        nodes.push(node);
    }
}

fn row_node(row: &Container, children: Vec<Value>) -> Value {
    let path = row.path();

    json!({ "key": path.rsplit('.').next(), "path": path, "children": children })
}
