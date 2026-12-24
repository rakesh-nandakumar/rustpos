//! The current tenant, branch and user, and the tenant itself.

use app::models::central::Tenant;
use app::tenancy::{Scoped, context};
use laravel::model::create;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

pub async fn current_context(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let context = context::current();

    match method {
        // PHP reads the workspace from the request; in Rust, a middleware sets it.
        "forgetTenant" => {
            context.set_requested_tenant(args.session("requested").as_str().map(str::to_owned));
            context.forget_tenant();
            json(Ok(()))
        }
        "setTenant" => {
            context.set_tenant_id(args.to(0, "tenant"));
            json(Ok(()))
        }
        "tenantId" => json(Ok(context.tenant_id())),
        "hasTenant" => json(Ok(context.has_tenant())),
        "brandingTenant" => Some(
            context
                .branding_tenant()
                .await
                .map(|tenant| tenant.as_deref().map_or(Value::Null, args::model)),
        ),
        "currencyCode" => json(context.currency_code().await),
        "currencySymbol" => json(context.currency_symbol().await),
        "timezone" => json(context.timezone().await),
        "localeTag" => json(context.locale_tag().await),
        "isTaEnabled" => json(context.is_ta_enabled().await),
        "isTaQuarantined" => json(context.is_ta_quarantined().await),
        "isTaUser" => json(context.is_ta_user().await),
        "taPercentage" => json(context.ta_percentage().await),
        "taSettings" => json(context.ta_settings().await),
        "applyTa" => json(context.apply_ta(args.float(0, "amount")).await),
        "resolveFromRequest" => {
            let request = &args.get(0, "request")["args"];

            json(
                context
                    .resolve_from_request(
                        request[5]["HTTP_X_BRANCH_ID"].as_str(),
                        request[0]["branch_id"].as_str(),
                    )
                    .await,
            )
        }
        "branchId" => json(context.branch_id().await),
        "hasExplicitBranch" => json(Ok(context.has_explicit_branch())),
        "branches" => Some(context.branches().await.map(|branches| args::models(&branches))),
        "hasMultipleBranches" => json(context.has_multiple_branches().await),
        "soleBranchId" => json(context.sole_branch_id().await),
        "accessibleBranchIds" => json(context.accessible_branch_ids().await),
        "hasUnrestrictedBranchAccess" => json(context.has_unrestricted_branch_access().await),
        "canAccessBranch" => json(context.can_access_branch(args.to(0, "branchId")).await),
        "accessibleTillIds" => json(context.accessible_till_ids().await),
        "tillsForBranch" => Some(
            context
                .tills_for_branch(args.to(0, "branchId"))
                .await
                .map(|tills| args::models(&tills)),
        ),
        _ => None,
    }
}

pub async fn tenant(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "create" => {
            let row = args.get(0, "attributes");
            let text = |name: &str| row[name].as_str().unwrap_or_default().to_owned();

            let tenant = create!(Tenant {
                name: text("name"),
                slug: text("slug"),
                status: text("status"),
            })
            .await;

            return Some(tenant.map(|tenant| args::model(&tenant)));
        }
        "entitlementCacheKey" => return json(Ok(Tenant::entitlement_cache_key(args.to(0, "tenantId")))),
        "settingsCacheKey" => return json(Ok(Tenant::settings_cache_key(args.to(0, "tenantId")))),
        "entitledPermissionNamesFor" => {
            return json(Tenant::entitled_permission_names_for(args.to(0, "tenantId")).await);
        }
        _ => {}
    }

    // The scenario's setup gave PHP's container this tenant.
    let tenant = match context::current().tenant().await {
        Ok(tenant) => tenant.expect("the scenario has a tenant"),
        Err(error) => return Some(Err(error)),
    };
    match method {
        "setting" => json(tenant.setting(&args.text(0, "key")).await),
        "isActive" => json(Ok(tenant.is_active())),
        "isSuspended" => json(Ok(tenant.is_suspended())),
        "entitledPermissionNames" => json(tenant.entitled_permission_names().await),
        "hasEntitlement" => json(tenant.has_entitlement(&args.text(0, "permission")).await),
        "flushEntitlementCache" => json(tenant.flush_entitlement_cache().await),
        "quarantineTa" => json(Tenant::clone(&tenant).quarantine_ta().await),
        "releaseTaQuarantine" => json(
            async {
                let mut tenant = Tenant::unscoped().find_or_fail(tenant.id).await?;

                tenant.release_ta_quarantine().await
            }
            .await,
        ),
        "url" => json(Ok(tenant.url(args.get(0, "path").as_str().unwrap_or("/app")))),
        _ => None,
    }
}

/// PHP's runner only has path routing, so the subdomain half of `Tenant::url()` is checked here.
#[laravel::test]
async fn tenant_url_on_a_subdomain() -> laravel::Result<()> {
    let server = std::env::var("PARITY_SERVER").unwrap_or_else(|_| "mysql://root@127.0.0.1:3307".into());
    for (root, expected) in [
        ("http://localhost", "http://vellix.pos.test/app"),
        ("https://localhost", "https://vellix.pos.test/app"),
        ("http://localhost:8000", "http://vellix.pos.test:8000/app"),
    ] {
        let app = app::configure()
            .for_testing(env!("CARGO_MANIFEST_DIR"))
            .with_env("APP_URL", root)
            .with_env("TENANCY_ROUTING", "subdomain")
            .with_env("TENANCY_APP_DOMAIN", "pos.test")
            .with_env("SHARED_DATABASE_URL", format!("{server}/vellix_point_parity"))
            .create();

        app.scope(async || {
            let tenant = Tenant::unscoped()
                .filter(Tenant::slug.eq("vellix"))
                .first_or_fail()
                .await?;
            assert_eq!(tenant.url("/app"), expected);

            Ok::<_, laravel::Error>(())
        })
        .await?;
    }

    Ok(())
}
