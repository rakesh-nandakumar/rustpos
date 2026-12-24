//! `App\Filament\Central\Resources\TenantResource`: the list of businesses, a new one, its
//! settings and its entitlements.

use laravel::db::{self, col};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use app::models::User;
use app::models::central::{Tenant, TenantSetting};
use app::support::shared;
use app::tenancy::Scoped;

use crate::browser::{Page, get, in_row, on_demo_data, other_tenant, user};
use crate::central_login::operator;

async fn tenant(slug: &str) -> laravel::Result<Tenant> {
    Tenant::unscoped().filter(Tenant::slug.eq(slug)).first_or_fail().await
}

async fn settings(tenant: &Tenant) -> laravel::Result<TenantSetting> {
    TenantSetting::unscoped()
        .filter(TenantSetting::tenant_id.eq(tenant.id))
        .first_or_fail()
        .await
}

/// The business's newest audit entry: its action, its context, and who did it.
async fn last_audit(tenant: &Tenant) -> laravel::Result<(String, Value, Option<u64>)> {
    let entry = app::models::AuditLog::unscoped()
        .filter(app::models::AuditLog::tenant_id.eq(tenant.id))
        .order_by(app::models::AuditLog::id.desc())
        .first_or_fail()
        .await?;

    Ok((entry.action.clone(), json!(entry.context), entry.actor_id))
}

/// Every node of a view whose `type` is that.
fn nodes<'a>(view: &'a Value, kind: &str, found: &mut Vec<&'a Value>) {
    match view {
        Value::Object(node) => {
            if node.get("type").is_some_and(|own| own == kind) {
                found.push(view);
            }
            node.values().for_each(|value| nodes(value, kind, found));
        }
        Value::Array(list) => list.iter().for_each(|value| nodes(value, kind, found)),
        _ => {}
    }
}

fn node<'a>(view: &'a Value, kind: &str, key: &str) -> &'a Value {
    let mut found = Vec::new();
    nodes(view, kind, &mut found);

    found
        .into_iter()
        .find(|node| node["key"] == key || node["name"] == key)
        .unwrap_or_else(|| panic!("no {kind} [{key}]"))
}

/// The arguments of `mountAction` for a button inside the page's form.
fn in_form(page: &Page<'_>, name: &str) -> Value {
    fn find<'a>(view: &'a Value, name: &str) -> Option<&'a Value> {
        match view {
            Value::Object(_) if view["name"] == name && !view["context"].is_null() => Some(view),
            Value::Object(node) => node.values().find_map(|value| find(value, name)),
            Value::Array(list) => list.iter().find_map(|value| find(value, name)),
            _ => None,
        }
    }
    let action = find(&page.screen["view"], name).unwrap_or_else(|| panic!("no button [{name}]"));

    json!([name, action["arguments"], action["context"]])
}

