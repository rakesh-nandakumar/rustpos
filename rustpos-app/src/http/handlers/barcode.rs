//! `App\Http\Controllers\BarcodeController`: barcodes as pictures.

use std::collections::BTreeMap;

use laravel::prelude::*;

use super::print::{key, query};
use crate::models::catalog::Product;
use crate::models::inventory::{BarcodeLabel, StockBatch};
use crate::services::{barcode_generator, label_print};
use crate::support::php;
use crate::tenancy::Scoped;

const CACHED: &str = "public, max-age=86400";

fn format(request: &Request) -> laravel::Result<&str> {
    match request.route("format") {
        Some(format @ ("png" | "svg")) => Ok(format),
        _ => Err(laravel::abort(404).into()),
    }
}

/// `preg_replace('/[^A-Za-z0-9_-]+/', '-', $value)`.
fn file_stem(value: &str) -> String {
    let mut stem = String::new();
    let mut replaced = false;
    for letter in value.chars() {
        if letter.is_ascii_alphanumeric() || letter == '_' || letter == '-' {
            stem.push(letter);
            replaced = false;
        } else if !replaced {
            stem.push('-');
            replaced = true;
        }
    }

    stem
}

fn picture(bytes: Vec<u8>, content_type: &'static str) -> Response {
    bytes
        .into_response()
        .with_header("content-type", content_type)
        .with_header("cache-control", CACHED)
}

fn attachment(response: Response, name: &str) -> Response {
    response.with_header("content-disposition", format!("attachment; filename=\"{name}\""))
}

/// The code as a picture. Only an address that names a label size is scaled, so that the pictures on
/// the screens keep their own.
fn render(value: &str, format: &str, query: &BTreeMap<String, String>) -> laravel::Result<Response> {
    let size = query.get("size").map_or("", String::as_str);
    let preset = label_print::size(size).map(|_| label_print::pixel_dimensions_for(size));
    let rendered = barcode_generator::render(value, format, preset.map(|size| size.0), preset.map(|size| size.1))?;

    let response = picture(rendered.bytes, rendered.content_type);
    if !query.contains_key("download") {
        return Ok(response);
    }
    let suffix = preset.map_or_else(String::new, |_| format!("-{size}"));

    Ok(attachment(
        response,
        &format!("barcode-{}{suffix}.{format}", file_stem(value)),
    ))
}

/// A product's own barcode, or its SKU when it was never given one.
pub async fn product(request: Request) -> laravel::Result<Response> {
    let product = Product::scoped()
        .await?
        .find(key(&request, "product"))
        .await?
        .or_abort(404)?;
    let format = format(&request)?;
    let value = product
        .barcode
        .as_deref()
        .filter(|barcode| !php::empty(Some(barcode)))
        .unwrap_or(&product.sku);
    if php::blank(Some(value)) {
        laravel::abort!(404, "This product has no barcode value to render.");
    }

    let query = query(&request);
    if !query.contains_key("download") || format != "png" {
        return render(value, format, &query);
    }

    let price = match query.get("show_price").map(String::as_str) {
        Some("1") => match query.get("manual_price").filter(|price| !price.is_empty()) {
            Some(price) => Some(php::float_from_str(price)),
            None => StockBatch::scoped()
                .await?
                .filter(StockBatch::product_id.eq(product.id))
                .first()
                .await?
                .map(|lot| lot.sale_price.map_or(0.0, php::float)),
        },
        _ => None,
    };
    let bytes = barcode_generator::labelled(&product.name, value, price)?;

    Ok(attachment(
        picture(bytes, "image/png"),
        &format!("barcode-{}.png", file_stem(value)),
    ))
}

/// A label the shop printed carries its own code: the lot, serial and quantity go with it.
pub async fn label(request: Request) -> laravel::Result<Response> {
    let label = BarcodeLabel::scoped()
        .await?
        .find(key(&request, "label"))
        .await?
        .or_abort(404)?;

    render(&label.code, format(&request)?, &query(&request))
}

/// Any code, such as a receipt's number. Public: it only draws what the receipt already shows.
pub async fn generate(request: Request) -> laravel::Result<Response> {
    let query = query(&request);
    let code = query.get("code").map_or("", String::as_str);
    if php::blank(Some(code)) {
        laravel::abort!(400, "No code provided.");
    }
    let format = query.get("format").map_or("svg", String::as_str);
    let rendered = barcode_generator::render(code, format, None, None)?;

    Ok(picture(rendered.bytes, rendered.content_type))
}
