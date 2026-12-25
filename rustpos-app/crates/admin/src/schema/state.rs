//! Filling a schema and reading it back: `HasState`.

use std::collections::{HashMap, HashSet};
use std::sync::Arc;

use data::support::exceptions::not_ported;
use futures_util::future::BoxFuture;
use laravel::str::uuid;
use serde_json::{Map, Value};

use super::casts::Cast;
use super::tree::{Branch, Container, Node, Tree, is_list};
use super::{Kind, Schema, relations, validation};
use crate::cx::Cx;
use crate::upload::{self, Upload};
use crate::value::{self, State};

impl Schema {
    /// `$schema->fill($data)`. Without data, every component gets its default.
    pub async fn fill(&self, cx: &Cx, data: Option<Value>) -> laravel::Result<()> {
        let mut fill = Fill::default();
        match data {
            Some(data) => put_state(cx, &self.state_path, data),
            None => fill.defaults = Some(Value::Object(Map::new())),
        }
        let root = self.root(cx).await?;
        if self.is_modal() {
            forget_default_rows(cx, &self.state_path);
        }
        fill.hydrate(&root).await?;

        fill_with_null(&root).await
    }

    /// `$schema->getState()`: validates, saves the relationships, and returns what to save.
    pub async fn state(&self, cx: &Cx) -> laravel::Result<Value> {
        let root = self.root(cx).await?;
        let mut tree = Tree::grow(root.clone()).await?;
        let mut state = validation::validate(&tree).await?;
        before_dehydrated(&tree, &mut state).await?;
        if relations::has_any(&tree) {
            relations::save(&tree).await?;
            reload_relationships(&tree).await?;
            tree = Tree::grow(root).await?;
        }

        read(&tree, state).await
    }

    /// What `state()` returns, without validating or saving the relationships:
    /// `getState(shouldCallHooksBefore: false)` after `validate()`. The state as it's in the
    /// browser, `getRawState()`, is `cx.property("data")`.
    pub async fn dehydrate(&self, cx: &Cx) -> laravel::Result<Value> {
        let tree = Tree::grow(self.root(cx).await?).await?;
        let mut state = validation::validated(&tree, &cx.snapshot()).await?;
        before_dehydrated(&tree, &mut state).await?;

        read(&tree, state).await
    }

    /// `$schema->saveRelationships()`, once a create page has its record.
    pub async fn save_relationships(&self, cx: &Cx) -> laravel::Result<()> {
        relations::save(&Tree::grow(self.root(cx).await?).await?).await
    }

    /// Saves the relationships of an edit page, and shows what the database has then: a new row gets
    /// its key, so the next save changes it rather than adding it again.
    pub async fn save_and_reload_relationships(&self, cx: &Cx) -> laravel::Result<()> {
        let tree = Tree::grow(self.root(cx).await?).await?;
        if relations::has_any(&tree) {
            relations::save(&tree).await?;
            reload_relationships(&tree).await?;
        }

        Ok(())
    }

    /// Runs the `afterStateUpdated` of the components that the changed path touches.
    pub async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        call_updated(&self.root(cx).await?, path).await?;

        Ok(())
    }

    fn is_modal(&self) -> bool {
        self.state_path.starts_with("mountedActions.")
    }
}

/// Sets a schema's raw state. One without a path has its fields among the screen's properties.
fn put_state(cx: &Cx, path: &str, state: Value) {
    if !path.is_empty() {
        cx.set_property(path, state);
        return;
    }
    for (name, state) in value::entries(&state) {
        cx.set_property(&name, state);
    }
}

fn forget_default_rows(cx: &Cx, path: &str) {
    let inside = format!("{path}.");
    cx.default_rows()
        .retain(|known, _| known != path && !known.starts_with(&inside));
}

/// One `fill()`.
#[derive(Default)]
pub(crate) struct Fill {
    /// The defaults that were set, by state path, or `None` when there's data.
    defaults: Option<Value>,
    /// The paths whose state was cast: two components with one path cast it once.
    cast: HashSet<String>,
}

