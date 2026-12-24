//! Setting up a business, and seeding its stock for a demo.

use app::models::central::Tenant;
use app::services::tenants::tenant_provisioner::{self as provisioner, AdminAccount};
use app::services::tenants::{stock_seeder_service, system_roles};
use app::tenancy::Scoped;
use serde_json::{Value, json};

use super::json;
use crate::args::{self, Args};

pub async fn provisioner(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "provision" => Some(provision(args).await),
        "grantEntitlements" => json(
            async {
                let names: Option<Vec<String>> = args.to(1, "permissionNames");

                provisioner::grant_entitlements(&tenant(args).await?, names.as_deref()).await
            }
            .await,
        ),
        _ => None,
    }
}

async fn provision(args: &Args) -> laravel::Result<Value> {
    let admin: AdminAccount = args.to(1, "admin");
    let names: Option<Vec<String>> = args.to(2, "entitlementPermissionNames");
    let done = provisioner::provision(&tenant(args).await?, &admin, names.as_deref()).await?;

    Ok(json!({
        "tenant": args::model(&done.tenant),
        "owner": args::model(&done.owner),
        "password": done.password,
    }))
}

async fn tenant(args: &Args) -> laravel::Result<Tenant> {
    let id = args.get(0, "tenant")["key"]
        .as_u64()
        .expect("the scenario names a tenant");

    Tenant::unscoped().find_or_fail(id).await
}

pub async fn stock(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "seedPricedBatches" => json(
            stock_seeder_service::seed_priced_batches(args.to::<Option<i64>>(0, "unitsPerProduct").unwrap_or(100))
                .await,
        ),
        _ => None,
    }
}

/// `Database\Seeders\PermissionsAndRolesSeeder`.
pub async fn roles(method: &str) -> Option<laravel::Result<Value>> {
    match method {
        "seedSystemRoles" => json(system_roles::seed().await),
        _ => None,
    }
}
