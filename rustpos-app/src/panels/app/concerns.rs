//! `App\Filament\Resources\Concerns\HasStandardTableFeatures`: what every listing shares.

use admin::action::{Action, ExportAction, ExportBulkAction};
use admin::cx::Cx;
use admin::export::{self, Exporter};
use admin::resource::Resource;
use admin::table::Table;
use serde_json::{Value, json};

use crate::models::Branch;
use crate::models::catalog::Product;
use crate::services::pdf;
use crate::services::stock_exceptions::InsufficientStockException;
use crate::support::ascii::slug;
use crate::support::{clock, exceptions, quantity};
use crate::tenancy::Scoped;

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

/// `array_keys($record->getChanges())` after a save, from the record's attributes before and after.
pub fn changed_columns(before: &Value, after: &Value) -> Vec<String> {
    let columns = after.as_object().into_iter().flatten();

    columns
        .filter(|(name, value)| before.get(name) != Some(value))
        .map(|(name, _)| name.clone())
        .collect()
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

/// `standardExportActions()`: the four buttons above a list. Without an exporter, only Print.
pub fn standard_export_actions(resource: &'static dyn Resource) -> Vec<Action> {
    let button = |action: Action, class: Value| action.extra_attributes(class);
    let class = json!({ "class": "native-styled-export-btn" });
    let print = button(
        Action::make("print").label("Print").icon("heroicon-o-printer"),
        json!({ "class": "native-styled-export-btn", "onclick": "window.print()" }),
    );
    let Some(exporter) = resource.config().exporter else {
        return vec![print];
    };

    vec![
        button(ExportAction::make().named("export_json"), class.clone())
            .label("Export JSON")
            .exporter(exporter)
            .icon("heroicon-o-code-bracket")
            .authorize(|_: Cx| resource.can_export()),
        button(pdf_export_action(resource, exporter), class.clone()),
        button(csv_export_action(resource, exporter), class),
        print.authorize(|_: Cx| resource.can_export()),
    ]
}

/// `standardExportBulkActions()`.
pub fn standard_export_bulk_actions(resource: &'static dyn Resource) -> Vec<Action> {
    let exporter = resource.config().exporter;

    exporter
        .map(|exporter| {
            ExportBulkAction::make()
                .exporter(exporter)
                .authorize(|_: Cx| resource.can_export())
        })
        .into_iter()
        .collect()
}

pub fn pdf_export_action(resource: &'static dyn Resource, exporter: &'static dyn Exporter) -> Action {
    Action::make("exportPdf")
        .label("Export PDF")
        .icon("heroicon-m-document-arrow-down")
        .color("gray")
        .authorize(|_: Cx| resource.can_export())
        .action(move |cx: Cx| async move {
            let title = resource.config().plural_label;
            let (headings, mut rows) = exported(resource, exporter, &cx).await?;
            for cell in rows.iter_mut().flatten().filter(|cell| cell.is_empty()) {
                "—".clone_into(cell);
            }
            let plural = if rows.len() == 1 { "row" } else { "rows" };
            let html = laravel::view::view(
                "filament.exports.table-pdf",
                json!({ "title": title, "headings": headings, "rows": rows, "str_row": { "plural": plural } }),
            );
            let file = pdf::landscape(html.render()?.into_string()).await?;

            cx.download_file(&file_name(title, "pdf"), "application/pdf", file)
                .await
        })
}

pub fn csv_export_action(resource: &'static dyn Resource, exporter: &'static dyn Exporter) -> Action {
    Action::make("exportCsv")
        .label("Export CSV")
        .icon("heroicon-o-document")
        .color("gray")
        .authorize(|_: Cx| resource.can_export())
        .action(move |cx: Cx| async move {
            let (headings, rows) = exported(resource, exporter, &cx).await?;
            let lines = std::iter::once(&headings).chain(&rows);
            let content: String = lines.map(|row| export::csv_line(row)).collect();

            cx.download_file(
                &file_name(resource.config().plural_label, "csv"),
                "text/csv",
                content.into_bytes(),
            )
            .await
        })
}

/// The headings and every row that the list shows now, on all its pages.
async fn exported(
    resource: &dyn Resource,
    exporter: &dyn Exporter,
    cx: &Cx,
) -> laravel::Result<(Vec<String>, Vec<Vec<String>>)> {
    if !resource.can_export().await? {
        return Err(laravel::abort(403));
    }
    let columns = exporter.columns().await?;
    let records = admin::runtime::table_records(cx).await?;
    let headings = columns.iter().map(export::ExportColumn::heading).collect();

    Ok((headings, export::cells(exporter, &columns, records, cx).await?))
}

fn file_name(title: &str, extension: &str) -> String {
    let moment = clock::now().strftime("%Y-%m-%d-%H%M%S");

    format!("{}-{moment}.{extension}", slug(title, '-'))
}

/// `ReportsStockShortfall::stockShortfall($e, $field)`: a shortage of stock as an error next to a
/// field, with names in place of the exception's ids.
pub async fn stock_shortfall(shortage: &InsufficientStockException, field: &str) -> laravel::Result<laravel::Error> {
    let product = Product::scoped()
        .await?
        .with(Product::base_unit)
        .find(shortage.product_id)
        .await?;
    let branch = Branch::scoped().await?.find(shortage.branch_id).await?;
    let unit = product.as_ref().and_then(|product| product.base_unit.as_ref());
    let message = format!(
        "{} has only {} at {}, but this needs {}.",
        product.as_ref().map_or("This product", |product| product.name.as_str()),
        quantity::format(shortage.available, unit),
        branch.as_ref().map_or("that branch", |branch| branch.name.as_str()),
        quantity::format(shortage.requested, unit),
    );

    Ok(exceptions::invalid(field, message))
}