impl Fill {
    fn hydrate<'a>(&'a mut self, container: &'a Arc<Container>) -> BoxFuture<'a, laravel::Result<()>> {
        Box::pin(async move {
            for node in container.nodes().iter().filter(|node| !node.kind.is_entry()) {
                self.set_default(node).await?;
                if self.defaults.is_none() {
                    relations::load(node).await?;
                }
                for child in node.containers().await? {
                    self.hydrate(&child).await?;
                }
                if node.kind.is_field() && self.cast.insert(node.path().to_owned()) {
                    cast(node);
                }
                after_hydrated(node).await?;
            }

            Ok(())
        })
    }

    /// `hydrateDefaultState()`.
    async fn set_default(&mut self, node: &Node) -> laravel::Result<()> {
        let Some(defaults) = &mut self.defaults else {
            return Ok(());
        };
        if value::has(defaults, node.path()) {
            return Ok(());
        }
        match default_state(node).await? {
            Some(state) => {
                node.set_raw(state.clone());
                value::set(defaults, node.path(), state);
            }
            None if node.has_path() => node.set_raw(Value::Null),
            None => {}
        }

        Ok(())
    }
}

/// `->fill()` of a repeater's new row.
pub(crate) async fn fill_defaults(row: &Arc<Container>) -> laravel::Result<()> {
    let mut fill = Fill {
        defaults: Some(Value::Object(Map::new())),
        ..Fill::default()
    };
    fill.hydrate(row).await?;

    fill_with_null(row).await
}

/// `StateCast::set()` on what's there.
fn cast(node: &Node) {
    let raw = node.raw();
    let state = Cast::of(node).set(raw.clone());
    if state != raw {
        node.set_raw(state);
    }
}

/// The state that a component starts with, or `None` when it has no default.
async fn default_state(node: &Node) -> laravel::Result<Option<Value>> {
    let own = match &node.hooks.default {
        Some(default) => Some(default.get(&node.cx).await?),
        None => None,
    };

    match node.kind {
        Kind::Repeater => default_rows(node, own).await.map(Some),
        Kind::Checkbox | Kind::Toggle => Ok(Some(own.unwrap_or(Value::Bool(false)))),
        Kind::TagsInput => Ok(Some(own.unwrap_or_else(|| Value::Array(Vec::new())))),
        _ => Ok(own),
    }
}

/// A repeater's default rows by new keys: those of `default(..)`, or `defaultItems(..)` empty ones.
async fn default_rows(node: &Node, own: Option<Value>) -> laravel::Result<Value> {
    let simple = simple_field(node).await?;
    let rows = match own {
        Some(rows) => value::entries(&rows).into_iter().map(|(_, row)| row).collect(),
        None => {
            let count = node
                .props
                .has("defaultItems")
                .then_some(node.prop("defaultItems").await?);
            let empty = if simple.is_some() {
                Value::Null
            } else {
                Value::Object(Map::new())
            };
            vec![empty; usize::try_from(count.map_or(1, |count| count.int())).unwrap_or_default()]
        }
    };
    let rows = keyed(rows, simple.as_deref());
    forget_default_rows(&node.cx, node.path());
    node.cx.default_rows().insert(node.path().to_owned(), rows.clone());

    Ok(rows)
}

/// Rows by new keys. A simple repeater's values each go under the name of its field.
fn keyed(rows: Vec<Value>, simple: Option<&str>) -> Value {
    let row = |row: Value| match simple {
        Some(name) => Value::Object(Map::from_iter([(name.to_owned(), row)])),
        None => row,
    };

    rows.into_iter()
        .map(|state| (uuid().to_string(), row(state)))
        .collect::<Map<_, _>>()
        .into()
}

/// The name of a simple repeater's only field.
async fn simple_field(node: &Node) -> laravel::Result<Option<String>> {
    if !node.flag("simple").await? {
        return Ok(None);
    }
    let fields = node.children.shared(&node.cx).await?;

    Ok(fields.first().and_then(|field| field.name.clone()))
}

