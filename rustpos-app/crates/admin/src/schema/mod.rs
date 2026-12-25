//! Forms and infolists: `Filament\Schemas`, `Filament\Forms` and `Filament\Infolists`.

pub(crate) mod casts;
mod component;
mod dates;
mod item_actions;
mod options;
pub(crate) mod relations;
mod render;
mod rules;
mod state;
pub(crate) mod tree;
pub(crate) mod validation;

pub use component::*;
pub use rules::is_email;

use serde_json::Value;

use crate::props::Props;
use crate::record::Record;

/// A form or an infolist.
#[derive(Clone)]
pub struct Schema {
    /// The first part of its components' keys: `form`, or `mountedActionSchema0` for a modal's.
    pub name: String,
    pub components: Vec<Component>,
    /// Where its state lives in the screen: `data` for a page's form.
    pub state_path: String,
    /// `columns`, and `disabled` for a form that only shows: a view page's.
    pub props: Props,
    /// The PHP class of the records that relationships start from.
    pub model: &'static str,
    pub record: Option<Record>,
    pub operation: &'static str,
}

impl Schema {
    /// `$schema->components([..])`.
    pub fn components(components: impl IntoIterator<Item = Component>) -> Self {
        Self {
            name: "form".to_owned(),
            components: components.into_iter().collect(),
            state_path: String::new(),
            props: Props::default(),
            model: "",
            record: None,
            operation: "create",
        }
    }

    /// The number of columns, or `{"default": 1, "md": 2}`. A page's form has two.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Value>) -> Self {
        self.props
            .set("columns", crate::dynamic::Dynamic::Fixed(columns.into()));
        self
    }

    #[must_use]
    pub(crate) fn named(mut self, name: impl Into<String>) -> Self {
        self.name = name.into();
        self
    }

    /// Whether the property at `path` is in its state.
    pub(crate) fn holds(&self, path: &str) -> bool {
        self.state_path.is_empty()
            || path
                .strip_prefix(&self.state_path)
                .is_some_and(|rest| rest.is_empty() || rest.starts_with('.'))
    }

    /// Two columns, unless it says otherwise: a page's form, and the resource's form in a modal.
    #[must_use]
    pub(crate) fn with_two_columns(self) -> Self {
        if self.props.has("columns") {
            self
        } else {
            self.columns(2)
        }
    }

    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = path.into();
        self
    }
}

impl<const N: usize> From<[Component; N]> for Schema {
    fn from(components: [Component; N]) -> Self {
        Self::components(components)
    }
}

impl From<Vec<Component>> for Schema {
    fn from(components: Vec<Component>) -> Self {
        Self::components(components)
    }
}
