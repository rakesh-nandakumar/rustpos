//! `App\Services\Tenancy\TenantProvisioner`: gives a new business its own rows (system roles,
//! lookups, the protected catalogue categories, a main branch), grants its entitlement ceiling, and
//! creates the owner's account.
//!
//! The permissions, the menu and the geography are shared by every business and already there.
//! Document sequences start by themselves with the first document.

use std::sync::Arc;

use laravel::hash;
use laravel::model::{create, update};
use serde::{Deserialize, Serialize};

use super::pivot::Pivot;
use super::{invoice_reversal_reason_seeder, lookup_seeder, system_category_seeder, system_roles};
use crate::models::central::Tenant;
use crate::models::{Branch, Permission, Role, User};
use crate::support::{clock, shared};
use crate::tenancy::{Scoped, context};

/// What an owner signs in with the first time, unless the operator chose something else. It can be
/// a word that is easy to pass on, because the first sign-in makes them change it.
pub const INITIAL_PASSWORD: &str = "password";

const ENTITLEMENTS: Pivot = Pivot {
    table: "tenant_permissions",
    owner: "tenant_id",
    related: "permission_id",
    timestamps: true,
};

const USER_ROLES: Pivot = Pivot {
    table: "user_roles",
    owner: "user_id",
    related: "role_id",
    timestamps: true,
};

/// The owner's account to create.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct AdminAccount {
    pub name: String,
    pub email: String,
    pub password: Option<String>,
}

#[derive(Clone, Debug)]
pub struct Provisioned {
    pub tenant: Tenant,
    pub owner: User,
    /// In plain text, to show the operator once.
    pub password: String,
}

/// Sets the business up, in one transaction. Without `entitlement_permission_names`, every
/// permission is granted.
pub async fn provision(
    tenant: &Tenant,
    admin: &AdminAccount,
    entitlement_permission_names: Option<&[String]>,
) -> laravel::Result<Provisioned> {
    let password = admin.password.as_deref().unwrap_or(INITIAL_PASSWORD);

    let owner = shared::transaction(async |_| {
        grant_entitlements(tenant, entitlement_permission_names).await?;

        context::current()
            .run_for_tenant(Arc::new(tenant.clone()), async {
                system_roles::seed().await?;
                lookup_seeder::run().await?;
                invoice_reversal_reason_seeder::run().await?;
                system_category_seeder::run().await?;
                create!(Branch {
                    name: "Main Branch",
                    is_active: true,
                })
                .await?;

                create_admin(&admin.name, &admin.email, password).await
            })
            .await
    })
    .await?;

    Ok(Provisioned {
        tenant: tenant.clone(),
        owner,
        password: password.to_owned(),
    })
}

/// Sets what the business may use at most. `None` grants every permission. A name that no
/// permission has is left out.
pub async fn grant_entitlements(tenant: &Tenant, permission_names: Option<&[String]>) -> laravel::Result<()> {
    let mut permissions = Permission::scoped().await?;
    if let Some(names) = permission_names {
        permissions = permissions.filter(Permission::name.is_in(names.to_vec()));
    }
    let ids = permissions.pluck(Permission::id).await?;

    ENTITLEMENTS.sync(tenant.id, &ids).await?;
    tenant.flush_entitlement_cache().await
}

async fn create_admin(name: &str, email: &str, password: &str) -> laravel::Result<User> {
    let mut admin = create!(User {
        name: name,
        email: email,
        password: hash::make(password).await?,
        status: User::STATUS_ACTIVE,
        email_verified_at: clock::now(),
        must_change_password: true,
    })
    .await?;

    let role = Role::scoped()
        .await?
        .filter(Role::is_full_admin.eq(true))
        .filter(Role::is_active.eq(true))
        .first_or_fail()
        .await?;

    update!(admin { role_id: role.id }).await?;
    USER_ROLES.sync(admin.id, &[role.id]).await?;
    admin.flush_permission_cache().await?;

    Ok(admin)
}
