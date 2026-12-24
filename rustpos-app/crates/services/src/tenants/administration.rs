//! What a landlord's operator does to a business from Master Control: the helpers of
//! `TenantResource`, and `storage:recalculate-usage`. Whatever happens is written to the business's
//! own audit trail, with the operator's address, who isn't one of its users.

use std::sync::Arc;

use laravel::model::update;
use laravel::numeric::Decimal;
use laravel::{db, hash};
use serde_json::{Map, Value};

use data::models::central::Tenant;
use data::models::{Permission, Role, User};
use data::services::audit_log;
use data::services::storage::tenant_storage;
use data::support::{clock, php_cache, shared};
use data::tenancy::context::Principal;
use data::tenancy::{Scoped, context};

use super::tenant_provisioner;

/// The address of the operator who is signed in: `Auth::guard('central')->user()?->email`.
pub fn operator_email() -> Option<String> {
    match context::current().principal() {
        Some(Principal::Central(admin)) => Some(admin.email.clone()),
        _ => None,
    }
}

/// `TenantResource::audit($tenant, $action, $context)`.
pub async fn audit(tenant: &Tenant, action: &str, mut details: Map<String, Value>) -> laravel::Result<()> {
    details.insert("central_admin".to_owned(), operator_email().into());
    context::current()
        .run_for_tenant(
            Arc::new(tenant.clone()),
            audit_log::record(action, tenant, details.into()),
        )
        .await?;

    Ok(())
}

/// The first active user who holds an active role that may do everything.
pub async fn administrator_of(tenant: &Tenant) -> laravel::Result<Option<User>> {
    context::current()
        .run_for_tenant(Arc::new(tenant.clone()), async {
            let all_powerful = Role::scoped()
                .await?
                .filter(Role::is_full_admin.eq(true))
                .filter(Role::is_active.eq(true))
                .pluck(Role::id)
                .await?;
            let holders: Vec<u64> = shared::table("user_roles")
                .filter(db::col("role_id").is_in(all_powerful))
                .pluck("user_id")
                .await?;

            User::scoped()
                .await?
                .filter(User::status.eq(User::STATUS_ACTIVE))
                .filter(User::id.is_in(holders))
                .first()
                .await
        })
        .await
}

/// Gives the user a password that they must change the next time that they sign in.
pub async fn set_first_password(tenant: &Tenant, user: &mut User, password: &str) -> laravel::Result<()> {
    let hashed = hash::make(password).await?;

    context::current()
        .run_for_tenant(Arc::new(tenant.clone()), async {
            update!(user {
                password: hashed,
                must_change_password: true
            })
            .await?;
            user.flush_permission_cache().await
        })
        .await
}

/// `updateEntitlements($tenant, $permissionNames)`: sets the most that any role of the business can
/// grant. Returns `false`, with nothing changed, when a name isn't a permission.
pub async fn update_entitlements(tenant: &Tenant, permission_names: &[String]) -> laravel::Result<bool> {
    let known = Permission::scoped()
        .await?
        .filter(Permission::name.is_in(permission_names.to_vec()))
        .pluck(Permission::name)
        .await?;
    if permission_names.iter().any(|name| !known.contains(name)) {
        return Ok(false);
    }

    tenant_provisioner::grant_entitlements(tenant, Some(permission_names)).await?;

    // The ceiling caps every user of the business.
    let current = context::current();
    let users = current
        .run_for_tenant(Arc::new(tenant.clone()), async {
            User::scoped().await?.pluck(User::id).await
        })
        .await?;
    for id in users {
        current.forget_access_of(id);
        php_cache::forget(&format!("user:{id}:permissions")).await?;
        php_cache::forget(&format!("user:{id}:full_admin")).await?;
    }

    let details = Map::from_iter([("count".to_owned(), known.len().into())]);
    audit(tenant, "tenant.entitlements_updated", details).await?;

    Ok(true)
}

/// The bytes that all businesses have in the bucket, by the last count.
pub async fn storage_used() -> laravel::Result<u64> {
    let total: Option<Decimal> = Tenant::scoped().await?.sum(Tenant::storage_used_bytes).await?;

    Ok(total
        .and_then(|total| total.to_string().parse().ok())
        .unwrap_or_default())
}

/// `storage:recalculate-usage`: counts what each business has in the bucket. One that can't be
/// counted keeps its last figures and doesn't stop the others.
pub async fn recalculate_storage() -> laravel::Result<()> {
    for mut tenant in Tenant::scoped().await?.get().await? {
        let counted = async {
            let usage = tenant_storage::usage(&tenant).await?;
            update!(tenant {
                storage_used_bytes: usage.bytes,
                storage_files_count: u32::try_from(usage.files)?,
                storage_calculated_at: clock::now(),
            })
            .await
        }
        .await;
        if let Err(error) = counted {
            tracing::warn!(tenant = tenant.id, %error, "couldn't recalculate the storage usage");
        }
    }

    Ok(())
}
