//! `App\Filament\Central\Resources\CentralAdminResource`, and the command that makes the first
//! operator.

use laravel::http::client;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use app::models::central::CentralAdmin;
use app::tenancy::Scoped;

use crate::browser::{Page, on_demo_data};
use crate::central_login::operator;

const PASSWORD: &str = "Zq9-unlikely-PW-77x";

async fn find(email: &str) -> laravel::Result<Option<CentralAdmin>> {
    CentralAdmin::unscoped()
        .filter(CentralAdmin::email.eq(email))
        .first()
        .await
}

async fn second_operator(app: &Application) -> laravel::Result<CentralAdmin> {
    let command = format!("central:make-admin Second second@vellix.com --password={PASSWORD}");
    app.command(&command).await.assert_successful();

    Ok(find("second@vellix.com").await?.expect("the command made it"))
}

fn in_row(name: &str, admin: &CentralAdmin) -> Value {
    json!([name, {}, { "recordKey": admin.id.to_string(), "table": true }])
}

#[laravel::test]
async fn the_dashboard_and_the_menu() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let page = Page::open(app, &operator, "/admin").await;
        assert_eq!(page.screen["view"]["heading"], "Dashboard");
        let items = page.panel["navigation"][0]["items"]
            .as_array()
            .expect("the menu has items");
        let menu: Vec<_> = items
            .iter()
            .map(|item| (&item["label"], &item["icon"], &item["url"]))
            .collect();
        assert_eq!(
            menu,
            [
                (&json!("Dashboard"), &json!("heroicon-o-home"), &json!("/admin")),
                (
                    &json!("Tenants"),
                    &json!("heroicon-o-building-office-2"),
                    &json!("/admin/tenants")
                ),
                (
                    &json!("Admins"),
                    &json!("heroicon-o-users"),
                    &json!("/admin/central-admins")
                ),
            ]
        );
        assert_eq!(page.panel["user"]["email"], "admin@vellix.com");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn an_operator_is_created_and_edited() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let _http = client::fake();
        let operator = operator().await?;
        let mut page = Page::open(app, &operator, "/admin/central-admins/create").await;
        assert_eq!(page.screen["view"]["heading"], "Create Central Admin");
        page.call("create", json!([])).await;
        assert_eq!(
            page.screen["errors"],
            json!({
                "data.name": ["The name field is required."],
                "data.email": ["The email field is required."],
                "data.password": ["The password field is required."],
                "data.password_confirmation": ["The password confirmation field is required."],
            })
        );

        let bad = json!({
            "data.name": "A", "data.email": "ADMIN@vellix.com",
            "data.password": "short", "data.password_confirmation": "other",
        });
        page.send(bad, json!([{ "method": "create", "arguments": [] }])).await;
        assert_eq!(
            page.screen["errors"],
            json!({
                "data.email": ["The email has already been taken."],
                "data.password": [
                    "The password field confirmation does not match.",
                    "The password field must be at least 12 characters.",
                    "The password field must contain at least one uppercase and one lowercase letter.",
                    "The password field must contain at least one number.",
                ],
            })
        );

        let good = json!({
            "data.email": " NEW@vellix.com", "data.password": PASSWORD, "data.password_confirmation": PASSWORD,
        });
        page.send(good.clone(), json!([{ "method": "create", "arguments": [] }]))
            .await;
        assert_eq!(
            page.screen["errors"]["data.email"],
            json!(["The email field must be a valid email address."])
        );
        page.send(
            json!({ "data.email": "NEW@vellix.com" }),
            json!([{ "method": "create", "arguments": [] }]),
        )
        .await;
        assert_eq!(page.screen["effects"]["redirect"], "/admin/central-admins");
        let new = find("new@vellix.com").await?.expect("it was created, in lower case");
        assert!(new.is_active && laravel::hash::check(PASSWORD, new.password.as_str()).await);

        let mut page = Page::open(app, &operator, &format!("/admin/central-admins/{}/edit", new.id)).await;
        assert_eq!(page.screen["view"]["heading"], "Edit A");
        let updates = json!({ "data.name": "B", "data.is_active": false });
        page.send(updates, json!([{ "method": "save", "arguments": [] }])).await;
        assert_eq!(page.screen["errors"], json!({}));
        let edited = find("new@vellix.com").await?.expect("it's there");
        assert_eq!((edited.name.as_str(), edited.is_active), ("B", false));
        assert_eq!(edited.password.as_str(), new.password.as_str());

        Ok(())
    })
    .await
}

#[laravel::test]
async fn nobody_deactivates_or_deletes_their_own_account() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let second = second_operator(app).await?;
        let mut page = Page::open(app, &operator, &format!("/admin/central-admins/{}/edit", operator.id)).await;
        let updates = json!({ "data.name": "Self", "data.is_active": false });
        page.send(updates, json!([{ "method": "save", "arguments": [] }])).await;
        let own = find("admin@vellix.com").await?.expect("it's there");
        assert_eq!((own.name.as_str(), own.is_active), ("Self", true));

        let mut page = Page::open(app, &operator, "/admin/central-admins").await;
        page.call("mountAction", in_row("delete", &operator)).await;
        page.call("callMountedAction", json!([])).await;
        let notification = &page.screen["effects"]["notifications"][0];
        assert_eq!(notification["title"], "You cannot delete your own account.");
        assert_eq!(notification["status"], "danger");
        assert!(find("admin@vellix.com").await?.is_some());

        page.call("mountAction", in_row("delete", &second)).await;
        page.call("callMountedAction", json!([])).await;
        assert!(find("second@vellix.com").await?.is_none());

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_list_shows_where_an_operator_is_signed_in() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let _http = client::fake();
        let operator = operator().await?;
        // Someone who has never signed in, whatever the database already holds.
        second_operator(app).await?;
        let mut page = Page::open(app, &operator, "/admin/central-admins").await;
        let columns = page.screen["view"].to_string();
        assert!(columns.contains("New central admin") && columns.contains("Never"));
        page.call("mountAction", in_row("sessions", &operator)).await;
        let modal = &page.screen["view"]["modals"][0];
        assert_eq!(modal["heading"], format!("Sessions: {}", operator.name));
        let content = modal["contentHtml"].as_str().expect("the modal has content");
        assert!(content.contains("Device sessions are available when database session storage is enabled."));

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_command_makes_an_operator() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let made = app.command("central:make-admin Third ' THIRD@vellix.com'").await;
        made.assert_successful()
            .assert_error_output_contains("Central admin created.")
            .assert_output_contains("third@vellix.com");
        let third = find("third@vellix.com").await?.expect("it was made");
        assert_eq!((third.name.as_str(), third.is_active), ("Third", true));

        for (email, message) in [
            ("third@vellix.com", "The email has already been taken."),
            ("nope", "The email field must be a valid email address."),
        ] {
            let refused = app.command(&format!("central:make-admin Fourth {email}")).await;
            refused.assert_exit_code(1).assert_error_output_contains(message);
        }

        Ok(())
    })
    .await
}
