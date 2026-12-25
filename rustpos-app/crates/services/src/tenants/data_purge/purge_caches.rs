//! `App\Services\Tenancy\DataPurge\PurgeCaches`: drops the cached results that hold the tenant's rows. Only the order
//! recommendations do, and each app keeps its own.

use crate::ai::order_recommendation_engine;
use crate::support::php_cache;

pub async fn flush(tenant_id: u64) -> laravel::Result<()> {
    php_cache::forget_containing(&format!("ai_recommendations:{tenant_id}:")).await?;

    order_recommendation_engine::forget_tenant(tenant_id).await
}
