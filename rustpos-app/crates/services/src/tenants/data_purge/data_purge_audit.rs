//! `App\Services\Tenancy\DataPurge\DataPurgeAudit`: writes what an operator did into the tenant's audit log. An operator isn't
//! one of the tenant's users, so the entry holds their email instead.

use std::sync::Arc;

use serde_json::{Map, Value};

use crate::audit_log;
use crate::models::central::{CentralAdmin, Tenant};
use crate::tenancy::context;

/// `admin` is `None` when the platform itself did it.
pub async fn record(
    tenant: &Tenant,
    admin: Option<&CentralAdmin>,
    action: &str,
    description: &str,
    mut details: Map<String, Value>,
) -> laravel::Result<()> {
    let operator = admin.map_or("system", |admin| &admin.email);
    details.insert("central_admin".to_owned(), operator.into());

    context::current()
        .run_for_tenant(
            Arc::new(tenant.clone()),
            audit_log::record_with(action, tenant, Value::Object(details), None, Some(description)),
        )
        .await?;

    Ok(())
}
