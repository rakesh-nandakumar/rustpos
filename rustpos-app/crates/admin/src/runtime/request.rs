//! The two requests of `KIT.md`: opening a page, and everything after it.

use futures_util::future::BoxFuture;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Map, Value, json};

use data::support::exceptions;

use crate::cx::Cx;
use crate::panel;
use crate::value::State;

use super::live::{Live, Stop};
use super::locate::{self, Located};
use super::snapshot::Snapshot;

/// What the browser posts to `_screen`.
#[derive(Debug, Deserialize)]
pub struct Message {
    pub snapshot: String,
    pub checksum: String,
    #[serde(default)]
    pub updates: Map<String, Value>,
    #[serde(default)]
    pub calls: Vec<Call>,
}

#[derive(Debug, Deserialize)]
pub struct Call {
    pub method: String,
    #[serde(default)]
    pub arguments: Vec<Value>,
}

/// Opens the page at `path`, relative to the panel: `departments/5/edit`. `query` is the query
/// string as PHP reads it, `previous` the address that the user comes from.
pub async fn open(path: &str, query: Value, previous: Option<&str>) -> laravel::Result<Value> {
    let (name, route) = panel::current()?.find(path).ok_or_else(|| laravel::abort(404))?;
    let mut params = if query.is_object() { query } else { json!({}) };
    for (parameter, value) in route {
        params[parameter] = value.into();
    }
    params["_previous"] = previous.map_or(Value::Null, Value::from);

    mount(&name, params).await
}

/// The name of the screen at `path`: `departments.edit`.
pub fn screen_at(path: &str) -> laravel::Result<String> {
    let found = panel::current()?.find(path);

    found.map(|(name, _)| name).ok_or_else(|| laravel::abort(404))
}

/// Mounts a screen: a page, or one inside another.
pub(crate) fn mount(name: &str, params: Value) -> BoxFuture<'static, laravel::Result<Value>> {
    let name = name.to_owned();

    Box::pin(async move {
        let snapshot = Snapshot {
            screen: name,
            params,
            ..Snapshot::default()
        };

        run(snapshot, Map::new(), Vec::new()).await
    })
}

/// A screen that the browser asks for once the page is there.
pub(crate) fn lazy(name: &str, params: Value) -> laravel::Result<Value> {
    let snapshot = Snapshot {
        screen: name.to_owned(),
        params,
        ..Snapshot::default()
    };
    let (snapshot, checksum) = snapshot.seal()?;

    Ok(json!({ "snapshot": snapshot, "checksum": checksum }))
}

/// Answers `POST _screen`.
pub async fn answer(message: Message) -> laravel::Result<Value> {
    let snapshot = Snapshot::open(&message.snapshot, &message.checksum)?;

    run(snapshot, message.updates, message.calls).await
}

async fn run(snapshot: Snapshot, updates: Map<String, Value>, calls: Vec<Call>) -> laravel::Result<Value> {
    let Located { screen, host } = locate::screen(&snapshot.screen, &snapshot.params).await?;
    let is_new = snapshot.state.is_null();
    let state = if is_new {
        json!({ "mountedActions": [] })
    } else {
        snapshot.state
    };
    let cx = Cx::new(state, snapshot.params, screen.operation()).hosted(host);
    cx.keep("children", snapshot.children);
    for (path, messages) in &snapshot.errors {
        for message in messages.as_array().into_iter().flatten() {
            cx.add_error(path, message.text());
        }
    }

    // Who the user is and what they may touch is asked anew every time.
    screen.boot(&cx).await?;
    screen.authorize(&cx).await?;
    let live = Live {
        screen: &*screen,
        cx: cx.clone(),
    };
    if is_new {
        screen.mount(&cx).await?;
    }
    let draws = match live.apply(updates, calls).await {
        Ok(draws) => draws,
        Err(error) => {
            keep_errors(&cx, error)?;
            true
        }
    };

    live.screen_node(&snapshot.screen, draws).await
}

/// The messages of a `ValidationException` go next to the fields. `Halt` and `Cancel` only stop.
fn keep_errors(cx: &Cx, error: laravel::Error) -> laravel::Result<()> {
    match Stop::from(error) {
        Stop::Halt | Stop::Cancel => Ok(()),
        Stop::Failed(error) => Err(error),
        Stop::Invalid(error) => {
            cx.clear_errors(None);
            if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
                cx.add_errors(invalid);
            }
            Ok(())
        }
    }
}

