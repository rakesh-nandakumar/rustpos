//! The component nodes of `KIT.md`, and the requests that a component answers.

use data::support::exceptions::not_ported;
use serde_json::Value;

use super::Schema;
use crate::action::Action;
use crate::cx::Cx;

impl Schema {
    /// The nodes of its visible components.
    pub async fn render(&self, _cx: &Cx) -> laravel::Result<Vec<Value>> {
        not_ported("Schema::render")
    }

    /// `callSchemaComponent`: `getSearchResults`, `getOptionLabels`, an upload.
    pub async fn call(&self, _cx: &Cx, _key: &str, _method: &str, _arguments: &[Value]) -> laravel::Result<Value> {
        not_ported("Schema::callSchemaComponentMethod")
    }

    /// An action of the component with this key, its repeater row actions included, and the `Cx`
    /// that its closures get.
    pub async fn action(&self, _cx: &Cx, _key: &str, _name: &str) -> laravel::Result<Option<(Action, Cx)>> {
        not_ported("Schema::getAction")
    }
}
