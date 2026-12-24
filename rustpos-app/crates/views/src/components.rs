//! Filament's Blade components that the views call, such as `filament.icon({..})`. Only `icon` and
//! `widget` are here: the others come with the screens that use them.

use std::sync::{Arc, LazyLock};

use minijinja::value::{Kwargs, Object};
use minijinja::{Environment, Error, ErrorKind, State, Value};
use serde_json::Map;

use crate::php::{escape, text};

/// The heroicons that the PHP app names, each as `[attributes, paths]`: written by
/// `migration/tools/copy-assets.mjs`, the same set that the React screens draw.
static ICONS: LazyLock<Map<String, serde_json::Value>> =
    LazyLock::new(|| serde_json::from_str(include_str!("icons.json")).expect("copy-assets writes valid JSON"));

pub fn add(environment: &mut Environment<'_>) {
    environment.add_global("filament", Value::from_object(Filament));
}

#[derive(Debug)]
struct Filament;

impl Object for Filament {
    fn call_method(self: &Arc<Self>, state: &State<'_, '_>, method: &str, args: &[Value]) -> Result<Value, Error> {
        match (method, args) {
            ("icon", [attributes]) => icon(attributes),
            // `<x-filament-widgets::widget>`: the screen already draws the widget's own element.
            ("widget", [block]) => Kwargs::try_from(block.clone())?.get::<Value>("caller")?.call(state, &[]),
            _ => Err(Error::from(ErrorKind::UnknownMethod)),
        }
    }
}

/// `<x-filament::icon>`: the heroicon's SVG, with Filament's classes and the tag's other attributes.
fn icon(tag: &Value) -> Result<Value, Error> {
    let name = text(&tag.get_attr("icon")?);
    let unknown = || Error::new(ErrorKind::InvalidOperation, format!("unknown icon {name}"));
    let found = ICONS.get(name.trim_start_matches("heroicon-")).ok_or_else(unknown)?;
    let (drawing, paths) = (found[0].as_object().ok_or_else(unknown)?, found[1].as_str().ok_or_else(unknown)?);

    let mut size = "md".to_owned();
    let mut class = String::new();
    let mut others = String::new();
    for key in tag.try_iter()? {
        let value = text(&tag.get_item(&key)?);
        match key.as_str() {
            Some("icon") => {}
            Some("size") => size = value,
            Some("class") => class = value,
            Some(attribute) => others.push_str(&format!(" {attribute}=\"{}\"", escape(&value))),
            None => {}
        }
    }
    let classes = format!("fi-icon fi-size-{size} {class}");
    let drawing: String = drawing
        .iter()
        .map(|(attribute, value)| format!(" {attribute}=\"{}\"", escape(value.as_str().unwrap_or_default())))
        .collect();

    Ok(Value::from_safe_string(format!(
        "<svg class=\"{}\"{drawing}{others}>{paths}</svg>",
        escape(classes.trim_end()),
    )))
}
