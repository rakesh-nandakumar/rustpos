//! Who may open what: the panel's middleware, permissions, tenants and signed snapshots.

use laravel::db;
use laravel::testing::prelude::*;
use serde_json::json;

use app::support::shared;

use crate::browser::{Page, admin, get, on_demo_data, other_tenant, user};

async fn run(sql: &str) -> laravel::Result<()> {
    shared::connection()?
        .query(db::AssertSqlSafe(sql.to_owned()))
        .update()
        .await?;

    Ok(())
}

#[laravel::test]
async fn a_guest_signs_in_first() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let page = app.get("/vellix/app/departments").await;
        page.assert_redirect_to("/vellix/app/login")
            .assert_session_present("url.intended");
        app.post("/vellix/app/_screen")
            .json(&json!({}))
            .await
            .assert_status(401);
        app.get("/admin").await.assert_redirect_to("/admin/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_unknown_workspace_is_not_found() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let response = app.get("/nobody/app").header("accept", "application/json").await;
        response
            .assert_not_found()
            .assert_json_path("message", "Unknown workspace.");
        get(app, &admin().await?, "/vellix/app/nothing")
            .await
            .assert_not_found();

        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_inactive_workspace_is_closed() -> laravel::Result<()> {
    on_demo_data(async |app| {
        run("UPDATE tenants SET status = 'suspended' WHERE slug = 'vellix'").await?;
        let response = app.get("/vellix/app").header("accept", "application/json").await;
        response.assert_forbidden().assert_json_path(
            "message",
            "This workspace is currently unavailable. Please contact support.",
        );

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_workspace_in_a_transfer_is_down() -> laravel::Result<()> {
    on_demo_data(async |app| {
        run("INSERT INTO cache (`key`, value, expiration) \
             SELECT CONCAT('laravel-cache-tenant-database-maintenance:', id), 'b:1;', 2000000000 \
             FROM tenants WHERE slug = 'vellix'")
        .await?;
        let response = app.get("/vellix/app").header("accept", "application/json").await;
        response.assert_status(503).assert_json_path(
            "message",
            "This workspace is undergoing a database transfer. Please try again shortly.",
        );

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_session_of_another_workspace_ends() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let response = get(app, &admin().await?, "/other/app/departments").await;
        response.assert_redirect_to("/other/app/login").assert_guest();

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_suspended_user_is_signed_out() -> laravel::Result<()> {
    on_demo_data(async |app| {
        run("UPDATE users SET status = 'suspended' WHERE email = 'admin@vellix.com'").await?;
        let response = get(app, &admin().await?, "/vellix/app").await;
        response.assert_redirect_to("/vellix/app/login").assert_guest();

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_deleted_user_is_a_guest() -> laravel::Result<()> {
    on_demo_data(async |app| {
        run("UPDATE users SET deleted_at = NOW() WHERE email = 'admin@vellix.com'").await?;
        get(app, &admin().await?, "/vellix/app")
            .await
            .assert_redirect_to("/vellix/app/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn who_cannot_see_the_dashboard_lands_on_the_pos() -> laravel::Result<()> {
    on_demo_data(async |app| {
        run("DELETE FROM user_roles WHERE user_id = (SELECT id FROM users WHERE email = 'nimal.perera@vellix.lk')")
            .await?;
        let cashier = user("nimal.perera@vellix.lk").await?;
        get(app, &cashier, "/vellix/app")
            .await
            .assert_redirect_to("/vellix/app/pos");
        get(app, &cashier, "/vellix/app/departments").await.assert_forbidden();

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_branch_comes_from_the_address_or_the_session() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let admin = admin().await?;
        let response = get(app, &admin, "/vellix/app?branch_id=2").await;
        response.assert_ok().assert_session_has("selected_branch_id", 2);
        let response = get(app, &admin, "/vellix/app?branch_id=999").await;
        response.assert_ok().assert_session_missing("selected_branch_id");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_changed_snapshot_is_refused() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let admin = admin().await?;
        let mut page = Page::open(app, &admin, "/vellix/app").await;
        page.call("$refresh", json!([])).await;

        let snapshot = page.screen["snapshot"]
            .as_str()
            .expect("a text")
            .replace("pages.dashboard", "departments.index");
        page.screen["snapshot"] = snapshot.into();
        let response = page.post(json!({}), json!([])).await;
        response
            .assert_status(419)
            .assert_json_path("message", "This page has expired.");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_snapshot_belongs_to_its_workspace() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let admin = admin().await?;
        let page = Page::open(app, &admin, "/vellix/app").await;
        let message = json!({ "snapshot": page.screen["snapshot"], "checksum": page.screen["checksum"] });
        let theirs = user("user@other.test").await?;
        let response = app.post("/other/app/_screen").acting_as(&theirs).json(&message).await;
        response.assert_status(419);

        Ok(())
    })
    .await
}
