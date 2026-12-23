//! Drawing, opening and running actions: `InteractsWithActions`.

use data::support::exceptions::not_ported;
use serde_json::Value;

use crate::action::Action;
use crate::cx::Cx;

impl Action {
    /// The action node of `KIT.md`, or `None` when it's hidden or not authorized. `context` is
    /// what `mountAction` needs to find it again.
    pub async fn render(&self, _cx: &Cx, _context: &Value) -> laravel::Result<Option<Value>> {
        not_ported("Action::render")
    }
}
