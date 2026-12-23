//! The table node of `KIT.md`.

use data::support::exceptions::not_ported;
use serde_json::Value;

use super::Table;
use crate::cx::Cx;

impl Table {
    pub async fn render(&self, _cx: &Cx) -> laravel::Result<Value> {
        not_ported("Table::render")
    }
}
