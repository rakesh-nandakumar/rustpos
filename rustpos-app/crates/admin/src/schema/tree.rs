//! A schema's components with their place in it: the state path, key, record and visibility that
//! Filament's component objects work out from their containers.

use std::ops::Deref;
use std::sync::{Arc, OnceLock};

use data::support::ascii::slug;
use futures_util::future::BoxFuture;
use serde_json::Value;

use super::relations::{self, Rows};
use super::{Children, Component, Kind, Schema};
use crate::action::Action;
use crate::cx::Cx;
use crate::record::Record;
use crate::value::{self, State};

/// Where entries read their values: an array, or the record.
#[derive(Clone)]
struct Source {
    path: Arc<str>,
    data: Option<Arc<Value>>,
}

impl Source {
    fn record(cx: &Cx) -> Self {
        Self {
            path: cx.path().into(),
            data: None,
        }
    }

    /// A row's own values. One that isn't an array leaves its entries with the outer source.
    fn values(cx: &Cx, values: Value) -> Option<Self> {
        is_list(&values).then(|| Self {
            path: cx.path().into(),
            data: Some(Arc::new(values)),
        })
    }
}

/// Components that share a state path: a schema, the inside of a layout, or a repeater's row.
pub(crate) struct Container {
    components: Arc<Vec<Component>>,
    pub cx: Cx,
    /// What its components' keys start with.
    pub key: String,
    /// What names it on the screen: its key, or its component's place.
    place: String,
    /// The PHP class that relationships start from.
    pub model: &'static str,
    source: Source,
    pub parent: Option<Node>,
    is_disabled: bool,
}

/// A component in its container. Its closures get `cx`.
#[derive(Clone)]
pub(crate) struct Node {
    pub container: Arc<Container>,
    index: usize,
    pub cx: Cx,
    is_hidden: Arc<OnceLock<bool>>,
    is_dehydrated: Arc<OnceLock<bool>>,
}

impl Deref for Node {
    type Target = Component;

    fn deref(&self) -> &Component {
        &self.container.components[self.index]
    }
}

impl Schema {
    pub(crate) async fn root(&self, cx: &Cx) -> laravel::Result<Arc<Container>> {
        let cx = match &self.record {
            Some(record) => cx.with_record(record.clone()),
            None => cx.clone(),
        };
        let cx = cx.within(&self.state_path);
        cx.casts().learn(&self.state_path, &self.components);
        let root = Arc::new(Container {
            components: Arc::new(self.components.clone()),
            key: self.name.clone(),
            place: self.name.clone(),
            model: match (self.model, cx.any_record()) {
                ("", Some(record)) => record.class(),
                (model, _) => model,
            },
            source: Source::record(&cx),
            parent: None,
            is_disabled: self.props.flag("disabled", &cx).await?,
            cx,
        });
        root.learn_closures().await?;

        Ok(root)
    }
}

impl Container {
    pub fn nodes(self: &Arc<Self>) -> Vec<Node> {
        let node = |(index, component): (usize, &Component)| Node {
            container: self.clone(),
            index,
            cx: self.cx.component(component.relative_path()),
            is_hidden: Arc::default(),
            is_dehydrated: Arc::default(),
        };

        self.components.iter().enumerate().map(node).collect()
    }

    pub fn path(&self) -> &str {
        self.cx.path()
    }

    /// Learns the casts of the fields that only a closure knows, before any `$get` reads them.
    fn learn_closures(self: &Arc<Self>) -> BoxFuture<'_, laravel::Result<()>> {
        Box::pin(async move {
            for node in self.nodes().iter().filter(|node| has_closure(node)) {
                for container in node.containers().await? {
                    container.learn_closures().await?;
                }
            }

            Ok(())
        })
    }

    /// The same row, once its record is in the database.
    pub fn with_record(&self, record: Record) -> Self {
        let cx = self.cx.with_record(record);

        Self {
            components: self.components.clone(),
            key: self.key.clone(),
            place: self.place.clone(),
            model: self.model,
            source: Source::record(&cx),
            parent: self.parent.clone(),
            is_disabled: self.is_disabled,
            cx,
        }
    }
}

