//! What the command `tenant-data:prune-backups` does. While both apps run, only PHP's scheduler
//! runs it.

use std::collections::HashSet;
use std::time::{Duration, SystemTime};

use laravel::model::update;
use laravel::stream::TryStreamExt;

use super::purge_backup;
use super::purge_config::BACKUP_DIRECTORY;
use crate::models::central::TenantDataPurge;
use crate::support::clock;
use crate::tenancy::Scoped;

/// Deletes the backups that are kept long enough, and says how many. A purge that was restored
/// keeps saying so; only one that wasn't "expires".
pub async fn prune_expired() -> laravel::Result<u64> {
    let expired = TenantDataPurge::unscoped()
        .filter(TenantDataPurge::backup_path.is_not_null())
        .filter(TenantDataPurge::expires_at.le(clock::now()))
        .order_by(TenantDataPurge::id)
        .get()
        .await?;

    let mut pruned = 0;
    for mut purge in expired {
        if let Some(path) = &purge.backup_path {
            purge_backup::delete(path).await?;
        }
        let status = if purge.status == TenantDataPurge::STATUS_COMPLETED {
            TenantDataPurge::STATUS_EXPIRED.to_owned()
        } else {
            purge.status.clone()
        };
        update!(purge {
            backup_path: None::<String>,
            status: status,
        })
        .await?;
        pruned += 1;
    }

    Ok(pruned)
}

/// Deletes the files that no purge points to, and says how many. A purge that was killed half-way
/// leaves one. One that still runs has a day to finish.
pub async fn prune_orphans() -> laravel::Result<u64> {
    let disk = purge_backup::disk()?;
    let paths = TenantDataPurge::unscoped()
        .filter(TenantDataPurge::backup_path.is_not_null())
        .pluck(TenantDataPurge::backup_path)
        .await?;
    let referenced: HashSet<String> = paths.into_iter().flatten().collect();
    let cutoff = SystemTime::UNIX_EPOCH + Duration::from_secs(laravel::now().timestamp().as_second().unsigned_abs())
        - Duration::from_secs(86_400);

    let mut removed = 0;
    let mut files = disk.all_files(BACKUP_DIRECTORY);
    while let Some(file) = files.try_next().await? {
        let is_recent = disk.last_modified(&file).await?.is_none_or(|at| at > cutoff);
        if referenced.contains(&file) || is_recent {
            continue;
        }
        disk.delete(&file).await?;
        removed += 1;
    }

    Ok(removed)
}
