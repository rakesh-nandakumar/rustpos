//! `App\Services\Tenancy\DatabaseTransfer\TenantDatabaseExportService`: exports that run on the
//! queue, with their progress and their cancelling.
//!
//! Progress is written on the `shared` connection, outside the snapshot that the export reads, so
//! that the page sees it while the export runs.

use laravel::db::{col, values};
use laravel::model::create;
use laravel::str;

use super::export_job::ExportTenantDatabase;
use super::streaming_tenant_exporter::{Progress, State};
use super::{CANCELLED, FOLDER, TRANSFER, disk, refused, tenant_database_service};
use crate::models::central::{CentralAdmin, Tenant, TenantDatabaseBackup, TenantDatabaseExport};
use crate::support::{cache_lock, clock, exceptions, shared};
use crate::tenancy::Scoped;

const TABLE: &str = "tenant_database_exports";
const UNFINISHED: [&str; 3] = ["queued", "running", "cancelling"];
const NOT_QUEUED: &str = "The export could not be queued. Check the export queue configuration.";

pub async fn start(tenant: &Tenant, admin: &CentralAdmin) -> laravel::Result<TenantDatabaseExport> {
    cache_lock::attempt(&format!("tenant-export-request:{}", tenant.id), 10, async || {
        let existing = TenantDatabaseExport::unscoped()
            .filter(TenantDatabaseExport::tenant_id.eq(tenant.id))
            .filter(TenantDatabaseExport::status.is_in(UNFINISHED.map(str::to_owned)))
            .first()
            .await?;
        if let Some(existing) = existing {
            return Ok(existing);
        }
        let id = str::uuid().to_string();
        create!(TenantDatabaseExport {
            id: id.clone(),
            tenant_id: tenant.id,
            central_admin_id: admin.id,
        })
        .await?;
        if let Err(error) = (ExportTenantDatabase { export_id: id.clone() }).dispatch().await {
            finish(&id, "failed", None, Some(NOT_QUEUED)).await?;
            tracing::error!(error = ?error, "Database transfer failed");
            return Err(refused(NOT_QUEUED));
        }

        find(&id).await
    })
    .await?
    .ok_or_else(|| refused("An export is already being requested. Try again in a moment."))
}

async fn find(id: &str) -> laravel::Result<TenantDatabaseExport> {
    TenantDatabaseExport::unscoped()
        .filter(TenantDatabaseExport::id.eq(id.to_owned()))
        .first()
        .await?
        .ok_or_else(|| exceptions::runtime("The export no longer exists."))
}

async fn finish(id: &str, status: &str, stage: Option<&str>, error: Option<&str>) -> laravel::Result<()> {
    let now = clock::now();
    let mut changes = values! { status: status, finished_at: now, updated_at: now };
    if let Some(stage) = stage {
        changes = changes.set("stage", stage);
    }
    if let Some(error) = error {
        changes = changes.set("error", error);
    }
    shared::table(TABLE).filter(col("id").eq(id)).update(changes).await?;

    Ok(())
}

async fn locked(id: &str) -> laravel::Result<Option<(String, i8)>> {
    shared::table(TABLE)
        .filter(col("id").eq(id))
        .lock_for_update()
        .select(["status", "cancel_requested"])
        .first::<(String, i8)>()
        .await
}

pub async fn cancel(operation: &TenantDatabaseExport) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let Some((status, _)) = locked(&operation.id).await? else {
            return Err(exceptions::runtime("The export no longer exists."));
        };
        if !UNFINISHED.contains(&status.as_str()) {
            return Ok(());
        }
        let queued = status == "queued";
        let now = clock::now();
        shared::table(TABLE)
            .filter(col("id").eq(operation.id.as_str()))
            .update(values! {
                cancel_requested: true,
                status: if queued { "cancelled" } else { "cancelling" },
                stage: if queued { "Export cancelled" } else { "Stopping export and removing partial files" },
                finished_at: queued.then_some(now),
                updated_at: now,
            })
            .await?;

        Ok(())
    })
    .await
}

