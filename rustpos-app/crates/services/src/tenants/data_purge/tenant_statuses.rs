//! `App\Services\Tenancy\DataPurge\TenantStatuses`: one tenant's statuses, read without a current tenant. The purge runs from
//! Master Control, which has none.

use laravel::db::{Builder, col};
use serde::Serialize;

use crate::support::shared;

/// A choice of a filter: a status, or a branch.
#[derive(Clone, Debug, Serialize)]
pub struct Choice {
    pub id: u64,
    pub name: String,
}

pub async fn ids(tenant_id: u64, context: &str, codes: &[&str]) -> laravel::Result<Vec<u64>> {
    of(tenant_id, context)
        .filter(col("code").is_in(codes))
        .pluck("id")
        .await
}

pub async fn id(tenant_id: u64, context: &str, code: &str) -> laravel::Result<Option<u64>> {
    Ok(ids(tenant_id, context, &[code]).await?.first().copied())
}

pub async fn options(tenant_id: u64, context: &str) -> laravel::Result<Vec<Choice>> {
    let rows: Vec<(u64, String)> = of(tenant_id, context)
        .select(["id", "name"])
        .order_by("sort_order")
        .order_by("id")
        .get()
        .await?;

    Ok(rows.into_iter().map(|(id, name)| Choice { id, name }).collect())
}

/// The tenant's statuses of one context.
pub(super) fn of(tenant_id: u64, context: &str) -> Builder {
    shared::table("statuses")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("context").eq(context))
}
