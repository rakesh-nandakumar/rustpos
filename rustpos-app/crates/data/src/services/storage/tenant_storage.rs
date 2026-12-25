//! `App\Services\Storage\TenantStorage`: every file that a business keeps, such as its logo.
//!
//! All businesses share the platform's one bucket ([`storage_config`](super::storage_config)).
//! Each has a folder of its own, `<prefix>/<tenant id>/`. The database holds the path in the
//! bucket, never the URL, which changes with the bucket's public host.

use futures_util::TryStreamExt;
use laravel::db::{self, col, values};
use laravel::storage::Disk;
use laravel::str;
use serde::Serialize;

use super::storage_config::{self, Resolved};
use crate::config::Tenancy;
use crate::models::central::Tenant;
use crate::support::{clock, exceptions, php, shared};
use crate::tenancy::{Scoped, context, stamps};

pub const QUOTA_EXCEEDED: &str = "App\\Exceptions\\StorageQuotaExceededException";

/// A file to store.
#[derive(Clone, Copy, Debug)]
pub struct NewFile<'a> {
    pub bytes: &'a [u8],
    /// By what's in it.
    pub mime: Option<&'a str>,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Usage {
    pub bytes: u64,
    pub files: u64,
}

/// Stores a file of the current business under a random name, and returns its path in the bucket.
/// Fails when nothing is configured, or when the platform's quota has no room for it.
pub async fn put_file(dir: &str, file: NewFile<'_>) -> laravel::Result<String> {
    let Some(tenant) = context::current().tenant().await? else {
        return Err(exceptions::runtime("TenantStorage requires an active tenant context."));
    };
    let size = file.bytes.len() as u64;
    assert_within_quota(size).await?;

    let dir = dir.trim_matches('/');
    let folder = if dir.is_empty() {
        prefix(tenant.id)
    } else {
        format!("{}/{dir}", prefix(tenant.id))
    };
    let extension = file
        .mime
        .and_then(extension_of)
        .map(|extension| format!(".{extension}"));
    let path = format!("{folder}/{}{}", str::random(40), extension.unwrap_or_default());
    disk().await?.put(&path, file.bytes.to_vec()).await?;

    // The quota and the list of businesses count on these being up to date.
    shared::table("tenants")
        .filter(col("id").eq(tenant.id))
        .update(stamps::touch(values! {
            storage_used_bytes: db::raw!("storage_used_bytes + {size}"),
            storage_files_count: db::raw!("storage_files_count + 1"),
            storage_calculated_at: clock::now(),
        }))
        .await?;

    Ok(path)
}

/// Deletes a file of the current business, and takes it off what the business uses.
pub async fn delete(path: &str) -> laravel::Result<()> {
    let Some(tenant) = context::current().tenant().await? else {
        return Err(exceptions::runtime("TenantStorage requires an active tenant context."));
    };
    let disk = disk().await?;
    let size = match disk.exists(path).await? {
        true => disk.size(path).await?,
        false => 0,
    };
    disk.delete(path).await?;
    if size == 0 {
        return Ok(());
    }

    shared::table("tenants")
        .filter(col("id").eq(tenant.id))
        .update(stamps::touch(values! {
            storage_used_bytes: db::raw!("CASE WHEN storage_used_bytes > {size} THEN storage_used_bytes - {size} ELSE 0 END"),
            storage_files_count: db::raw!("CASE WHEN storage_files_count > 0 THEN storage_files_count - 1 ELSE 0 END"),
            storage_calculated_at: clock::now(),
        }))
        .await?;

    Ok(())
}

/// The businesses share the quota, so what they all use counts.
async fn assert_within_quota(incoming: u64) -> laravel::Result<()> {
    let Some(quota) = storage_config::quota_bytes().await? else {
        return Ok(());
    };
    let used = Tenant::scoped().await?.sum(Tenant::storage_used_bytes).await?;
    if used.map_or(0.0, php::float) + incoming as f64 > quota as f64 {
        return Err(exceptions::exception(
            QUOTA_EXCEEDED,
            "Platform file storage is at capacity. Free up space or raise the quota in Master Control → Storage.",
        ));
    }

    Ok(())
}

/// What an image column holds, as a URL to show: a path in the bucket, or a URL from before files
/// moved there. Storage that can't answer shows no image, and doesn't take the page down.
///
/// The tenant doesn't matter, since there is one bucket.
pub async fn resolve_url(value: Option<&str>, _tenant: Option<&Tenant>) -> laravel::Result<Option<String>> {
    let value = value.map(php::trim).unwrap_or_default();
    if value.is_empty() {
        return Ok(None);
    }
    let lower = value.to_ascii_lowercase();
    if value.starts_with('/')
        || value.starts_with("data:")
        || lower.starts_with("http://")
        || lower.starts_with("https://")
    {
        return Ok(Some(value.to_owned()));
    }

    Ok(match display_url(value).await {
        Ok(url) => Some(url),
        Err(error) => {
            laravel::report(error);
            None
        }
    })
}

/// The absolute URL of a path in the bucket.
pub async fn display_url(path: &str) -> laravel::Result<String> {
    if let Resolved::Bucket(bucket) = storage_config::resolve_or_fail().await?
        && let Some(url) = &bucket.url
    {
        return Ok(format!(
            "{}/{}",
            url.trim_end_matches('/'),
            path.trim_start_matches('/')
        ));
    }

    Ok(disk().await?.url(path).await?)
}

/// What a business really has in the bucket.
pub async fn usage(tenant: &Tenant) -> laravel::Result<Usage> {
    let disk = disk().await?;
    let files: Vec<_> = disk.all_files(&prefix(tenant.id)).try_collect().await?;
    let mut usage = Usage::default();
    for file in files {
        usage.bytes += disk.size(&file).await?;
        usage.files += 1;
    }

    Ok(usage)
}

pub async fn disk() -> laravel::Result<Disk> {
    storage_config::disk().await
}

/// `<prefix>/<tenant id>`, the folder that all files of a business are in.
pub fn prefix(tenant_id: u64) -> String {
    format!("{}/{tenant_id}", laravel::config().section::<Tenancy>().storage_prefix)
}

/// `guessExtension()` of the types that businesses upload.
fn extension_of(mime: &str) -> Option<&'static str> {
    Some(match mime {
        "image/png" => "png",
        "image/jpeg" => "jpg",
        "image/gif" => "gif",
        "image/webp" => "webp",
        "image/svg+xml" => "svg",
        "image/bmp" | "image/x-ms-bmp" => "bmp",
        "image/avif" => "avif",
        "image/heic" => "heic",
        "image/heif" => "heif",
        "image/tiff" => "tiff",
        "image/x-icon" | "image/vnd.microsoft.icon" => "ico",
        "application/pdf" => "pdf",
        _ => return None,
    })
}
