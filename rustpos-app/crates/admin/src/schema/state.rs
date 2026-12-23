//! Filling a schema and reading it back: `HasState`.

use data::support::exceptions::not_ported;
use serde_json::Value;

use super::Schema;
use crate::cx::Cx;

impl Schema {
    /// `$schema->fill($data)`. Without data, every component gets its default.
    pub async fn fill(&self, _cx: &Cx, _data: Option<Value>) -> laravel::Result<()> {
        not_ported("Schema::fill")
    }

    /// `$schema->getState()`: validates, saves the relationships, and returns what to save.
    pub async fn state(&self, _cx: &Cx) -> laravel::Result<Value> {
        not_ported("Schema::getState")
    }

    /// `$schema->getState(shouldCallHooksBefore: false)` without the validation or relationships:
    /// `getStateSnapshot()` and `getRawState()` for a page that needs them.
    pub async fn dehydrate(&self, _cx: &Cx) -> laravel::Result<Value> {
        not_ported("Schema::dehydrateState")
    }

    /// `$schema->saveRelationships()`, once a create page has its record.
    pub async fn save_relationships(&self, _cx: &Cx) -> laravel::Result<()> {
        not_ported("Schema::saveRelationships")
    }

    /// Runs the `afterStateUpdated` of the components that the changed path touches.
    pub async fn updated(&self, _cx: &Cx, _path: &str) -> laravel::Result<()> {
        not_ported("Schema::callAfterStateUpdated")
    }
}