/// `callAfterStateHydrated()`: the screen's own callback, or what the component's class does.
pub(crate) async fn after_hydrated(node: &Node) -> laravel::Result<()> {
    if let Some(format) = &node.hooks.format {
        node.set_state(format.get(&node.cx).await?);
        return Ok(());
    }
    if let Some(callback) = &node.hooks.after_hydrated {
        return callback(node.cx.clone()).await;
    }

    match node.kind {
        Kind::Repeater => hydrate_rows(node).await,
        Kind::TagsInput => hydrate_tags(node).await,
        Kind::FileUpload => hydrate_files(node).await,
        _ => Ok(()),
    }
}

/// `hydrateItems()`: gives the rows keys, unless they're the defaults, which have theirs.
async fn hydrate_rows(node: &Node) -> laravel::Result<()> {
    let defaults = node.cx.default_rows().get(node.path()).cloned();
    if let Some(defaults) = defaults {
        if node.relationship.is_some() || node.hooks.default.is_some() {
            merge_defaults(node, defaults);
        }
        return Ok(());
    }
    if node.relationship.is_some() {
        return Ok(());
    }
    let simple = simple_field(node).await?;
    let rows = value::entries(&node.raw()).into_iter().map(|(_, row)| row).collect();
    node.set_raw(keyed(rows, simple.as_deref()));

    Ok(())
}

/// `mergeHydratedDefaultStateWithItemsState()`: the default rows, with what their fields added.
fn merge_defaults(node: &Node, defaults: Value) {
    let state = node.raw();
    let merged = value::entries(&defaults).into_iter().map(|(key, default)| {
        let mut row = state.at(&key).as_object().cloned().unwrap_or_default();
        row.extend(value::entries(&default));
        (key, Value::Object(row))
    });

    node.set_raw(merged.collect::<Map<_, _>>().into());
}

/// `hydrateTags()`: a list, or a text split by the separator.
async fn hydrate_tags(node: &Node) -> laravel::Result<()> {
    let state = node.state();
    if is_list(&state) {
        return Ok(());
    }
    let separator = node.props.text("separator", &node.cx).await?;
    let tags = match separator {
        Some(separator) => state.text().split(&separator).map(Value::from).collect(),
        None => Vec::new(),
    };
    let is_empty = tags.len() == 1 && tags[0].blank();
    node.set_state(if is_empty {
        Value::Array(Vec::new())
    } else {
        tags.into()
    });

    Ok(())
}

/// `hydrateFiles()`: leaves out the files that aren't on the disk any more.
async fn hydrate_files(node: &Node) -> laravel::Result<()> {
    let disk = node.props.text("disk", &node.cx).await?;
    let mut files = Map::new();
    for (key, file) in value::entries(&node.raw()) {
        let Some(path) = file.as_str().filter(|path| !path.trim().is_empty()) else {
            continue;
        };
        if Upload::is_reference(&file) || upload::exists(disk.as_deref(), path).await? {
            files.insert(key, path.into());
        }
    }
    node.set_raw(files.into());

    Ok(())
}

/// `fillStateWithNull()`: every field has a state, if only null.
pub(crate) fn fill_with_null(container: &Arc<Container>) -> BoxFuture<'_, laravel::Result<()>> {
    Box::pin(async move {
        for node in container.nodes() {
            // PHP lists a live entry among the form's data too.
            let listed = !node.kind.is_entry() || node.props.has("live");
            if listed && node.has_path() && !node.cx.has_property(node.path()) {
                node.set_state(Value::Null);
            }
            for child in node.containers().await? {
                fill_with_null(&child).await?;
            }
        }

        Ok(())
    })
}

/// `loadStateFromRelationships(shouldHydrate: true)`: shows what the database has after saving.
async fn reload_relationships(tree: &Tree) -> laravel::Result<()> {
    let mut nodes = Vec::new();
    tree.each(&mut |branch| nodes.push(&branch.node));
    for node in nodes {
        if !relations::load(node).await? {
            continue;
        }
        let rows = node.containers().await?;
        for row in &rows {
            row.nodes().iter().filter(|field| field.kind.is_field()).for_each(cast);
        }
        cast(node);
        after_hydrated(node).await?;
        for row in &rows {
            for field in row.nodes().iter().filter(|field| !field.kind.is_entry()) {
                after_hydrated(field).await?;
            }
            fill_with_null(row).await?;
        }
    }

    Ok(())
}

