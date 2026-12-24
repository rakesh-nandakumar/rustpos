//! Methods of a model, which a scenario calls through Laravel's container:
//!
//! ```json
//! { "call": "Illuminate\\Container\\Container@call",
//!   "args": [[{ "$model": "App\\Models\\User", "where": { "id": 1 } }, "hasPermissionTo"], { "permission": "pos.access" }] }
//! ```

use laravel::model::Model;
use serde::de::DeserializeOwned;
use serde_json::{Value, json as value};

use super::{approvals, data_purge, json};
use crate::args::Args;
use app::models::User;
use app::models::central::TenantDataPurge;
use app::tenancy::Scoped;

pub async fn call(args: &Args) -> Option<laravel::Result<Value>> {
    let target = args.get(0, "callback");
    if target == "rescue" {
        return approvals::rescue(args.get(1, "parameters")).await;
    }
    let method = target[1].as_str()?;
    let parameters = Parameters(args.get(1, "parameters"));

    if let Some(class) = target[0]["$new"].as_str() {
        return super::deals::built(class, &target[0]["args"], method, args.get(1, "parameters")).await;
    }

    match target[0]["$model"].as_str()? {
        User::PHP_CLASS => match find(&target[0]).await {
            Ok(user) => call_user(user, method, parameters).await,
            Err(error) => Some(Err(error)),
        },
        TenantDataPurge::PHP_CLASS => Some(data_purge::model(&target[0]["key"], method).await),
        _ => super::customer_models::call(&target[0], method, args.get(1, "parameters")).await,
    }
}

/// Named arguments.
struct Parameters<'a>(&'a Value);

impl Parameters<'_> {
    fn to<T: DeserializeOwned>(&self, name: &str) -> T {
        let value = self.0.get(name).unwrap_or(&Value::Null);

        serde_json::from_value(value.clone()).unwrap_or_else(|error| panic!("`{name}` = {value}: {error}"))
    }
}

async fn find<M: Scoped + Model<Key = u64>>(target: &Value) -> laravel::Result<M> {
    let key = target["key"].as_u64().expect("a model has a number for a key");

    M::unscoped().filter(M::META.key.eq(key)).first_or_fail().await
}

async fn call_user(mut user: User, method: &str, with: Parameters<'_>) -> Option<laravel::Result<Value>> {
    match method {
        "cachedPermissionNames" => json(user.cached_permission_names().await.map(|names| names.to_vec())),
        "computeEffectivePermissionNames" => json(user.compute_effective_permission_names().await),
        "permissionOverrideLists" => json(user.permission_override_lists().await),
        "inheritedPermissionNames" => json(user.inherited_permission_names().await),
        "permissionSources" => json(user.permission_sources().await.map(|sources| {
            let roles: serde_json::Map<_, _> = sources
                .roles
                .into_iter()
                .map(|(name, roles)| (name, roles.into()))
                .collect();

            value!({
                "roles": roles,
                "allow": sources.allow,
                "deny": sources.deny,
                "inherited": sources.inherited,
                "effective": sources.effective,
            })
        })),
        "hasPermissionTo" => json(user.has_permission_to(&with.to::<String>("permission")).await),
        "hasAnyPermission" => {
            let names: Vec<String> = with.to("permissions");
            let names: Vec<&str> = names.iter().map(String::as_str).collect();
            json(user.has_any_permission(&names).await)
        }
        "flushPermissionCache" => json(user.flush_permission_cache().await),
        "isFullAdmin" => json(user.is_full_admin().await),
        "hasAllBranchAccess" => json(user.has_all_branch_access().await),
        "isActive" => json(Ok(user.is_active())),
        "isSuspended" => json(Ok(user.is_suspended())),
        "isLocked" => json(Ok(user.is_locked())),
        "initials" => json(Ok(user.initials())),
        "getAppAuthenticationSecret" => json(user.get_app_authentication_secret()),
        "saveAppAuthenticationSecret" => {
            let secret: Option<String> = with.to("secret");
            json(user.save_app_authentication_secret(secret.as_deref()).await)
        }
        "getAppAuthenticationHolderName" => json(Ok(user.get_app_authentication_holder_name())),
        "getAppAuthenticationRecoveryCodes" => json(user.get_app_authentication_recovery_codes()),
        "saveAppAuthenticationRecoveryCodes" => {
            let codes: Option<Vec<String>> = with.to("codes");
            json(user.save_app_authentication_recovery_codes(codes.as_deref()).await)
        }
        "hasEmailAuthentication" => json(Ok(user.has_email_authentication())),
        "toggleEmailAuthentication" => json(user.toggle_email_authentication(with.to("condition")).await),
        "canUseQuickLogin" => json(Ok(user.can_use_quick_login())),
        _ => None,
    }
}
