//! Deleting a tenant's data from Master Control, and putting it back: point-filament's
//! `app/Services/Tenancy/DataPurge`.
//!
//! 1. [`purge_catalog::normalize`] checks what the operator picked.
//! 2. [`purge_planner::plan`] works out, without changing anything, exactly which rows go.
//! 3. [`data_purge_service::execute`] works the plan out again, and only deletes when it's the one
//!    that the operator saw. It writes a backup first.
//! 4. [`data_restore_service::restore`] reads that backup back.
//!
//! Either app reads the backups of the other.
//!
//! A request must run [`data_purge_service::execute`] and [`data_restore_service::restore`] in
//! `laravel::task::background`: when the browser goes away, the request's own work is dropped at
//! once, and the lock on the tenant would stay for an hour.
//!
//! Also ports `App\Services\Tenancy\DataPurge\PurgeAbortedException` and
//! `App\Services\Tenancy\DataPurge\PurgeConflictException`.

pub mod backup_pruning;
pub mod data_purge_audit;
pub mod data_purge_service;
pub mod data_restore_service;
pub mod purge_backup;
pub(crate) mod purge_caches;
pub mod purge_catalog;
pub mod purge_config;
pub mod purge_graph;
mod purge_numbering;
pub mod purge_plan;
pub mod purge_planner;
pub mod purge_token;
pub mod tenant_state_reconciler;
pub mod tenant_statuses;

pub use purge_catalog::Selection;
pub use purge_graph::PurgeGraph;
pub use purge_plan::PurgePlan;

use crate::support::exceptions;

/// It would be unsafe to go on, so nothing was changed. The message is for an operator.
pub const ABORTED: &str = "App\\Services\\Tenancy\\DataPurge\\PurgeAbortedException";

/// The data changed since the preview, or another purge is running. Nothing was changed.
pub const CONFLICT: &str = "App\\Services\\Tenancy\\DataPurge\\PurgeConflictException";

fn aborted(message: impl Into<String>) -> laravel::Error {
    exceptions::exception(ABORTED, message)
}

fn conflict(message: impl Into<String>) -> laravel::Error {
    exceptions::exception(CONFLICT, message)
}

/// The lock that keeps two purges or restores of one tenant apart, in either app.
async fn exclusively<T>(tenant_id: u64, work: impl AsyncFnOnce() -> laravel::Result<T>) -> laravel::Result<T> {
    let name = format!("tenant-data-operation:{tenant_id}");

    crate::support::cache_lock::attempt(&name, 3600, work)
        .await?
        .ok_or_else(|| conflict("Another purge or restore is already running for this tenant. Try again in a moment."))
}