/// What the exporter calls between its steps: stops it when a cancel was asked for.
pub async fn report(id: &str, state: &State) -> laravel::Result<()> {
    let cancelled = shared::table(TABLE)
        .filter(col("id").eq(id))
        .filter(col("cancel_requested").eq(true))
        .exists()
        .await?;
    if cancelled {
        return Err(exceptions::exception(CANCELLED, ""));
    }
    let now = clock::now();
    shared::table(TABLE)
        .filter(col("id").eq(id))
        .filter(col("status").eq("running"))
        .update(values! {
            stage: state.stage.as_str(),
            processed_rows: state.processed_rows,
            total_rows: state.total_rows,
            bytes: state.bytes,
            heartbeat_at: now,
            updated_at: now,
        })
        .await?;

    Ok(())
}

pub async fn run(id: &str) -> laravel::Result<()> {
    let now = clock::now();
    let claimed = shared::table(TABLE)
        .filter(col("id").eq(id))
        .filter(col("status").eq("queued"))
        .filter(col("cancel_requested").eq(false))
        .update(values! {
            status: "running",
            stage: "Preparing export",
            started_at: now,
            heartbeat_at: now,
            updated_at: now,
        })
        .await?;
    if claimed == 0 {
        return Ok(()); // Cancelled, completed, or already claimed by another worker.
    }

    match publish(id).await {
        Ok(()) => Ok(()),
        Err(error) if exceptions::is(&error, CANCELLED) => {
            finish(id, "cancelled", Some("Export cancelled"), None).await
        }
        Err(error) => {
            tracing::error!(error = ?error, "Database transfer failed");
            let reason = if exceptions::is(&error, TRANSFER) {
                error.to_string()
            } else {
                "The export failed. Check the server log for details, then retry.".to_owned()
            };

            finish(id, "failed", Some("Export failed"), Some(&reason)).await
        }
    }
}

async fn publish(id: &str) -> laravel::Result<()> {
    let operation = find(id).await?;
    let tenant = Tenant::unscoped()
        .filter(Tenant::id.eq(operation.tenant_id))
        .first()
        .await?
        .ok_or_else(|| exceptions::runtime("The tenant no longer exists."))?;
    let admin = CentralAdmin::unscoped()
        .filter(CentralAdmin::id.eq(operation.central_admin_id))
        .filter(CentralAdmin::is_active.eq(true))
        .first()
        .await?
        .ok_or_else(|| exceptions::runtime("The operator is no longer active."))?;
    let progress = Progress(id.to_owned());
    let backup = tenant_database_service::export(&tenant, &admin, Some(&progress), Some(id)).await?;

    // Serialize the race between cancelling and completing. A cancelled export publishes no file.
    shared::transaction(async |_| {
        let cancelled = locked(id).await?.is_some_and(|(_, cancelled)| cancelled != 0);
        if cancelled {
            disk()?.delete(&backup.path).await?;
            shared::table("tenant_database_backups")
                .filter(col("id").eq(backup.id))
                .delete()
                .await?;

            return finish(id, "cancelled", Some("Export cancelled"), None).await;
        }
        let now = clock::now();
        shared::table(TABLE)
            .filter(col("id").eq(id))
            .update(values! {
                status: "completed",
                stage: "Backup ready to download",
                backup_id: backup.id,
                finished_at: now,
                heartbeat_at: now,
                updated_at: now,
            })
            .await?;

        Ok(())
    })
    .await
}

/// The job's worker stopped or ran out of time: nothing half made stays behind.
pub async fn failed(id: &str) -> laravel::Result<()> {
    let tenant = shared::table(TABLE)
        .filter(col("id").eq(id))
        .select(["tenant_id"])
        .first::<(u64,)>()
        .await?;
    let now = clock::now();
    let updated = shared::table(TABLE)
        .filter(col("id").eq(id))
        .filter(col("status").is_in(UNFINISHED))
        .update(values! {
            status: "failed",
            stage: "Export worker stopped",
            finished_at: now,
            updated_at: now,
            error: "The export worker stopped or reached its time limit. Retry the export; no incomplete file is available for download.",
        })
        .await?;
    if updated == 0 {
        return Ok(());
    }

    let cleared: laravel::Result<()> = async {
        for file in [format!("{FOLDER}/{id}.sql"), format!("{FOLDER}/.{id}.partial")] {
            disk()?.delete(&file).await?;
        }
        TenantDatabaseBackup::unscoped()
            .filter(TenantDatabaseBackup::uuid.eq(id.to_owned()))
            .delete()
            .await?;

        Ok(())
    }
    .await;
    if let Some((tenant,)) = tenant {
        cache_lock::release(&format!("tenant-data-operation:{tenant}"), id).await?;
    }

    cleared
}