fn has_closure(component: &Component) -> bool {
    match &component.children {
        Children::Closure(_) => true,
        Children::Fixed(children) => children.iter().any(has_closure),
    }
}

/// Filament leaves these characters out of paths and keys, as they could end an HTML attribute.
pub(crate) fn safe(key: &str) -> String {
    key.chars()
        .filter(|c| !matches!(c, '<' | '>' | '"' | '\'' | '`') && !c.is_ascii_control())
        .collect()
}

pub(crate) fn join(prefix: &str, name: &str) -> String {
    match (prefix, name) {
        ("", name) => name.to_owned(),
        (prefix, "") => prefix.to_owned(),
        (prefix, name) => format!("{prefix}.{name}"),
    }
}

impl Node {
    pub fn path(&self) -> &str {
        self.cx.path()
    }

    pub fn has_path(&self) -> bool {
        self.relative_path().is_some()
    }

    /// The state as the browser holds it.
    pub fn raw(&self) -> Value {
        self.cx.property(self.path())
    }

    pub fn set_raw(&self, state: Value) {
        self.cx.set_property(self.path(), state);
    }

    pub fn state(&self) -> Value {
        self.cx.state()
    }

    pub fn set_state(&self, state: Value) {
        self.cx.set(&format!("/{}", self.path()), state);
    }

    pub async fn flag(&self, name: &str) -> laravel::Result<bool> {
        self.props.flag(name, &self.cx).await
    }

    pub async fn prop(&self, name: &str) -> laravel::Result<Value> {
        self.props.get(name, &self.cx).await
    }

    /// `isHidden()`. One operation asks for it once, as Filament caches it.
    pub async fn hidden(&self) -> laravel::Result<bool> {
        if let Some(is_hidden) = self.is_hidden.get() {
            return Ok(*is_hidden);
        }
        let is_hidden = self.props.hidden(&self.cx).await?;

        Ok(*self.is_hidden.get_or_init(|| is_hidden))
    }

    /// `isHiddenAndNotDehydratedWhenHidden()`.
    pub async fn skipped(&self) -> laravel::Result<bool> {
        Ok(self.hidden().await? && !self.flag("dehydratedWhenHidden").await?)
    }

