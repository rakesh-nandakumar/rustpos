//! A table's state and query: search, sort, filters, pages and selection.

use data::support::exceptions::not_ported;
use serde_json::Value;

use super::Table;
use crate::cx::Cx;
use crate::query::Query;
use crate::record::Record;

impl Table {
    /// Sets the table's properties: defaults, and what the session remembers.
    pub async fn mount(&self, _cx: &Cx) -> laravel::Result<()> {
        not_ported("Table::mount")
    }

    /// After the browser changed `tableSearch`, `tableFilters` or another of its properties.
    pub async fn updated(&self, _cx: &Cx, _path: &str) -> laravel::Result<()> {
        not_ported("Table::updated")
    }

    /// Answers one of the table's methods in `KIT.md`; `None` when it isn't one.
    pub async fn call(&self, _cx: &Cx, _method: &str, _arguments: &[Value]) -> laravel::Result<Option<Value>> {
        not_ported("Table::call")
    }

    /// `$livewire->getFilteredSortedTableQuery()`.
    pub async fn filtered_sorted_query(&self, _cx: &Cx) -> laravel::Result<Query> {
        not_ported("Table::getFilteredSortedTableQuery")
    }

    /// `$livewire->getFilteredTableQuery()`.
    pub async fn filtered_query(&self, _cx: &Cx) -> laravel::Result<Query> {
        not_ported("Table::getFilteredTableQuery")
    }

    /// `getTableRecord($key)`: a row that the table may show, with what `with(..)` loads.
    pub async fn record(&self, _cx: &Cx, _key: &Value) -> laravel::Result<Option<Record>> {
        not_ported("Table::getTableRecord")
    }

    /// `getSelectedTableRecords()`.
    pub async fn selected_records(&self, _cx: &Cx) -> laravel::Result<Vec<Record>> {
        not_ported("Table::getSelectedTableRecords")
    }
}