#[laravel::test]
async fn the_list_shows_every_business() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let operator = operator().await?;
        let other = tenant("other").await?;
        shared::table("tenants")
            .filter(col("id").eq(other.id))
            .update(db::values! { storage_used_bytes: 1_572_864, storage_files_count: 3 })
            .await?;

        let mut page = Page::open(app, &operator, "/admin/tenants").await;
        let view = &page.screen["view"];
        assert_eq!(view["heading"], "Tenants");
        assert_eq!(
            view["subheading"],
            "1.5 MB of file storage used across all tenants (no platform quota set)."
        );
        let table = view["content"][0]["table"].clone();
        let texts: Vec<Vec<&Value>> = table["rows"]
            .as_array()
            .expect("the table has rows")
            .iter()
            .map(|row| {
                let cells = row["cells"].as_array().expect("a row has cells");
                cells.iter().map(|cell| &cell["items"][0]["text"]).collect()
            })
            .collect();
        let row = texts
            .iter()
            .find(|row| row[1] == "other")
            .expect("the business is listed");
        assert_eq!(
            (row[0], row[4], row[5]),
            (&json!("Other"), &json!("active"), &json!("1"))
        );
        assert_eq!((row[6], row[7]), (&json!("1.5 MB"), &json!("3")));

        let total = table["columns"]
            .as_array()
            .and_then(|columns| columns.iter().position(|column| column["name"] == "storage_used_bytes"))
            .expect("the column shows");
        assert_eq!(
            table["summaries"]["all"][total],
            json!([{ "label": "Total", "text": "1.5 MB" }])
        );
        assert!(table["summaries"]["page"].is_null());

        page.send(
            json!({ "tableDeferredFilters.search.value": "oth" }),
            json!([{ "method": "applyTableFilters", "arguments": [] }]),
        )
        .await;
        assert_eq!(page.screen["view"]["content"][0]["table"]["pagination"]["total"], 1);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_business_is_created_with_its_owner() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let mut page = Page::open(app, &operator, "/admin/tenants/create").await;
        assert_eq!(page.screen["view"]["heading"], "Create Tenant");
        assert_eq!(page.screen["view"]["formActions"][0]["label"], "Create & Provision");

        let bad = json!({ "data.name": "New Shop", "data.slug": "admin", "data.admin_email": "nobody" });
        page.send(bad, json!([{ "method": "create", "arguments": [] }])).await;
        assert_eq!(
            page.screen["errors"],
            json!({
                "data.slug": ["The selected workspace Slug is invalid."],
                "data.admin_name": ["The owner Name field is required."],
                "data.admin_email": ["The owner Email field must be a valid email address."],
            })
        );
        page.send(
            json!({ "data.slug": "Vellix" }),
            json!([{ "method": "create", "arguments": [] }]),
        )
        .await;
        assert_eq!(
            page.screen["errors"]["data.slug"],
            json!(["The workspace Slug has already been taken."])
        );

        let good = json!({
            "data.slug": "New-Shop", "data.admin_name": "New Shop Admin", "data.admin_email": "admin@new-shop.com",
        });
        page.send(good, json!([{ "method": "create", "arguments": [] }])).await;
        assert_eq!(page.screen["errors"], json!({}));
        assert_eq!(page.screen["effects"]["redirect"], "/admin/tenants");
        let told = page.notification();
        assert_eq!(told["title"], "Tenant provisioned");
        assert_eq!(
            told["body"],
            "Administrator New Shop Admin (admin@new-shop.com) — temporary password: password"
        );

        let made = tenant("new-shop").await?;
        assert_eq!((made.name.as_str(), made.status.as_str()), ("New Shop", "active"));
        assert!(!made.is_ta_enabled && made.ta_percentage.is_none());
        let owner = user("admin@new-shop.com").await?;
        assert_eq!((owner.tenant_id, owner.must_change_password), (made.id, true));
        assert!(laravel::hash::check("password", owner.password.as_str()).await);
        let (action, context, actor) = last_audit(&made).await?;
        assert_eq!((action.as_str(), actor), ("tenant.provisioned", None));
        assert_eq!(
            context,
            json!({ "admin_email": "admin@new-shop.com", "central_admin": "admin@vellix.com" })
        );

        app.get("/new-shop/app/login").await.assert_ok();

        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_owner_may_have_an_account_at_another_business() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let mut page = Page::open(app, &operator, "/admin/tenants/create").await;
        // The browser fills the other fields from the name: the script is on the name's input.
        assert_eq!(page.state()["data"]["creation_mode"], "normal");
        let owner = json!({
            "data.name": "Second Shop", "data.slug": "second-shop",
            "data.admin_name": "Vellix", "data.admin_email": "admin@vellix.com" });
        page.send(owner, json!([{ "method": "create", "arguments": [] }])).await;
        assert_eq!(page.screen["errors"], json!({}));
        let made = tenant("second-shop").await?;
        let accounts = User::unscoped()
            .filter(User::email.eq("admin@vellix.com"))
            .get()
            .await?;
        assert!(accounts.len() == 2 && accounts.iter().any(|account| account.tenant_id == made.id));

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_business_is_suspended_and_quarantined() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = tenant("vellix").await?;
        let mut page = Page::open(app, &operator, "/admin/tenants").await;

        for (action, status, title, audited) in [
            ("suspend", "suspended", "suspended.", "tenant.suspended"),
            ("resume", "active", "reactivated.", "tenant.resumed"),
        ] {
            page.confirm(in_row(action, vellix.id)).await;
            assert_eq!(page.notification()["title"], format!("{} {title}", vellix.name));
            assert_eq!(tenant("vellix").await?.status, status);
            let (action, context, actor) = last_audit(&vellix).await?;
            assert_eq!((action.as_str(), actor), (audited, None));
            assert_eq!(context, json!({ "central_admin": "admin@vellix.com" }));
        }
        // It's hidden for a business that trades.
        page.confirm(in_row("resume", vellix.id)).await;
        assert_eq!(page.screen["effects"]["notifications"], json!([]));

        let mut page = Page::open(app, &operator, &format!("/admin/tenants/{}/edit", vellix.id)).await;
        let names = |page: &Page| -> Vec<Value> {
            let actions = page.screen["view"]["headerActions"].as_array().cloned();
            actions
                .unwrap_or_default()
                .iter()
                .map(|action| action["name"].clone())
                .collect()
        };
        assert_eq!(names(&page), ["backToTenants", "impersonate", "quarantineTa", "group"]);
        page.confirm(json!(["quarantineTa"])).await;
        assert_eq!(
            names(&page),
            ["backToTenants", "impersonate", "releaseTaQuarantine", "group"]
        );
        let locked = tenant("vellix").await?;
        assert!(locked.is_ta_quarantined && locked.ta_quarantined_at.is_some());
        let (action, context, _) = last_audit(&vellix).await?;
        assert_eq!(action, "tenant.ta_quarantined");
        assert_eq!(
            context,
            json!({ "source": "master_control", "central_admin": "admin@vellix.com" })
        );
        page.confirm(json!(["releaseTaQuarantine"])).await;
        let released = tenant("vellix").await?;
        assert!(!released.is_ta_quarantined && released.ta_quarantined_at.is_none());

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_owner_gets_a_new_password() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = tenant("vellix").await?;
        let mut page = Page::open(app, &operator, "/admin/tenants").await;
        page.confirm(in_row("viewCredentials", vellix.id)).await;
        let told = page.notification();
        assert_eq!(told["title"], "Owner credentials ready");
        let body = told["body"].as_str().expect("the notification has a text").to_owned();
        let line = |name: &str| -> String {
            let found = body.lines().find_map(|line| line.strip_prefix(name));
            found.unwrap_or_default().to_owned()
        };
        let owner = user(&line("Email: ")).await?;
        assert_eq!(owner.tenant_id, vellix.id);
        assert!(owner.must_change_password);
        assert_eq!(line("Password: ").len(), 14);
        assert!(laravel::hash::check(&line("Password: "), owner.password.as_str()).await);
        assert_eq!(last_audit(&vellix).await?.0, "tenant.owner_credentials_generated");

        let mut page = Page::open(app, &operator, &format!("/admin/tenants/{}/edit", vellix.id)).await;
        page.confirm(json!(["resetAdminPassword"])).await;
        assert_eq!(
            page.notification()["title"],
            format!("Password for {} reset to \"password\".", owner.email)
        );
        let owner = user(&owner.email).await?;
        assert!(laravel::hash::check("password", owner.password.as_str()).await);
        assert_eq!(
            last_audit(&vellix).await?.1,
            json!({ "admin_email": owner.email, "central_admin": "admin@vellix.com" })
        );

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_settings_page_saves_only_its_own_settings() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = tenant("vellix").await?;
        let before = settings(&vellix).await?;
        let url = format!("/admin/tenants/{}/edit", vellix.id);
        let mut page = Page::open(app, &operator, &url).await;
        let view = &page.screen["view"];
        assert_eq!(view["heading"], format!("Edit {}", vellix.name));
        let tabs: Vec<_> = view["subNavigation"]
            .as_array()
            .expect("the pages of the business")
            .iter()
            .map(|item| (&item["label"], &item["icon"], &item["url"], &item["active"]))
            .collect();
        let entitlements = json!(format!("/admin/tenants/{}/entitlements", vellix.id));
        assert_eq!(
            tabs,
            [
                (
                    &json!("Settings"),
                    &json!("heroicon-o-pencil-square"),
                    &json!(url),
                    &json!(true)
                ),
                (
                    &json!("Entitlements"),
                    &json!("heroicon-o-key"),
                    &entitlements,
                    &json!(false)
                ),
            ]
        );
        assert_eq!(page.panel["scripts"], json!(["/js/app/preview-bridge.js"]));
        let content = view["content"].to_string();
        assert!(content.contains("window.previewBridgeConfig") && content.contains("fi-inv-preview"));

        // The preview follows the form, before anything is saved.
        page.send(
            json!({ "data.settings.invoice.vat_enabled": true, "data.settings.invoice.tax_registration_no": "V-77" }),
            json!([]),
        )
        .await;
        let content = page.screen["view"]["content"].to_string();
        assert!(content.contains("Tax Invoice") && content.contains("V-77"));

        let button = in_form(&page, "save_invoice_section");
        page.call("mountAction", button).await;
        assert_eq!(page.notification()["title"], "invoice & tax saved.");
        let saved = settings(&vellix).await?;
        assert!(saved.invoice_vat_enabled);
        assert_eq!(saved.invoice_tax_registration_no.as_deref(), Some("V-77"));
        assert_eq!(saved.invoice_business_name, before.invoice_business_name);
        let (action, context, _) = last_audit(&vellix).await?;
        assert_eq!(action, "tenant.settings_updated");
        assert_eq!(context["central_admin"], "admin@vellix.com");
        assert!(
            context["fields"]
                .as_array()
                .is_some_and(|fields| fields.contains(&json!("tax_registration_no")))
        );

        let updates = json!({
            "data.name": "Renamed", "data.slug": "RENAMED", "data.is_ta_enabled": true,
            "data.settings.locale.timezone": "Asia/Dubai",
        });
        page.send(updates, json!([])).await;
        page.send(
            json!({ "data.ta_daily_thresholds.monday": "2500" }),
            json!([{ "method": "save", "arguments": [] }]),
        )
        .await;
        assert_eq!(page.screen["errors"], json!({}));
        assert_eq!(page.screen["effects"]["redirect"], "/admin/tenants");
        let renamed = tenant("renamed").await?;
        assert_eq!((renamed.id, renamed.name.as_str()), (vellix.id, "Renamed"));
        let thresholds = renamed.ta_daily_thresholds.expect("the thresholds were saved");
        assert_eq!(thresholds["monday"], 2500);
        let saved = settings(&vellix).await?;
        assert_eq!(saved.locale_timezone.as_deref(), Some("Asia/Dubai"));
        assert_eq!(saved.pos_default_layout, before.pos_default_layout);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn features_and_modules_are_saved_apart() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = tenant("vellix").await?;
        let url = format!("/admin/tenants/{}/entitlements", vellix.id);
        let mut page = Page::open(app, &operator, &url).await;
        let view = &page.screen["view"];
        assert_eq!(view["heading"], vellix.name);
        assert_eq!(view["title"], format!("Entitlements — {}", vellix.name));
        assert_eq!(view["subNavigation"][1]["active"], true);
        let picker = node(view, "ViewField", "form.permissions");
        let html = picker["html"].as_str().expect("the picker is drawn");
        assert!(html.contains("value=\"isms_departments.create\"") && html.contains("wire:model=\"data.permissions\""));

        page.send(
            json!({ "data.features.walkin_only": true, "data.features.loyalty": false }),
            json!([]),
        )
        .await;
        let view = &page.screen["view"];
        assert_eq!(node(view, "Toggle", "form.features.credit_sales")["disabled"], true);
        assert_eq!(
            node(view, "Toggle", "form.features.customer_display_numpad")["disabled"],
            true
        );
        let button = in_form(&page, "saveFeatures");
        page.call("mountAction", button).await;
        assert_eq!(page.notification()["title"], "Features saved.");
        let saved = settings(&vellix).await?;
        assert!(saved.pos_walkin_only && !saved.pos_loyalty_enabled);
        let (action, context, _) = last_audit(&vellix).await?;
        assert_eq!(action, "tenant.features_updated");
        assert_eq!(context["changes"]["walkin_only"], json!({ "from": false, "to": true }));

        let ticked = json!(["isms_departments.access", "isms_departments.create"]);
        page.send(json!({ "data.permissions": ticked }), json!([])).await;
        let button = in_form(&page, "saveModules");
        page.call("mountAction", button).await;
        assert_eq!(page.notification()["title"], "Entitlements updated.");
        let mut granted = Tenant::entitled_permission_names_for(vellix.id).await?;
        granted.sort();
        assert_eq!(json!(granted), ticked);
        let (action, context, _) = last_audit(&vellix).await?;
        assert_eq!(action, "tenant.entitlements_updated");
        assert_eq!(context, json!({ "count": 2, "central_admin": "admin@vellix.com" }));

        page.send(
            json!({ "data.permissions": ["isms_departments.access", "no.such"] }),
            json!([]),
        )
        .await;
        let button = in_form(&page, "saveModules");
        page.call("mountAction", button).await;
        assert_eq!(page.notification()["title"], "Entitlements were not saved");
        assert_eq!(Tenant::entitled_permission_names_for(vellix.id).await?.len(), 2);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn only_an_operator_sees_the_businesses() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let owner: User = user("admin@vellix.com").await?;
        let vellix = tenant("vellix").await?;
        for path in [
            "",
            "/create",
            &format!("/{}/edit", vellix.id),
            &format!("/{}/entitlements", vellix.id),
        ] {
            let url = format!("/admin/tenants{path}");
            app.get(&url).await.assert_redirect_to("/admin/login");
            get(app, &owner, &url).await.assert_redirect_to("/admin/login");
        }
        app.post("/admin/_upload")
            .header("accept", "application/json")
            .await
            .assert_status(401);
        app.get("/admin/_upload/abc").await.assert_redirect_to("/admin/login");

        Ok(())
    })
    .await
}
