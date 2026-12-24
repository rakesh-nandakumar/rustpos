//! Support sign-ins: `TenantResource::startImpersonation()` in Master Control, and the tenant's side
//! of it, `App\Http\Controllers\ImpersonationController::consume()`.
//!
//! An operator can't be given a tenant user's session directly. They get a link with a random token
//! instead, which works once, within two minutes, and only in the business that it was made for.

use std::sync::Arc;
use std::time::Duration;

use laravel::{cache, str};
use serde::{Deserialize, Serialize};
use serde_json::json;

use super::administration::operator_email;
use data::models::User;
use data::models::central::Tenant;
use data::services::audit_log;
use data::tenancy::{Scoped, context};

const LIFETIME: Duration = Duration::from_mins(2);

/// What a token stands for.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
pub struct Handoff {
    pub user_id: u64,
    pub tenant_id: u64,
    /// The operator who asked for it.
    pub by_email: Option<String>,
}

fn key(token: &str) -> String {
    format!("impersonate:{token}")
}

/// A user of the business who may be signed in as: one who is still active.
pub async fn active_user(tenant: &Tenant, user_id: u64) -> laravel::Result<Option<User>> {
    context::current()
        .run_for_tenant(Arc::new(tenant.clone()), async {
            User::scoped()
                .await?
                .filter(User::status.eq(User::STATUS_ACTIVE))
                .find(user_id)
                .await
        })
        .await
}

/// Makes the link that signs in as the user, and tells the business's audit trail.
pub async fn start(tenant: &Tenant, user: &User) -> laravel::Result<String> {
    let token = str::random(48);
    let by_email = operator_email();
    let handoff = Handoff {
        user_id: user.id,
        tenant_id: tenant.id,
        by_email: by_email.clone(),
    };
    cache::put(&key(&token), &handoff, LIFETIME).await?;

    context::current()
        .run_for_tenant(
            Arc::new(tenant.clone()),
            audit_log::record(
                "tenant.impersonation_started",
                user,
                json!({ "central_admin": by_email }),
            ),
        )
        .await?;

    Ok(tenant.url(&format!("/impersonate/{token}")))
}

/// What the token stands for, once. A token that comes to another business is used up too.
pub async fn take(token: &str, tenant_id: u64) -> laravel::Result<Option<Handoff>> {
    let handoff: Option<Handoff> = cache::pull(&key(token)).await?;

    Ok(handoff.filter(|handoff| handoff.tenant_id == tenant_id))
}
