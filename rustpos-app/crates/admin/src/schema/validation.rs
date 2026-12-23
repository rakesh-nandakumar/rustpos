//! Validating a schema: `CanBeValidated`.

use data::support::exceptions::not_ported;

use super::Schema;
use crate::cx::Cx;

impl Schema {
    /// `$schema->validate()`: an `InvalidInput` whose fields are state paths, when it isn't valid.
    pub async fn validate(&self, _cx: &Cx) -> laravel::Result<()> {
        not_ported("Schema::validate")
    }
}