    /// `isDisabled()`: by itself, or by what it's in.
    pub fn disabled(&self) -> BoxFuture<'_, laravel::Result<bool>> {
        Box::pin(async move {
            if self.container.is_disabled || self.flag("disabled").await? {
                return Ok(true);
            }

            match &self.container.parent {
                Some(parent) => parent.disabled().await,
                None => Ok(false),
            }
        })
    }

    pub async fn saved(&self) -> laravel::Result<bool> {
        self.props.flag_or("saved", true, &self.cx).await
    }

    /// `isDehydrated()`: whether its state is part of the saved data.
    pub async fn dehydrated(&self) -> laravel::Result<bool> {
        if let Some(is_dehydrated) = self.is_dehydrated.get() {
            return Ok(*is_dehydrated);
        }
        let is_dehydrated = self.find_dehydrated().await?;

        Ok(*self.is_dehydrated.get_or_init(|| is_dehydrated))
    }

    async fn find_dehydrated(&self) -> laravel::Result<bool> {
        if self.kind.is_entry() {
            return Ok(false);
        }
        let is_dehydrated = match self.prop("dehydrated").await? {
            Value::Null if self.kind == Kind::Select && self.relationship.is_some() => {
                !self.flag("multiple").await? && self.saved().await?
            }
            Value::Null => self.saved().await?,
            value => value.truthy(),
        };

        Ok(is_dehydrated && !self.skipped().await?)
    }

    /// The schemas inside it, hidden or not.
    pub fn containers(&self) -> BoxFuture<'_, laravel::Result<Vec<Arc<Container>>>> {
        Box::pin(async move {
            if self.children.is_empty() {
                return Ok(Vec::new());
            }

            match self.kind {
                Kind::Repeater => self.rows().await,
                Kind::RepeatableEntry => self.items().await,
                _ => {
                    let cx = self.cx.within(self.path());

                    Ok(vec![
                        self.child(cx, self.inherited_key().await?, self.container.model, None)
                            .await?,
                    ])
                }
            }
        })
    }

    /// The schemas inside it, unless it's hidden.
    pub async fn shown_containers(&self) -> laravel::Result<Vec<Arc<Container>>> {
        if self.hidden().await? {
            return Ok(Vec::new());
        }

        self.containers().await
    }

    /// A repeater's row, by its key.
    pub async fn row(&self, key: &str) -> laravel::Result<Option<Arc<Container>>> {
        let path = join(self.path(), key);

        Ok(self.containers().await?.into_iter().find(|row| row.path() == path))
    }

    async fn rows(&self) -> laravel::Result<Vec<Arc<Container>>> {
        let relation = Rows::of(self).await?;
        let model = relation.as_ref().map_or(self.container.model, |rows| rows.model.class);
        let prefix = self.key().await?.unwrap_or_default();
        let mut rows = Vec::new();
        for (key, state) in value::entries(&self.raw()) {
            let record = relation.as_ref().and_then(|rows| rows.find(&key));
            let cx = self.cx.within(&join(self.path(), &key));
            let (cx, source) = match (&relation, record) {
                (Some(_), Some(record)) => (cx.with_record(record.clone()), Some(Source::record(&cx))),
                (Some(_), None) => (cx.without_record(), Source::values(&cx, state)),
                (None, _) => (cx.clone(), Source::values(&cx, state)),
            };
            rows.push(self.child(cx, join(&prefix, &key), model, source).await?);
        }

        Ok(rows)
    }

    /// A repeatable entry's items, each with its record or its own values.
    async fn items(&self) -> laravel::Result<Vec<Arc<Container>>> {
        let prefix = self.key().await?.unwrap_or_default();
        let mut items = Vec::new();
        for (key, item) in self.entry_items().await? {
            let cx = self.cx.within(&join(self.path(), &key));
            let (cx, source) = match item {
                Item::Record(record) => (cx.with_record(record), Some(Source::record(&cx))),
                Item::Values(values) => (cx.clone(), Source::values(&cx, values)),
            };
            items.push(
                self.child(cx, join(&prefix, &key), self.container.model, source)
                    .await?,
            );
        }

        Ok(items)
    }

    async fn child(
        &self,
        cx: Cx,
        key: String,
        model: &'static str,
        source: Option<Source>,
    ) -> laravel::Result<Arc<Container>> {
        let components = self.children.shared(&cx).await?;
        cx.casts().learn(cx.path(), &components);
        let place = if key == self.container.key {
            self.place().await?
        } else {
            key.clone()
        };

        Ok(Arc::new(Container {
            components,
            key,
            place,
            model,
            source: source.unwrap_or_else(|| self.container.source.clone()),
            parent: Some(self.clone()),
            is_disabled: false,
            cx,
        }))
    }

    // Keys.

    /// `getKey()`: what actions and requests name it by.
    pub async fn key(&self) -> laravel::Result<Option<String>> {
        let key = match (self.props.text("key", &self.cx).await?, self.relative_path()) {
            (Some(key), _) => Some(key),
            (None, Some(path)) => Some(path.to_owned()),
            (None, None) => self.layout_key().await?,
        };

        Ok(key
            .map(|key| safe(&key))
            .filter(|key| !key.trim().is_empty())
            .map(|key| join(&self.container.key, &key)))
    }

    /// Its key, or its position when it has none, which then names it in requests.
    pub async fn place(&self) -> laravel::Result<String> {
        Ok(match self.key().await? {
            Some(key) => key,
            None => format!("{}.@{}", self.container.place, self.index),
        })
    }

    /// A section's or tab's key from its heading, which its own components' keys don't repeat.
    async fn layout_key(&self) -> laravel::Result<Option<String>> {
        let (heading, suffix) = match self.kind {
            Kind::Section => ("heading", "section"),
            Kind::Tabs => ("label", "tabs"),
            Kind::Tab => ("label", "tab"),
            _ => return Ok(None),
        };
        let Some(heading) = self.props.text(heading, &self.cx).await? else {
            return Ok(None);
        };
        let path = self.path();
        let place = if path.is_empty() {
            suffix.to_owned()
        } else {
            format!("{path}::{suffix}")
        };

        Ok(Some(format!("{}::{place}", slug(&heading, '-'))))
    }

    async fn inherited_key(&self) -> laravel::Result<String> {
        if self.has_path() || self.props.has("key") {
            return Ok(self.key().await?.unwrap_or_else(|| self.container.key.clone()));
        }

        Ok(self.container.key.clone())
    }

    /// The component's action with this name, and the `Cx` of its closures.
    pub fn find_action(&self, name: &str) -> Option<Action> {
        find(self.actions.iter().map(|(_, action)| action), name).cloned()
    }

    // Entries.

    /// `getConstantState()`: what an entry shows.
    pub async fn entry_state(&self) -> laravel::Result<Value> {
        if let Some(state) = self.own_entry_state().await? {
            return Ok(state);
        }
        let (source, path) = (&self.container.source, self.path());
        let path = path.strip_prefix(&*source.path).unwrap_or(path).trim_start_matches('.');

        match (&source.data, self.cx.any_record()) {
            (Some(values), _) => Ok(values.at(path).clone()),
            (None, Some(record)) => relations::read(&record, path).await,
            (None, None) => Ok(Value::Null),
        }
    }

    async fn own_entry_state(&self) -> laravel::Result<Option<Value>> {
        if let Some(state) = &self.hooks.state {
            return state.get(&self.cx).await.map(Some);
        }

        match self.kind {
            Kind::Placeholder if self.props.has("content") => self.prop("content").await.map(Some),
            _ => Ok(None),
        }
    }

    async fn entry_items(&self) -> laravel::Result<Vec<(String, Item)>> {
        let uses_record = self.hooks.state.is_none() && self.container.source.data.is_none();
        if let (true, Some(record), Some(name)) = (uses_record, self.cx.any_record(), self.relative_path())
            && let Some(records) = relations::related_records(&record, name).await?
        {
            return Ok(records
                .into_iter()
                .enumerate()
                .map(|(index, row)| (index.to_string(), Item::Record(row)))
                .collect());
        }
        let state = self.entry_state().await?;

        Ok(value::entries(&state)
            .into_iter()
            .map(|(key, item)| (key, Item::Values(item)))
            .collect())
    }
}

