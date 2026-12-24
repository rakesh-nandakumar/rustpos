//! Jinja views, by the name of the Blade view that they replace.

use serde_json::Value;

use crate::cx::Cx;
use crate::props::Props;

/// Draws a view with `data` as its variables.
pub(crate) fn render(name: &str, data: &Value) -> laravel::Result<String> {
    Ok(laravel::view::view(name, data).render()?.into_string())
}

/// A property that holds a view's name or, when it has a tag in it, HTML.
pub(crate) async fn html_of(props: &Props, name: &str, data: &str, cx: &Cx) -> laravel::Result<Option<String>> {
    match props.text(name, cx).await? {
        Some(html) if html.contains('<') => Ok(Some(html)),
        Some(view) => render(&view, &props.get(data, cx).await?).map(Some),
        None => Ok(None),
    }
}
