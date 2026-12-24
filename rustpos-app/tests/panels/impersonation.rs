//! Support sign-ins: Master Control makes a link, and the business's side takes it once.

use laravel::cache;
use laravel::testing::prelude::*;
use laravel::time::ToSpan;
use serde_json::{Value, json};

use app::models::central::Tenant;
use app::models::{AuditLog, User};
use app::tenancy::Scoped;

use crate::browser::{Page, get, in_row, on_demo_data, other_tenant, user};
use crate::central_login::operator;

async fn vellix() -> laravel::Result<Tenant> {
    Tenant::unscoped()
        .filter(Tenant::slug.eq("vellix"))
        .first_or_fail()
        .await
}

/// The address in the notification of "Impersonation link ready".
fn link(notification: &Value) -> String {
    let mut found = None;
    let mut search = vec![notification];
    while let Some(value) = search.pop() {
        match value {
            Value::String(text) if text.contains("/impersonate/") => found = Some(text.clone()),
            Value::Object(node) => search.extend(node.values()),
            Value::Array(list) => search.extend(list),
            _ => {}
        }
    }
    let url = found.expect("the notification has a link");
    let path = url.find("/vellix/").expect("the link is the business's own");

    url[path..].to_owned()
}

async fn make_link(app: &Application) -> laravel::Result<String> {
    let operator = operator().await?;
    let mut page = Page::open(app, &operator, "/admin/tenants").await;
    page.confirm(in_row("impersonate", vellix().await?.id)).await;
    let told = page.notification();
    assert_eq!(told["title"], "Impersonation link ready");

    Ok(link(told))
}

async fn last_entry() -> laravel::Result<AuditLog> {
    AuditLog::unscoped().order_by(AuditLog::id.desc()).first_or_fail().await
}

#[laravel::test]
async fn a_link_signs_in_once() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let url = make_link(app).await?;
        let token = url.rsplit('/').next().unwrap_or_default();
        assert_eq!(token.len(), 48);
        let started = last_entry().await?;
        assert_eq!(started.action, "tenant.impersonation_started");
        assert_eq!(
            (json!(started.context), started.actor_id),
            (json!({ "central_admin": "admin@vellix.com" }), None)
        );
        let owner = User::unscoped()
            .find_or_fail(started.subject_id.expect("it names the user"))
            .await?;
        let last_login = owner.last_login_at;

        let entered = app.get(&url).await;
        entered
            .assert_redirect_to("/vellix/app")
            .assert_authenticated_as(&owner)
            .assert_session_has("impersonator", json!({ "by_email": "admin@vellix.com" }))
            .assert_session_has("warning", format!("You are now impersonating {}.", owner.name));
        let entry = last_entry().await?;
        assert_eq!(entry.action, "user.impersonated");
        assert_eq!(
            (json!(entry.context), entry.actor_id),
            (json!({ "central_admin": "admin@vellix.com" }), Some(owner.id))
        );
        // Support leaves the user's own last sign-in alone.
        assert_eq!(user(&owner.email).await?.last_login_at, last_login);

        let again = app.get(&url).await;
        again
            .assert_status(403)
            .assert_guest()
            .assert_session_missing("impersonator");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_link_works_only_in_its_business_and_for_two_minutes() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let url = make_link(app).await?;
        let elsewhere = url.replacen("/vellix/", "/other/", 1);
        app.get(&elsewhere).await.assert_status(403).assert_guest();
        // The attempt has used it up.
        app.get(&url).await.assert_status(403).assert_guest();

        let url = make_link(app).await?;
        app.travel(121.seconds());
        app.get(&url).await.assert_status(403).assert_guest();

        app.get("/vellix/impersonate/unknown").await.assert_status(403);
        app.get("/vellix/impersonate/not-a-token").await.assert_status(404);
        app.get("/nowhere/impersonate/unknown").await.assert_status(404);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn only_an_operator_makes_a_link() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let vellix = vellix().await?;
        let operator = operator().await?;
        let owner = user("admin@vellix.com").await?;
        let entries = AuditLog::unscoped().count().await?;

        // The page of an operator, sent by nobody and by the business's own administrator.
        let page = Page::open(app, &operator, "/admin/tenants").await;
        let message = json!({
            "snapshot": page.screen["snapshot"], "checksum": page.screen["checksum"], "updates": {},
            "calls": [
                { "method": "mountAction", "arguments": in_row("impersonate", vellix.id) },
                { "method": "callMountedAction", "arguments": [] },
            ],
        });
        let send = || {
            app.post("/admin/_screen")
                .header("accept", "application/json")
                .json(&message)
        };
        send().await.assert_status(401);
        send().acting_as(&owner).await.assert_status(401);
        // Master Control's screen isn't one of the business's.
        let there = app
            .post("/vellix/app/_screen")
            .header("accept", "application/json")
            .acting_as(&owner)
            .json(&message)
            .await;
        assert_ne!(there.status(), 200);

        // PHP's own route for it answers 404 with the business in the path.
        let direct = format!("/tenants/{}/impersonate", vellix.id);
        app.post(&direct).await.assert_status(404);
        app.post(&direct).acting_as(&owner).await.assert_status(404);
        assert_eq!(AuditLog::unscoped().count().await?, entries);

        // An operator who was switched off is out as well.
        let mut off = operator.clone();
        laravel::model::update!(off { is_active: false }).await?;
        get(app, &operator, "/admin/tenants").await.assert_status(403);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_business_without_an_active_administrator_has_no_link() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let operator = operator().await?;
        let other = Tenant::unscoped()
            .filter(Tenant::slug.eq("other"))
            .first_or_fail()
            .await?;
        let mut page = Page::open(app, &operator, "/admin/tenants").await;
        page.confirm(in_row("impersonate", other.id)).await;
        let told = page.notification();
        assert_eq!(told["title"], "This tenant has no active administrator to impersonate.");
        assert_eq!(told["status"], "danger");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn ending_it_clears_the_session() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let owner = user("admin@vellix.com").await?;
        app.post("/vellix/impersonate/stop")
            .await
            .assert_redirect_to("/vellix/app/login");

        let impersonator = json!({ "impersonator": { "by_email": "admin@vellix.com" }, "kept": 1 });
        let shown = app
            .get("/vellix/app")
            .acting_as(&owner)
            .with_session(impersonator.clone())
            .await;
        let html = shown.text();
        assert!(html.contains("End impersonation") && html.contains("impersonating on behalf of admin@vellix.com"));

        let ended = app
            .post("/vellix/impersonate/stop")
            .acting_as(&owner)
            .with_session(impersonator)
            .await;
        ended
            .assert_redirect_to("/vellix/app/login")
            .assert_guest()
            .assert_session_missing("impersonator")
            .assert_session_missing("kept")
            .assert_session_has("success", "Impersonation ended.");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_token_names_a_user_of_that_business() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let stranger = user("user@other.test").await?;
        let handoff = json!({ "user_id": stranger.id, "tenant_id": vellix().await?.id, "by_email": null });
        cache::put("impersonate:abc", &handoff, std::time::Duration::from_mins(1)).await?;
        app.get("/vellix/impersonate/abc")
            .await
            .assert_status(404)
            .assert_guest();

        Ok(())
    })
    .await
}
