//! `App\Support\TenantDataMigrations`: the migrations that load one business's own data, a folder
//! per tenant, and the data files that they read:
//!
//! ```text
//! database/migrations/tenant_data/<tenant>/   the migrations
//! database/data/<tenant>/                     the files
//! ```
//!
//! The folders are point-filament's (`PHP_DATABASE_PATH`). Rust only reads them: it never runs a
//! migration on the shared database.

use std::path::{Path, PathBuf};

use laravel::db;

use crate::config::PhpApp;
use crate::models::central::Tenant;
use crate::support::{ascii, php, shared};
use crate::tenancy::Scoped;

pub const FOLDER: &str = "migrations/tenant_data";

/// PHP's `database_path($path)`.
pub fn database_path(path: &str) -> PathBuf {
    Path::new(&laravel::config().section::<PhpApp>().database_path).join(path)
}

pub fn root() -> PathBuf {
    database_path(FOLDER)
}

/// Every tenant folder, sorted.
pub fn folders() -> Vec<String> {
    let mut folders: Vec<String> = std::fs::read_dir(root())
        .into_iter()
        .flatten()
        .filter_map(Result::ok)
        .filter(|entry| entry.path().is_dir())
        .map(|entry| entry.file_name().to_string_lossy().into_owned())
        .filter(|name| !name.starts_with('.'))
        .collect();
    folders.sort();

    folders
}

pub fn path(folder: &str) -> PathBuf {
    root().join(folder)
}

/// A data file of a tenant's folder, or the folder itself for an empty `file`.
pub fn data_path(folder: &str, file: &str) -> PathBuf {
    let folder = database_path("data").join(folder);

    if file.is_empty() { folder } else { folder.join(file) }
}

/// The folder meant by `tenant`: a folder's name, or a tenant's id, slug or name, which leads to the
/// folder of its slug or else of its name.
pub async fn resolve(tenant: &str) -> Option<String> {
    let folders = folders();
    let wanted = php::trim(tenant);

    for candidate in [wanted.to_owned(), ascii::slug(wanted, '-')] {
        if let Some(folder) = folders.iter().find(|folder| folder.eq_ignore_ascii_case(&candidate)) {
            return Some(folder.clone());
        }
    }

    // Without a tenants table there's nothing to look up.
    let record = find(wanted).await.ok().flatten()?;

    [record.slug, ascii::slug(&record.name, '-')]
        .into_iter()
        .find(|candidate| !candidate.is_empty() && folders.contains(candidate))
}

async fn find(wanted: &str) -> laravel::Result<Option<Tenant>> {
    let tenants = Tenant::scoped().await?;
    let is_id = !wanted.is_empty() && wanted.bytes().all(|byte| byte.is_ascii_digit());

    if is_id {
        tenants
            .filter(Tenant::id.eq(php::int(wanted).unsigned_abs()))
            .first()
            .await
    } else {
        tenants
            .filter(Tenant::slug.eq(wanted) | Tenant::name.eq(wanted))
            .first()
            .await
    }
}

/// Every migration in the folder, by name.
pub fn migrations(folder: &str) -> Vec<String> {
    let mut names: Vec<String> = std::fs::read_dir(path(folder))
        .into_iter()
        .flatten()
        .filter_map(Result::ok)
        .filter_map(|entry| {
            entry
                .file_name()
                .to_string_lossy()
                .strip_suffix(".php")
                .map(str::to_owned)
        })
        .filter(|name| name.contains('_') && !name.starts_with('.'))
        .collect();
    names.sort();

    names
}

/// The folder's migrations that haven't run.
pub async fn pending(folder: &str) -> laravel::Result<Vec<String>> {
    let files = migrations(folder);
    if !shared::connection()?.schema().has_table("migrations").await? {
        return Ok(files);
    }
    let ran: Vec<String> = db::table("migrations")
        .connection(shared::SHARED)
        .order_by(db::col("batch").asc())
        .order_by(db::col("migration").asc())
        .pluck("migration")
        .await?;

    Ok(files.into_iter().filter(|file| !ran.contains(file)).collect())
}
