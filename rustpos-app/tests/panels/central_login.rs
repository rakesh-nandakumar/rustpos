//! Signing in to Master Control: `App\Filament\Central\Pages\Auth\Login`, its second step, and
//! what keeps the two panels' accounts apart.

use laravel::crypt;
use laravel::db::{col, values};
use laravel::hash;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use laravel::time::Timestamp;
use serde_json::{Value, json};

use app::models::central::CentralAdmin;
use app::support::shared;
use app::tenancy::Scoped;

use crate::browser::{admin, get, on_demo_data};

const EMAIL: &str = "admin@vellix.com";
const NO_MATCH: &str = "These credentials do not match our records.";

/// The secret of RFC 6238, and the code that it gives for `CODE_AT`.
const SECRET: &str = "GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ";
const CODE: &str = "081804";
const CODE_AT: i64 = 1_111_111_109;

pub async fn operator() -> laravel::Result<CentralAdmin> {
    CentralAdmin::unscoped()
        .filter(CentralAdmin::email.eq(EMAIL))
        .first_or_fail()
        .await
}

/// Finds the row by its id, as the app does: other tests would deadlock on the email's index.
async fn change(columns: laravel::db::Values) -> laravel::Result<()> {
    let id = operator().await?.id;
    shared::table("central_admins")
        .filter(col("id").eq(id))
        .update(columns)
        .await?;

    Ok(())
}

/// The demo operator may have been used by hand since the data was seeded.
async fn never_signed_in() -> laravel::Result<()> {
    change(values! { last_login_at: None::<Timestamp> }).await
}

fn sign_in(app: &Application, form: Value) -> TestRequest {
    let mut credentials = json!({ "email": EMAIL, "password": "password" });
    for (name, value) in form.as_object().into_iter().flatten() {
        credentials[name] = value.clone();
    }

    app.post("/admin/login").form(credentials)
}

async fn submit(app: &Application, form: Value) -> TestResponse {
    sign_in(app, form).await
}

/// Stops the clock where `CODE` is right, and gives the operator an authenticator app with two
/// recovery codes, in PHP's columns.
async fn with_app(app: &Application) -> laravel::Result<()> {
    app.travel_to(Timestamp::from_second(CODE_AT).expect("a time"));
    let codes = [
        hash::make("first-code").await?.into_string(),
        hash::make("second-code").await?.into_string(),
    ];

    change(values! {
        two_factor_secret: crypt::encrypt_string(SECRET)?,
        two_factor_recovery_codes: crypt::encrypt_string(&json!(codes).to_string())?,
    })
    .await
}

async fn codes_left() -> laravel::Result<usize> {
    Ok(operator()
        .await?
        .get_app_authentication_recovery_codes()?
        .unwrap_or_default()
        .len())
}

