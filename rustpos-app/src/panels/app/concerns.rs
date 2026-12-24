//! `App\Filament\Resources\Concerns\HasStandardTableFeatures`: what every listing shares.

use admin::cx::Cx;
use admin::resource::Resource;
use admin::table::Table;
use serde_json::{Value, json};

/// `standardTableDefaults($table)`.
pub fn standard_table_defaults(table: Table) -> Table {
    table.persist_filters_in_session().persist_search_in_session().striped()
}

/// `tableInfoBox($text)`: what the table holds and what one can do there.
pub fn table_info_box(text: &str) -> laravel::Result<Value> {
    let view = laravel::view::view("filament.partials.table-info-box", json!({ "text": text }));

    // An `HtmlString`: a plain string would show as the box's source.
    Ok(admin::value::html(view.render()?.into_string()))
}

/// The `$changes` loop of the edit pages: the names of the fields that differ, and each one's
/// `{from, to}`, which PHP writes as `[]` when none does.
pub fn changes(old: &Value, new: &Value, fields: &[&str]) -> (Vec<String>, Value) {
    let mut changes = serde_json::Map::new();
    for &field in fields {
        if old[field] != new[field] {
            changes.insert(field.to_owned(), json!({ "from": old[field], "to": new[field] }));
        }
    }
    let changed = changes.keys().cloned().collect();

    (changed, if changes.is_empty() { json!([]) } else { changes.into() })
}

/// `standardRecordUrl()`: a click on a row opens its view page or, without one, its edit page.
pub async fn standard_record_url(resource: &dyn Resource, cx: &Cx) -> laravel::Result<Value> {
    let Some(record) = cx.any_record() else {
        return Ok(Value::Null);
    };
    let page = if resource.has_page("view") { "view" } else { "edit" };
    let allowed = match page {
        "view" => resource.can_view(&record).await?,
        _ => resource.has_page("edit") && resource.can_edit(&record).await?,
    };

    match allowed {
        true => resource.url(page, Some(&record)).await.map(Value::from),
        false => Ok(Value::Null),
    }
}
