//! Addresses.

/// `FilamentView::hasSpaMode($url)`: whether the browser may open it without leaving the app.
pub(crate) fn is_in_app(url: &str) -> bool {
    url.starts_with('/') && !url.starts_with("//")
}