/// `callBeforeStateDehydrated()`: uploads settle what they hold.
fn before_dehydrated<'a>(tree: &'a Tree, state: &'a mut Value) -> BoxFuture<'a, laravel::Result<()>> {
    Box::pin(async move {
        for Branch { node, trees } in &tree.branches {
            if node.skipped().await? {
                continue;
            }
            if node.kind == Kind::FileUpload {
                settle_files(node).await?;
                value::set(state, node.path(), node.state());
            }
            for tree in trees {
                before_dehydrated(tree, state).await?;
            }
        }

        Ok(())
    })
}

async fn settle_files(node: &Node) -> laravel::Result<()> {
    if node.raw().blank() {
        node.set_raw(Value::Array(Vec::new()));
        return Ok(());
    }
    let has_uploads = value::entries(&node.raw())
        .iter()
        .any(|(_, file)| Upload::is_reference(file));
    if has_uploads && node.props.flag_or("storeFiles", true, &node.cx).await? {
        return not_ported("BaseFileUpload::saveUploadedFiles");
    }

    Ok(())
}

/// `dehydrateState()` and `mutateDehydratedState()`: the data of the schema's own state path.
pub(crate) async fn read(tree: &Tree, mut state: Value) -> laravel::Result<Value> {
    let paths = Paths::of(tree).await?;
    dehydrate(tree, &mut state, &paths, true).await?;
    mutate(tree, &mut state).await?;

    Ok(match state.at(tree.container.path()) {
        Value::Null => Value::Object(Map::new()),
        state => state.clone(),
    })
}

/// `getStateSnapshot()` of a repeater's row: its state as it would be saved now.
pub(crate) async fn snapshot(container: &Arc<Container>) -> laravel::Result<Value> {
    let mut state = Value::Object(Map::new());
    value::set(&mut state, container.path(), container.cx.property(container.path()));

    read(&Tree::grow(container.clone()).await?, state).await
}

/// The state paths that decide what a field that isn't saved takes away.
#[derive(Default)]
struct Paths {
    /// Of the components that are saved, but not those inside one that isn't.
    saved: HashSet<String>,
    /// How many components have each path.
    counts: HashMap<String, usize>,
}

impl Paths {
    async fn of(tree: &Tree) -> laravel::Result<Self> {
        let mut paths = Self::default();
        tree.each(&mut |branch| {
            if branch.node.has_path() {
                *paths.counts.entry(branch.node.path().to_owned()).or_default() += 1;
            }
        });
        paths.add_saved(tree).await?;

        Ok(paths)
    }

    fn add_saved<'a>(&'a mut self, tree: &'a Tree) -> BoxFuture<'a, laravel::Result<()>> {
        Box::pin(async move {
            for Branch { node, trees } in &tree.branches {
                if !node.dehydrated().await? {
                    continue;
                }
                if node.has_path() {
                    self.saved.insert(node.path().to_owned());
                }
                for tree in trees {
                    self.add_saved(tree).await?;
                }
            }

            Ok(())
        })
    }

    fn is_shared(&self, path: &str) -> bool {
        self.counts.get(path).is_some_and(|count| *count > 1)
    }
}

fn dehydrate<'a>(
    tree: &'a Tree,
    state: &'a mut Value,
    paths: &'a Paths,
    is_saved: bool,
) -> BoxFuture<'a, laravel::Result<()>> {
    Box::pin(async move {
        for Branch { node, trees } in &tree.branches {
            let is_saved = is_saved && node.dehydrated().await?;
            if !is_saved && node.has_path() {
                forget(node, trees, state, paths);
                continue;
            }
            for tree in trees {
                dehydrate(tree, state, paths, is_saved).await?;
            }
            if is_saved && node.has_path() {
                let value = to_save(node, state.at(node.path()).clone()).await?;
                value::set(state, node.path(), value);
            }
        }

        Ok(())
    })
}