/// A schema's components with everything inside them, so that one operation asks for each
/// component's visibility once.
pub(crate) struct Tree {
    pub container: Arc<Container>,
    pub branches: Vec<Branch>,
}

pub(crate) struct Branch {
    pub node: Node,
    pub trees: Vec<Tree>,
}

impl Tree {
    /// Every component, hidden ones too.
    pub fn grow(container: Arc<Container>) -> BoxFuture<'static, laravel::Result<Self>> {
        Box::pin(async move {
            let mut branches = Vec::new();
            for node in container.nodes() {
                let mut trees = Vec::new();
                for child in node.containers().await? {
                    trees.push(Self::grow(child).await?);
                }
                branches.push(Branch { node, trees });
            }

            Ok(Self { container, branches })
        })
    }

    /// Calls `visit` with every component, the outer ones first.
    pub fn each<'a>(&'a self, visit: &mut impl FnMut(&'a Branch)) {
        for branch in &self.branches {
            visit(branch);
            for tree in &branch.trees {
                tree.each(visit);
            }
        }
    }
}

/// An action by its name, inside groups too.
fn find<'a>(mut actions: impl Iterator<Item = &'a Action>, name: &str) -> Option<&'a Action> {
    actions.find_map(|action| {
        if action.kind.is_group() {
            find(action.actions.iter(), name)
        } else {
            Some(action).filter(|action| action.name == name)
        }
    })
}

enum Item {
    Record(Record),
    Values(Value),
}

pub(crate) fn is_list(state: &Value) -> bool {
    matches!(state, Value::Array(_) | Value::Object(_))
}
