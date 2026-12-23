//! A screen inside another: a widget, a relation manager, or `Livewire::make(..)`.

use serde_json::{Value, json};

use data::support::digest;

use crate::cx::Cx;

use super::request;

/// The `Embedded` node of `KIT.md`. A child that the browser has, and that would get the same
/// parameters again, stays as it is there.
pub(crate) async fn embed(cx: &Cx, key: &str, screen: &str, params: Value, lazy: bool) -> laravel::Result<Value> {
    let given = digest::sha256(&format!("{screen}{params}"));
    let is_known = cx.kept("children").get(key).and_then(Value::as_str) == Some(&given);
    let mut embedded = cx.kept("embedded");
    if !embedded.is_object() {
        embedded = json!({});
    }
    embedded[key] = given.into();
    cx.keep("embedded", embedded);
    if is_known {
        return Ok(json!({ "type": "Embedded", "key": key, "keep": true }));
    }
    let screen = match lazy {
        true => request::lazy(screen, params)?,
        false => request::mount(screen, params).await?,
    };

    Ok(json!({ "type": "Embedded", "key": key, "lazy": lazy, "screen": screen }))
}
