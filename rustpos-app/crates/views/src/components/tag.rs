//! A component's tag: its properties (`@props`), its classes and the attributes it passes on.

use minijinja::value::ValueKind;
use minijinja::{Error, Value};

use crate::php::{escape, text, truthy};

/// The names of `@props` that the components have. Everything else is an attribute of the element.
const PROPS: [&str; 62] = [
    "active",
    "alert",
    "alignment",
    "alpineActive",
    "alpineDisabled",
    "alpineValid",
    "afterHeader",
    "aside",
    "badge",
    "badgeColor",
    "closeButton",
    "closeByClickingAway",
    "closeByEscaping",
    "collapsed",
    "collapsible",
    "color",
    "compact",
    "component",
    "contained",
    "contentBefore",
    "controls",
    "description",
    "disabled",
    "divided",
    "field",
    "footer",
    "footerActions",
    "footerActionsAlignment",
    "formId",
    "hasContentEl",
    "heading",
    "headingTag",
    "href",
    "icon",
    "iconColor",
    "iconPosition",
    "iconSize",
    "inlinePrefix",
    "inlineSuffix",
    "label",
    "outlined",
    "prefix",
    "prefixIcon",
    "prefixIconColor",
    "secondary",
    "size",
    "slideOver",
    "stickyFooter",
    "stickyHeader",
    "suffix",
    "suffixIcon",
    "suffixIconColor",
    "tag",
    "target",
    "tooltip",
    "trigger",
    "type",
    "valid",
    "vertical",
    "width",
    "labeledFrom",
    "subheading",
];

#[derive(Default)]
pub struct Tag {
    props: Vec<(String, Value)>,
    classes: String,
    attributes: Vec<(String, String)>,
}

impl Tag {
    pub fn new(given: &Value) -> Result<Self, Error> {
        let mut tag = Self::default();
        if matches!(given.kind(), ValueKind::Undefined | ValueKind::None) {
            return Ok(tag);
        }
        for key in given.try_iter()? {
            let value = given.get_item(&key)?;
            let key = text(&key);
            let name = camel(&key);
            if PROPS.contains(&name.as_str()) {
                tag.props.push((name, value));
            } else if key == "class" {
                tag.classes = text(&value);
            } else if let Some(value) = attribute_text(&key, &value) {
                tag.attributes.push((key, value));
            }
        }

        Ok(tag)
    }

    fn prop(&self, name: &str) -> Option<&Value> {
        self.props.iter().find(|(prop, _)| prop == name).map(|(_, value)| value)
    }

    pub fn set_prop(&mut self, name: &str, value: &str) {
        self.props.push((name.to_owned(), Value::from(value)));
    }

    pub fn text(&self, name: &str) -> String {
        self.prop(name).map(text).unwrap_or_default()
    }

    pub fn text_or(&self, name: &str, default: &str) -> String {
        Some(self.text(name))
            .filter(|text| !text.is_empty())
            .unwrap_or_else(|| default.to_owned())
    }

    /// A text or a slot, as `{{ $heading }}` prints it.
    pub fn html(&self, name: &str) -> String {
        match self.prop(name) {
            Some(value) if value.is_safe() => text(value).trim().to_owned(),
            Some(value) => escape(&text(value)),
            None => String::new(),
        }
    }

    pub fn flag(&self, name: &str) -> bool {
        self.flag_or(name, false)
    }

    pub fn flag_or(&self, name: &str, default: bool) -> bool {
        self.prop(name).map_or(default, truthy)
    }

    /// The component's own classes come before those that the tag gives.
    pub fn class(&mut self, classes: &[&str]) {
        let own = classes.join(" ");
        self.classes = format!("{own} {}", self.classes).trim().to_owned();
    }

    pub fn class_attribute(&self) -> String {
        match self.classes.is_empty() {
            true => String::new(),
            false => attribute("class", &self.classes),
        }
    }

    pub fn set(&mut self, name: &str, value: &str) {
        self.attributes.retain(|(other, _)| other != name);
        self.attributes.push((name.to_owned(), value.to_owned()));
    }

    /// `$attributes->merge([..])`: what the tag gives wins.
    pub fn set_default(&mut self, name: &str, value: &str) {
        if !self.attributes.iter().any(|(other, _)| other == name) {
            self.attributes.push((name.to_owned(), value.to_owned()));
        }
    }

    pub fn take(&mut self, name: &str) -> Option<String> {
        let at = self.attributes.iter().position(|(other, _)| other == name)?;

        Some(self.attributes.remove(at).1)
    }

    pub fn attributes(&self) -> impl Iterator<Item = (&str, &str)> {
        self.attributes
            .iter()
            .map(|(name, value)| (name.as_str(), value.as_str()))
    }

    pub fn others(&self) -> String {
        self.attributes().map(|(name, value)| attribute(name, value)).collect()
    }
}

/// `prefix-icon` as `@props` names it: `prefixIcon`.
fn camel(name: &str) -> String {
    let mut parts = name.split('-');
    let mut camel = parts.next().unwrap_or_default().to_owned();
    for part in parts {
        let mut letters = part.chars();
        if let Some(first) = letters.next() {
            camel.push(first.to_ascii_uppercase());
            camel.push_str(letters.as_str());
        }
    }

    camel
}

/// An attribute's value as `ComponentAttributeBag` prints it: none for `false` and `null`, and its
/// own name for `true`.
fn attribute_text(name: &str, value: &Value) -> Option<String> {
    match value.kind() {
        ValueKind::Undefined | ValueKind::None => None,
        ValueKind::Bool if !value.is_true() => None,
        ValueKind::Bool if name == "x-data" || name.starts_with("wire:") => Some(String::new()),
        ValueKind::Bool => Some(name.to_owned()),
        _ => Some(text(value)),
    }
}

/// ` name="value"`. A view has already escaped the values that it puts into a longer text, so an
/// `&` that starts an entity stays.
pub fn attribute(name: &str, value: &str) -> String {
    let value = value.replace('"', "&quot;").replace('<', "&lt;").replace('>', "&gt;");

    format!(" {name}=\"{value}\"")
}

/// `Js::from($text)`.
pub fn js(text: &str) -> String {
    format!("'{}'", text.replace('\\', "\\\\").replace('\'', "\\'"))
}

/// `@class([..])`.
pub struct Classes(pub String);

impl Classes {
    pub fn new() -> Self {
        Self(String::new())
    }

    pub fn with(mut self, class: &str) -> Self {
        if !self.0.is_empty() {
            self.0.push(' ');
        }
        self.0.push_str(class);
        self
    }

    pub fn when(self, applies: bool, class: &str) -> Self {
        if applies { self.with(class) } else { self }
    }
}
