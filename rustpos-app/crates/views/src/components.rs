//! Filament's Blade components that the views call, such as `filament.icon({..})`. Only a few are
//! here: the others come with the screens that use them.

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
    environment.add_filter("heroicon", |name: &Value, set: &str| heroicon(name, set));
}

#[derive(Debug)]
struct Filament;

impl Object for Filament {
    fn call_method(self: &Arc<Self>, state: &State<'_, '_>, method: &str, args: &[Value]) -> Result<Value, Error> {
        match (method, args) {
            ("icon", [attributes]) => icon(attributes),
            // `<x-filament-widgets::widget>`: the screen already draws the widget's own element.
            ("widget", [block]) => content(block, state),
            // `<x-dynamic-component :component="$getFieldWrapperView()">`: the form draws the wrapper.
            ("dynamic", [tag, block]) if text(&tag.get_attr("component")?) == "field-wrapper" => content(block, state),
            ("button", [attributes, block]) => button(attributes, &content(block, state)?),
            _ => Err(Error::from(ErrorKind::UnknownMethod)),
        }
    }
}

/// What stands between the tags: `{{ $slot }}`.
fn content(block: &Value, state: &State<'_, '_>) -> Result<Value, Error> {
    Kwargs::try_from(block.clone())?
        .get::<Value>("caller")?
        .call(state, &[])
}

/// `<x-filament::button>`, in the only colour that a view here has used so far. The panel's own
/// colours also need the classes of their shades.
fn button(tag: &Value, label: &Value) -> Result<Value, Error> {
    let mut size = "md".to_owned();
    let mut kind = "button".to_owned();
    let mut drawing = String::new();
    let mut color = String::new();
    let mut others = String::new();
    for key in tag.try_iter()? {
        let value = tag.get_item(&key)?;
        match key.as_str() {
            Some("size") => size = text(&value),
            Some("type") => kind = text(&value),
            Some("color") => color = text(&value),
            Some("icon") => {
                let small = Value::from_iter([("icon", value), ("size", Value::from("sm"))]);
                drawing = text(&icon(&small)?);
            }
            Some(attribute) => others.push_str(&format!(" {attribute}=\"{}\"", escape(&text(&value)))),
            None => {}
        }
    }
    if color != "white" {
        let message = format!("filament.button doesn't know the color [{color}] yet");
        return Err(Error::new(ErrorKind::InvalidOperation, message));
    }

    Ok(Value::from_safe_string(format!(
        "<button class=\"fi-color fi-color-{color} fi-btn fi-size-{}\" type=\"{}\"{others}>{drawing}{}</button>",
        escape(&size),
        escape(&kind),
        text(label),
    )))
}

/// `<x-filament::icon>`: the heroicon's SVG, with Filament's classes and the tag's other attributes.
/// `Heroicon::tryFrom($name)?->getIconForSize(..)`: the drawing in the set `m` (20px) or `c` (16px),
/// or null when the name isn't one of Heroicon's cases.
pub fn heroicon(name: &Value, set: &str) -> Value {
    let name = text(name);
    if name.starts_with("o-") {
        return if ICONS.contains_key(&name) {
            Value::from(format!("heroicon-{name}"))
        } else {
            Value::from(())
        };
    }
    let drawing = format!("{set}-{name}");

    if ICONS.contains_key(&drawing) {
        Value::from(format!("heroicon-{drawing}"))
    } else {
        Value::from(())
    }
}

fn icon(tag: &Value) -> Result<Value, Error> {
    let name = text(&tag.get_attr("icon")?);
    if name.is_empty() {
        return Ok(Value::from_safe_string(String::new()));
    }
    let unknown = || Error::new(ErrorKind::InvalidOperation, format!("unknown icon {name}"));
    let found = ICONS.get(name.trim_start_matches("heroicon-")).ok_or_else(unknown)?;
    let (drawing, paths) = (
        found[0].as_object().ok_or_else(unknown)?,
        found[1].as_str().ok_or_else(unknown)?,
    );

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