#[laravel::test]
async fn an_operator_signs_in_and_out() -> laravel::Result<()> {
    on_demo_data(async |app| {
        never_signed_in().await?;
        let guest = app.get("/admin").await;
        guest
            .assert_redirect_to("/admin/login")
            .assert_session_present("url.intended");
        app.get("/admin/login")
            .await
            .assert_ok()
            .assert_inertia()
            .component("auth/CentralLogin");

        let signed_in = submit(app, json!({ "email": "ADMIN@vellix.com" })).await;
        signed_in
            .assert_redirect_to("/admin")
            .assert_cookie_missing("remember_central");
        assert!(operator().await?.last_login_at.is_some());
        app.get("/admin")
            .with_cookies_from(&signed_in)
            .await
            .assert_ok()
            .assert_inertia()
            .component("admin/Screen");
        app.get("/admin/login")
            .with_cookies_from(&signed_in)
            .await
            .assert_redirect_to("/admin");

        let signed_out = app.post("/admin/logout").with_cookies_from(&signed_in).await;
        signed_out
            .assert_redirect_to("/admin/login")
            .assert_session_missing("login_central");
        app.get("/admin")
            .with_cookies_from(&signed_out)
            .await
            .assert_redirect_to("/admin/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn wrong_credentials_get_one_answer() -> laravel::Result<()> {
    on_demo_data(async |app| {
        never_signed_in().await?;
        for form in [json!({ "password": "wrong" }), json!({ "email": "nobody@vellix.com" })] {
            let response = submit(app, form).await;
            response
                .assert_redirect_to("/admin/login")
                .assert_invalid_messages(&[("email", NO_MATCH)]);
            response.assert_session_missing("login_central");
        }
        change(values! { is_active: false }).await?;
        submit(app, json!({}))
            .await
            .assert_invalid_messages(&[("email", NO_MATCH)]);
        assert!(operator().await?.last_login_at.is_none());

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_form_must_be_filled_in() -> laravel::Result<()> {
    on_demo_data(async |app| {
        submit(app, json!({ "email": "", "password": "" }))
            .await
            .assert_invalid_messages(&[
                ("email", "The email address field is required."),
                ("password", "The password field is required."),
            ]);
        submit(app, json!({ "email": "nope" }))
            .await
            .assert_invalid_messages(&[("email", "The email address field must be a valid email address.")]);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_tenants_user_and_an_operator_stay_apart() -> laravel::Result<()> {
    on_demo_data(async |app| {
        get(app, &admin().await?, "/admin")
            .await
            .assert_redirect_to("/admin/login");
        get(app, &admin().await?, "/admin/central-admins")
            .await
            .assert_redirect_to("/admin/login");
        get(app, &operator().await?, "/vellix/app")
            .await
            .assert_redirect_to("/vellix/app/login");
        get(app, &operator().await?, "/vellix/app/departments")
            .await
            .assert_redirect_to("/vellix/app/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_deactivated_operator_is_refused() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        change(values! { is_active: false }).await?;
        get(app, &operator, "/admin")
            .await
            .assert_forbidden()
            .assert_session_present("login_central");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_new_password_ends_the_session() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let signed_in = submit(app, json!({ "remember": "1" })).await;
        change(values! { password: hash::make("another password").await?.into_string() }).await?;
        let response = app.get("/admin").with_cookies_from(&signed_in).await;
        response
            .assert_redirect_to("/admin/login")
            .assert_session_missing("login_central");
        let cookie = signed_in.cookie("remember_central").expect("the cookie is sent");
        app.get("/admin")
            .cookie("remember_central", &cookie)
            .await
            .assert_redirect_to("/admin/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_remembered_operator_comes_back_until_they_sign_out() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let signed_in = submit(app, json!({ "remember": "1" })).await;
        let cookie = signed_in.cookie("remember_central").expect("the cookie is sent");
        let back = app.get("/admin").cookie("remember_central", &cookie).await;
        back.assert_ok().assert_session_present("login_central");

        let signed_out = app.post("/admin/logout").with_cookies_from(&signed_in).await;
        signed_out.assert_cookie_expired("remember_central");
        app.get("/admin")
            .cookie("remember_central", &cookie)
            .await
            .assert_redirect_to("/admin/login");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_password_alone_does_not_pass_an_authenticator_app() -> laravel::Result<()> {
    on_demo_data(async |app| {
        never_signed_in().await?;
        with_app(app).await?;
        let first = submit(app, json!({})).await;
        first
            .assert_redirect_to("/admin/login")
            .assert_session_missing("login_central");
        app.get("/admin")
            .with_cookies_from(&first)
            .await
            .assert_redirect_to("/admin/login");
        let first = sign_in(app, json!({})).follow_redirects().await;
        first.assert_inertia().flash("challenge", true);

        for (form, field, message) in [
            (json!({}), "code", "The code field is required."),
            (json!({ "code": "abc" }), "code", "The code field must be a number."),
            (json!({ "code": "123" }), "code", "The code field must be 6 digits."),
            (json!({ "code": "123456" }), "code", "The code you entered is invalid."),
            (
                json!({ "recovery_code": "first-code" }),
                "code",
                "The code field is required.",
            ),
        ] {
            let mut form = form;
            form["challenge"] = "1".into();
            let response = submit(app, form).await;
            response
                .assert_invalid_messages(&[(field, message)])
                .assert_session_missing("login_central");
        }
        let form = json!({ "challenge": "1", "code": CODE, "password": "wrong" });
        submit(app, form).await.assert_invalid_messages(&[("email", NO_MATCH)]);
        assert!(operator().await?.last_login_at.is_none());
        assert_eq!(codes_left().await?, 2);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_code_signs_in_once() -> laravel::Result<()> {
    on_demo_data(async |app| {
        with_app(app).await?;
        let form = json!({ "challenge": "1", "code": CODE });
        let signed_in = submit(app, form.clone()).await;
        signed_in
            .assert_redirect_to("/admin")
            .assert_session_present("login_central");
        let again = submit(app, form).await;
        again.assert_invalid_messages(&[("code", "The code you entered is invalid.")]);
        again.assert_session_missing("login_central");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_recovery_code_is_used_up() -> laravel::Result<()> {
    on_demo_data(async |app| {
        with_app(app).await?;
        let form = |code: &str| json!({ "challenge": "1", "use_recovery_code": "1", "recovery_code": code });
        submit(app, form("no-code"))
            .await
            .assert_invalid_messages(&[("recovery_code", "The recovery code you entered is invalid.")]);
        assert_eq!(codes_left().await?, 2);

        submit(app, form("first-code"))
            .await
            .assert_redirect_to("/admin")
            .assert_session_present("login_central");
        assert_eq!(codes_left().await?, 1);
        submit(app, form("first-code")).await.assert_invalid(&["recovery_code"]);

        // Beside a wrong code, a good recovery code is spent for nothing.
        let mut both = form("second-code");
        both["code"] = "123456".into();
        submit(app, both)
            .await
            .assert_invalid(&["code"])
            .assert_session_missing("login_central");
        assert_eq!(codes_left().await?, 0);
        let locks = shared::table("cache_locks").filter(col("key").like("%app_authentication_recovery_codes%"));
        assert_eq!(locks.count().await?, 0);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_second_step_allows_five_attempts_a_minute() -> laravel::Result<()> {
    on_demo_data(async |app| {
        with_app(app).await?;
        for _ in 0..5 {
            submit(app, json!({ "challenge": "1", "code": "123456" }))
                .await
                .assert_invalid(&["code"]);
        }
        let right = json!({ "challenge": "1", "code": CODE });
        let limited = submit(app, right.clone()).await;
        limited
            .assert_redirect_to("/admin/login")
            .assert_session_missing("login_central");
        let page = sign_in(app, right.clone()).follow_redirects().await;
        page.assert_inertia()
            .flash("notification.title", "Too many login attempts")
            .flash("notification.body", "Please try again in 60 seconds.");

        app.travel(61.seconds());
        submit(app, right)
            .await
            .assert_redirect_to("/admin")
            .assert_session_present("login_central");

        Ok(())
    })
    .await
}
