//! Addresses.

use serde_json::Value;

use crate::panel;

/// `FilamentView::hasSpaMode($url)`: whether the browser may open it without leaving the app.
pub(crate) fn is_in_app(url: &str) -> bool {
    panel::current().is_ok_and(|panel| panel.spa) && url.starts_with('/') && !url.starts_with("//")
}

/// The script that opens an address: `Livewire.navigate(..)` when the panel is an SPA.
pub(crate) fn opens(url: &str) -> String {
    let address = js_string(url);
    match panel::current().is_ok_and(|panel| panel.spa) {
        true => format!("Livewire.navigate({address})"),
        false => format!("(window.location.href = {address})"),
    }
}

/// `Js::from($text)`: a JavaScript string that's safe in an attribute.
fn js_string(text: &str) -> String {
    let json = Value::from(text).to_string();
    let inner = &json[1..json.len() - 1];
    let escaped = inner
        .replace("\\\"", "\\u0022")
        .replace('/', "\\/")
        .replace('<', "\\u003C")
        .replace('>', "\\u003E")
        .replace('&', "\\u0026")
        .replace('\'', "\\u0027");

    format!("'{escaped}'")
}
