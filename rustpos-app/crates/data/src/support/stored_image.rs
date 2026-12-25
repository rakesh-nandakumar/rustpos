//! `App\Models\Concerns\HasStoredImage`: products and bundles keep the storage path of their
//! picture in `image_url`, never a URL, because the URL depends on the storage host of the day.

use super::php;
use crate::services::storage::tenant_storage;

/// The stored picture as a URL that a browser can load, or `None` without one. Old rows hold two
/// other shapes, both from local storage: `/storage//storage/…` and `storage/…`.
pub async fn resolve(value: Option<&str>) -> laravel::Result<Option<String>> {
    let value = value.map(php::trim).unwrap_or_default();
    if value.is_empty() {
        return Ok(None);
    }

    let value = without_doubled_prefix(value);
    if value.starts_with("storage/") {
        return Ok(Some(format!("/{value}")));
    }

    tenant_storage::resolve_url(Some(&value), None).await
}

/// `preg_replace('#/storage//+storage/#', '/storage/', $value)`.
fn without_doubled_prefix(value: &str) -> String {
    let mut result = String::with_capacity(value.len());
    let mut rest = value;
    while let Some(start) = rest.find("/storage//") {
        let (before, found) = rest.split_at(start);
        result.push_str(before);
        rest = match found["/storage".len()..]
            .trim_start_matches('/')
            .strip_prefix("storage/")
        {
            Some(after) => {
                result.push_str("/storage/");
                after
            }
            None => {
                result.push('/');
                &found[1..]
            }
        };
    }
    result.push_str(rest);

    result
}
