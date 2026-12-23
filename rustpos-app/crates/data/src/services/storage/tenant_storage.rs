//! `App\Services\Storage\TenantStorage`, not ported yet: only the signature that others call.

use crate::models::central::Tenant;
use crate::support::{exceptions, php};

/// `resolveUrl()`. A value that already is a URL or a path comes back as it is; a path on the
/// tenant's storage isn't ported.
pub async fn resolve_url(value: Option<&str>, _tenant: Option<&Tenant>) -> laravel::Result<Option<String>> {
    let value = value.map(php::trim).unwrap_or_default();
    if value.is_empty() {
        return Ok(None);
    }
    let lower = value.to_ascii_lowercase();
    if value.starts_with('/') || value.starts_with("data:") || lower.starts_with("http://") || lower.starts_with("https://") {
        return Ok(Some(value.to_owned()));
    }

    exceptions::not_ported("App\\Services\\Storage\\TenantStorage@resolveUrl")
}
