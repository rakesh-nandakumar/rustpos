use laravel::console::{Console, command};

use crate::services::tenants::data_purge::backup_pruning;

/// Delete data-purge backups that passed their retention date, and backup files no purge points to
#[command("tenant-data:prune-backups")]
async fn prune_tenant_data_backups(console: &mut Console) -> laravel::Result<()> {
    console.info(format!(
        "Pruned {} expired backup(s).",
        backup_pruning::prune_expired().await?
    ));

    let orphans = backup_pruning::prune_orphans().await?;
    if orphans > 0 {
        console.info(format!("Removed {orphans} orphaned backup file(s)."));
    }

    Ok(())
}
