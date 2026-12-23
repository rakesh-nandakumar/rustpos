//! Forms and infolists: `Filament\Schemas`, `Filament\Forms` and `Filament\Infolists`.

mod component;
mod relations;
mod render;
mod state;
mod validation;

pub use component::*;

use serde_json::Value;

use crate::props::Props;
use crate::record::Record;

/// A form or an infolist.
#[derive(Clone)]
pub struct Schema {
    pub components: Vec<Component>,
    /// Where its state lives in the screen: `data` for a page's form.
    pub state_path: String,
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
        self.props.set("columns", crate::dynamic::Dynamic::Fixed(columns.into()));
        self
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
