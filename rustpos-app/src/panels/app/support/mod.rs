//! `App\Filament\Support`: the fields, filters and columns that more than one screen has.

pub mod filters;
pub mod label_print;
pub mod return_flow;
pub mod selects;
pub mod statuses;
pub mod till_filter;
pub mod timeline;

use admin::prelude::*;

use crate::support::exceptions;
use crate::tenancy::context;

/// `Chip::documentNumber($name)`: the grey pill of a document's number, a click on which copies it.
pub fn document_number(name: &str) -> Column {
    TextColumn::make(name)
        .badge()
        .color("gray")
        .font_family("mono")
        .copyable()
        .copy_message("Number copied")
}

/// The address of one of the workspace's own routes: `route('invoices.print', ..)`.
pub async fn tenant_url(path: &str) -> laravel::Result<String> {
    let tenant = context::current().tenant().await?;
    let tenant = tenant.ok_or_else(|| exceptions::logic("a tenant's address without a tenant"))?;

    Ok(tenant.url(path))
}

/// `ThermalReceipt::action($name, $payload)`: "Print Mini", which shows a slip with what the list
/// shows now. The payload is `title`, `meta`, `rows` and maybe `totals` and `footer`.
pub fn thermal_receipt<F, Fut>(name: &str, payload: F) -> Action
where
    F: Fn(Cx) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
{
    let payload = std::sync::Arc::new(payload);

    Action::make(name)
        .label("Print Mini")
        .icon("heroicon-m-printer")
        .color("gray")
        .modal_width("md")
        .modal_heading("Receipt Preview")
        .modal_submit_action_when(false)
        .modal_cancel_action_label("Close")
        .modal_content(move |cx: Cx| {
            let payload = payload.clone();
            async move {
                let view = laravel::view::view("filament.pages.reports.partials.receipt", payload(cx).await?);

                Ok(admin::value::html(view.render()?.into_string()))
            }
        })
}

/// `fn () => app(CurrentContext::class)->currencyCode()`, for `money(..)`.
pub async fn currency_code() -> laravel::Result<String> {
    context::current().currency_code().await
}

/// `fn () => app(CurrentContext::class)->currencySymbol()`, for `prefix(..)`.
pub async fn currency_symbol() -> laravel::Result<String> {
    context::current().currency_symbol().await
}

/// `Str::plural($word, $count)` for a word that only takes an "s".
pub fn plural(word: &str, count: i64) -> String {
    match count.abs() {
        1 => word.to_owned(),
        _ => format!("{word}s"),
    }
}

/// `ucfirst($text)`.
pub fn ucfirst(text: &str) -> String {
    let mut letters = text.chars();

    match letters.next() {
        Some(first) => first.to_ascii_uppercase().to_string() + letters.as_str(),
        None => String::new(),
    }
}
