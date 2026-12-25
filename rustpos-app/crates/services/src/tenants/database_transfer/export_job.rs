//! `App\Jobs\ExportTenantDatabase`: one export, on the `database-transfers` queue.

use laravel::queue::{Queueable, job};

use super::tenant_database_export_service;

#[derive(Queueable)]
pub struct ExportTenantDatabase {
    pub export_id: String,
}

#[job(queue = "database-transfers", tries = 1, timeout = 1.hours())]
impl ExportTenantDatabase {
    async fn handle(self) -> laravel::Result<()> {
        tenant_database_export_service::run(&self.export_id).await
    }

    async fn failed(self, _error: &laravel::Error) -> laravel::Result<()> {
        tenant_database_export_service::failed(&self.export_id).await
    }
}
