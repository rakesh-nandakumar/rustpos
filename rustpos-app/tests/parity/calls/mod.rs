//! Connects a scenario's PHP call to the Rust function that replaces it. A ported service adds a
//! module here and a line below.

mod audit_log;
mod batch_service;
mod branch_stock;
mod cart_discount_service;
mod document_number_service;
mod documents;
mod model_methods;
mod permission_catalog;
mod pwa;
mod serial_service;
mod stock_exceptions;
mod stock_movement_service;
mod support_helpers;
mod theme;

use serde::Serialize;
use serde_json::Value;

use crate::args::Args;

/// Runs a call such as `App\Services\DocumentNumberService@next`, or `None` when it isn't ported.
pub async fn call(call: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if call == "Illuminate\\Container\\Container@call" {
        return model_methods::call(args).await;
    }
    let (class, method) = call.split_once('@').or_else(|| call.split_once("::"))?;
    let class = class.strip_prefix("App\\")?;

    match class {
        "Models\\BranchStock" => branch_stock::call(method, args).await,
        "Services\\AuditLog" => audit_log::call(method, args).await,
        "Services\\BatchService" => batch_service::call(method, args).await,
        "Services\\CartDiscountService" => cart_discount_service::call(method, args).await,
        "Services\\DocumentNumberService" => document_number_service::call(method, args).await,
        "Services\\PermissionCatalog" => permission_catalog::call(method, args).await,
        "Services\\SerialService" => serial_service::call(method, args).await,
        "Services\\StockMovementService" => stock_movement_service::call(method, args).await,
        "Support\\ColumnWidth" => support_helpers::column_width(method, args).await,
        "Support\\Theme\\TenantTheme" => theme::tenant(method, args).await,
        "Support\\Theme\\ThemePalette" => theme::palette(method, args).await,
        "Support\\Theme\\ThemeFonts" => theme::fonts(method, args).await,
        "Support\\Theme\\ThemePresets" => theme::presets(method, args).await,
        "Support\\WhatsApp" => support_helpers::whats_app(method, args).await,
        "Support\\Invoice\\InvoiceCode" => documents::code(method, args).await,
        "Support\\Invoice\\InvoiceBarcode" => documents::barcode(method, args).await,
        "Support\\Invoice\\InvoiceBusiness" => documents::invoice_business(method, args).await,
        "Support\\Invoice\\InvoiceDocument" => documents::invoice_document(method, args).await,
        "Support\\Invoice\\InvoiceDocumentLine" => documents::document_line(method, args).await,
        "Support\\Invoice\\SampleInvoice" => documents::sample(method, args).await,
        "Support\\Invoice\\ProvisionalReceipt" => documents::receipt(method, args).await,
        "Support\\Pwa\\PwaIcons" => pwa::icons(method, args).await,
        "Support\\Pwa\\PwaManifest" => pwa::manifest(method, args).await,
        _ => None,
    }
}

/// A result as JSON.
pub fn json<T: Serialize>(result: laravel::Result<T>) -> Option<laravel::Result<Value>> {
    Some(
        result
            .map_err(stock_exceptions::by_class)
            .and_then(|value| Ok(serde_json::to_value(value)?)),
    )
}