impl Live<'_> {
    /// Whether the screen must be drawn again.
    async fn apply(&self, updates: Map<String, Value>, calls: Vec<Call>) -> laravel::Result<bool> {
        let paths: Vec<String> = updates.keys().cloned().collect();
        // Livewire sets every property first, so that each hook sees all the new values.
        for (path, value) in updates {
            self.allow_update(&path)?;
            self.cx.set_property(&path, value);
        }
        for path in &paths {
            self.updated(path).await?;
        }
        let mut draws = calls.is_empty() || !paths.is_empty();
        for call in calls {
            let mut returned = self.call(&call.method, &call.arguments).await?;
            match self.cx.take_answer() {
                Some(answer) => returned = answer,
                None => draws = true,
            }
            self.cx.effects().returns.push(returned);
        }

        Ok(draws)
    }

    /// The browser may change a screen's public properties, but not which record it's about, nor
    /// which actions are open.
    fn allow_update(&self, path: &str) -> laravel::Result<()> {
        let (property, rest) = path.split_once('.').unwrap_or((path, ""));
        let is_locked = match property {
            "record" => true,
            "mountedActions" => rest.split('.').nth(1) != Some("data"),
            _ => false,
        };
        if is_locked {
            return Err(exceptions::runtime(format!(
                "Cannot update locked property: [{property}]"
            )));
        }
        if !self.cx.has_property(property) {
            return Err(exceptions::runtime(format!(
                "Unable to set component data. Public property [${property}] not found on component: [{}]",
                self.screen.name()
            )));
        }

        Ok(())
    }

    async fn updated(&self, path: &str) -> laravel::Result<()> {
        for (schema, cx) in self.all_schemas().await? {
            if schema.holds(path) {
                schema.updated(&cx, path).await?;
            }
        }
        if is_table_property(path)
            && let Some(table) = self.table().await?
        {
            table.updated(&self.cx, path).await?;
        }

        self.screen.updated(&self.cx, path).await
    }

    async fn call(&self, method: &str, arguments: &[Value]) -> laravel::Result<Value> {
        let argument = |index: usize| arguments.get(index).cloned().unwrap_or_default();
        match method {
            "$refresh" => {}
            "mountAction" => {
                self.mount_action(&argument(0).text(), &argument(1), &argument(2))
                    .await?;
            }
            "callMountedAction" => self.call_mounted_action(&argument(0)).await?,
            "unmountAction" => self.unmount_action(argument(0).as_bool()),
            "callSchemaComponent" => return self.call_component(arguments).await,
            _ => {
                if let Some(table) = self.table().await?
                    && let Some(returned) = table.call(&self.cx, method, arguments).await?
                {
                    return Ok(returned);
                }
                self.screen.call(&self.cx, method, arguments).await?;
            }
        }

        Ok(Value::Null)
    }

    /// The `Screen` of `KIT.md`. One that sends the browser elsewhere isn't drawn, as in Livewire, nor
    /// is one whose methods only answered.
    async fn screen_node(&self, name: &str, draws: bool) -> laravel::Result<Value> {
        let cx = &self.cx;
        let mut view = Value::Null;
        if draws && cx.effects().redirect.is_none() {
            view = self.screen.render(cx).await?;
            if view.is_object() {
                view["modals"] = self.modals().await?.into();
            }
        }
        let errors = json!(cx.errors());
        let snapshot = Snapshot {
            screen: name.to_owned(),
            params: cx.params().clone(),
            state: cx.snapshot(),
            errors: errors.as_object().cloned().unwrap_or_default(),
            children: cx.kept("embedded").as_object().cloned().unwrap_or_default(),
        };
        let (snapshot, checksum) = snapshot.seal()?;

        Ok(json!({
            "snapshot": snapshot,
            "checksum": checksum,
            "view": view,
            "errors": errors,
            "effects": *cx.effects(),
        }))
    }
}

fn is_table_property(path: &str) -> bool {
    let property = path.split('.').next().unwrap_or_default();

    property.starts_with("table") || matches!(property, "paginators" | "toggledTableColumns" | "selectedTableRecords")
}