/// Takes away a field that isn't saved, unless another component keeps its path.
fn forget(node: &Node, trees: &[Tree], state: &mut Value, paths: &Paths) {
    let path = node.path();
    if paths.saved.contains(path) {
        return;
    }
    if !paths.is_shared(path) {
        value::forget(state, path);
        return;
    }
    let inside = format!("{path}.");
    for tree in trees {
        tree.each(&mut |branch| {
            if branch.node.has_path() && branch.node.path().starts_with(&inside) {
                value::forget(state, branch.node.path());
            }
        });
    }
    if state.at(path).blank() {
        value::forget(state, path);
    }
}

/// `getStateToDehydrate()`.
async fn to_save(node: &Node, state: Value) -> laravel::Result<Value> {
    let state = if state == "" { Value::Null } else { state };
    let state = if node.kind.is_field() {
        Cast::of(node).get(state)
    } else {
        state
    };
    if let Some(dehydrate) = &node.hooks.dehydrate {
        return dehydrate.get(&node.cx.with_state(state)).await;
    }
    if node.kind == Kind::TagsInput
        && let Some(separator) = node.props.text("separator", &node.cx).await?
    {
        let tags: Vec<_> = value::entries(&state).iter().map(|(_, tag)| tag.text()).collect();
        return Ok(tags.join(&separator).into());
    }

    Ok(state)
}

fn mutate<'a>(tree: &'a Tree, state: &'a mut Value) -> BoxFuture<'a, laravel::Result<()>> {
    Box::pin(async move {
        for Branch { node, trees } in &tree.branches {
            if !node.dehydrated().await? {
                continue;
            }
            for tree in trees {
                mutate(tree, state).await?;
            }
            if !node.has_path() {
                continue;
            }
            let value = state.at(node.path()).clone();
            let value = match (&node.hooks.mutate_dehydrated, node.kind) {
                (Some(mutate), _) => mutate(node.cx.with_state(value)).await?,
                (None, Kind::Repeater) => rows_to_save(node, &value).await?,
                (None, _) => continue,
            };
            value::set(state, node.path(), value);
        }

        Ok(())
    })
}

/// `dehydrateItems()`: a list of the rows, or of a simple repeater's values.
async fn rows_to_save(node: &Node, rows: &Value) -> laravel::Result<Value> {
    let simple = simple_field(node).await?;
    let rows = value::entries(rows).into_iter().map(|(_, row)| match &simple {
        Some(name) => row.at(name).clone(),
        None => row,
    });

    Ok(rows.collect())
}

/// `callAfterStateUpdated($path)`: whether it found the component of the path.
fn call_updated<'a>(container: &'a Arc<Container>, path: &'a str) -> BoxFuture<'a, laravel::Result<bool>> {
    Box::pin(async move {
        for node in container.nodes() {
            if node.path() == path {
                node.updated().await?;
                return Ok(true);
            }
            if path.strip_prefix(node.path()).is_some_and(|rest| rest.starts_with('.')) {
                node.updated().await?;
            }
            for child in node.shown_containers().await? {
                if call_updated(&child, path).await? {
                    return Ok(true);
                }
            }
        }

        Ok(false)
    })
}

impl Node {
    /// `callAfterStateUpdatedHooks()`: each callback runs once per value in a request.
    pub async fn updated(&self) -> laravel::Result<()> {
        for (index, callback) in self.hooks.after_updated.iter().enumerate() {
            let call = format!("{:?} {} {index} {}", self.kind, self.path(), self.state());
            if self.cx.runs_first(call) {
                callback(self.cx.clone()).await?;
            }
        }

        Ok(())
    }

    /// `callAfterStateUpdated()`: its own callbacks, then those of what it's in.
    pub fn updated_with_parents(&self) -> BoxFuture<'_, laravel::Result<()>> {
        Box::pin(async move {
            self.updated().await?;

            match &self.container.parent {
                Some(parent) => parent.updated_with_parents().await,
                None => Ok(()),
            }
        })
    }
}
