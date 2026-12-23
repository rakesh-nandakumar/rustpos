//! The cell of `KIT.md`: a table column's value or an infolist entry's, as texts and icons.

use data::support::exceptions::not_ported;
use serde_json::Value;

use crate::cx::Cx;
use crate::dynamic::Dynamic;
use crate::props::Props;

/// Formats a value with the properties that columns and entries share. `cx.state()` is the value
/// before `formatStateUsing`, which is `format`.
pub async fn render(_kind: &str, _props: &Props, _format: Option<&Dynamic>, _cx: &Cx) -> laravel::Result<Value> {
    not_ported("CanFormatState")
}
