//! The properties of a component, a column, a filter or an action, by Filament's method name.

use std::collections::BTreeMap;

use serde_json::{Map, Value};

use crate::cx::Cx;
use crate::dynamic::{Dynamic, IntoDynamic};
use crate::value::State;

#[derive(Clone, Debug, Default)]
pub struct Props(BTreeMap<&'static str, Dynamic>);

impl Props {
    pub fn set(&mut self, name: &'static str, value: Dynamic) {
        self.0.insert(name, value);
    }

    pub fn forget(&mut self, name: &str) {
        self.0.remove(name);
    }

    /// A value that's set directly, not by a closure.
    pub fn fixed(&self, name: &str) -> Option<&Value> {
        match self.0.get(name) {
            Some(Dynamic::Fixed(value)) => Some(value),
            _ => None,
        }
    }

    pub(crate) fn dynamic_of(&self, name: &str) -> Option<&Dynamic> {
        self.0.get(name)
    }

    pub(crate) fn names(&self) -> impl Iterator<Item = &'static str> {
        self.0.keys().copied()
    }

    pub fn has(&self, name: &str) -> bool {
        self.0.contains_key(name)
    }

    pub async fn get(&self, name: &str, cx: &Cx) -> laravel::Result<Value> {
        match self.0.get(name) {
            Some(value) => value.get(cx).await,
            None => Ok(Value::Null),
        }
    }

    pub async fn flag(&self, name: &str, cx: &Cx) -> laravel::Result<bool> {
        Ok(self.get(name, cx).await?.truthy())
    }

    /// A flag that's on unless it's set: `isVisible`, `dehydrated`.
    pub async fn flag_or(&self, name: &str, default: bool, cx: &Cx) -> laravel::Result<bool> {
        match self.0.get(name) {
            Some(value) => Ok(value.get(cx).await?.truthy()),
            None => Ok(default),
        }
    }

    pub async fn text(&self, name: &str, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(self.get(name, cx).await?.filled_text())
    }

    /// `isHidden()`: hidden, or not visible.
    pub async fn hidden(&self, cx: &Cx) -> laravel::Result<bool> {
        Ok(self.flag("hidden", cx).await? || !self.flag_or("visible", true, cx).await?)
    }

    /// Every property's value, in camel case, without the empty ones.
    pub async fn evaluate(&self, cx: &Cx) -> laravel::Result<Map<String, Value>> {
        let mut values = Map::new();
        for (name, value) in &self.0 {
            let value = value.get(cx).await?;
            if !value.is_null() {
                values.insert((*name).to_owned(), value);
            }
        }

        Ok(values)
    }
}

pub(crate) fn dynamic<M>(value: impl IntoDynamic<M>) -> Dynamic {
    value.into_dynamic()
}

/// Setters for properties that take a value: `->label('Name')`, `->label(fn () => ..)`.
macro_rules! setters {
    ($($(#[$doc:meta])* $method:ident => $name:literal;)+) => {$(
        $(#[$doc])*
        #[must_use]
        pub fn $method<Marker>(mut self, value: impl $crate::dynamic::IntoDynamic<Marker>) -> Self {
            self.props.set($name, $crate::props::dynamic(value));
            self
        }
    )+};
}

/// Setters for flags: `->required()` is `required()`, `->required(fn () => ..)` is `required_when(..)`.
macro_rules! flags {
    ($($(#[$doc:meta])* $method:ident, $when:ident => $name:literal;)+) => {$(
        $(#[$doc])*
        #[must_use]
        pub fn $method(self) -> Self {
            self.$when(true)
        }

        #[must_use]
        pub fn $when<Marker>(mut self, condition: impl $crate::dynamic::IntoDynamic<Marker>) -> Self {
            self.props.set($name, $crate::props::dynamic(condition));
            self
        }
    )+};
}

pub(crate) use {flags, setters};
