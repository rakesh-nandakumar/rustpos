//! A panel's two requests: opening a page, and `POST _screen`. See `crates/admin/KIT.md`.

use laravel::inertia::{self, props};
use laravel::prelude::*;
use laravel::session::Session;
use serde_json::{Map, Value};

use admin::panel;
use admin::runtime::{self, Message};
use admin::value::{self, State};

use crate::panels;

/// Every page of a panel. The router only sends the addresses that it has.
pub async fn show(session: Session, request: Request) -> laravel::Result<Response> {
    let path = request.path().trim_matches('/').to_owned();
    let base = panel::current()?.url().await?;
    let path = path.strip_prefix(base.trim_start_matches('/')).unwrap_or_default();
    let query = query_string(request.uri().query().unwrap_or_default());
    let previous = request
        .header("referer")
        .map(str::to_owned)
        .or_else(|| session.previous_url());
    let previous = previous.unwrap_or_else(|| request.origin());

    let name = runtime::screen_at(path)?;
    let screen = runtime::open(path, query, Some(&previous)).await?;
    if let Some(url) = screen["effects"]["redirect"].as_str() {
        return Ok(Redirect::to(url).into_response());
    }
    let shell = runtime::shell(&name, panels::look(&name, &session).await?).await?;

    Ok(inertia::render("admin/Screen", props! { panel => shell, screen => screen }).into_response())
}

/// The query string as PHP's `$_GET`, trimmed and with `null` for a blank value, as Laravel's
/// middleware leave it: `filters[is_active][value]=1` is `{"filters": {"is_active": {"value": "1"}}}`.
fn query_string(query: &str) -> Value {
    let mut all = Value::Object(Map::new());
    for (name, value) in form_urlencoded::parse(query.as_bytes()) {
        let path = name.replace("][", ".").replace('[', ".").replace(']', "");
        let path = match path.strip_suffix('.') {
            Some(list) => format!("{list}.{}", value::entries(all.at(list)).len()),
            None => path,
        };
        let text = value.trim();
        value::set(&mut all, &path, if text.is_empty() { Value::Null } else { text.into() });
    }

    all
}

/// Everything after a page has opened. The texts are taken as they were typed, as Livewire does.
pub async fn update(request: Request) -> laravel::Result<Json<Value>> {
    let body = request.content().or_abort(400)?;
    let message: Message = serde_json::from_slice(body).ok().or_abort(400)?;

    Ok(Json(runtime::answer(message).await?))
}
