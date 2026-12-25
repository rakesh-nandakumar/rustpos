//! A browser for the kit: it opens pages, keeps their snapshots and posts to `_screen`.

use std::path::Path;

use laravel::db;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use serde_json::{Value, json};

use app::models::User;
use app::models::central::CentralAdmin;
use app::support::{digest, shared};
use app::tenancy::Scoped;

/// What PHP says: see `main.rs`.
pub fn fixture() -> Value {
    let file = Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/panels/fixture.json");
    let text = std::fs::read_to_string(file).expect("the fixture is there");

    serde_json::from_str(&text).expect("the fixture is JSON")
}

/// Runs the test on the demo data. The harness holds the shared database's connection in one
/// transaction that's never committed, which the test's requests see too.
pub async fn on_demo_data(test: impl AsyncFnOnce(&Application) -> laravel::Result<()>) -> laravel::Result<()> {
    let app = app::testing::create();

    app.scope(async || test(&app).await).await
}

pub async fn user(email: &str) -> laravel::Result<User> {
    User::unscoped().filter(User::email.eq(email)).first_or_fail().await
}

pub async fn admin() -> laravel::Result<User> {
    user("admin@vellix.com").await
}

/// Who is at the browser.
#[derive(Clone, Copy)]
pub enum Visitor<'a> {
    User(&'a User),
    Operator(&'a CentralAdmin),
    /// A user who chose a branch in the panel's switcher.
    UserAt(&'a User, u64),
    /// A user whose session has these values, such as the till of the browser.
    UserWith(&'a User, &'a Value),
}

impl<'a> From<&'a User> for Visitor<'a> {
    fn from(user: &'a User) -> Self {
        Self::User(user)
    }
}

impl<'a> From<&'a CentralAdmin> for Visitor<'a> {
    fn from(admin: &'a CentralAdmin) -> Self {
        Self::Operator(admin)
    }
}

impl Visitor<'_> {
    fn sign_in(self, request: TestRequest) -> TestRequest {
        match self {
            Self::User(user) => request.acting_as(user),
            Self::UserAt(user, branch) => request
                .acting_as(user)
                .with_session(json!({ "selected_branch_id": branch })),
            Self::UserWith(user, session) => request.acting_as(user).with_session(session.clone()),
            Self::Operator(admin) => {
                let fingerprint = digest::keyed(admin.password.as_str());
                request.with_session(json!({ "login_central": { "id": admin.id, "fingerprint": fingerprint } }))
            }
        }
    }
}

/// Another workspace, `other`, with a copy of the administrator. Tests that make it wait for each
/// other: their transactions would lock the same keys. The connection's end frees the lock.
pub async fn other_tenant() -> laravel::Result<()> {
    let locked: Option<i64> = shared::connection()?
        .query("SELECT GET_LOCK('panels.other_tenant', 60)")
        .scalar()
        .await?;
    assert_eq!(locked, Some(1), "another test keeps the workspace [other]");
    for sql in [
        "INSERT INTO tenants (name, slug, status, created_at, updated_at) VALUES ('Other', 'other', 'active', NOW(), NOW())",
        "INSERT INTO departments (tenant_id, name, is_active) SELECT id, 'Theirs', 1 FROM tenants WHERE slug = 'other'",
        "INSERT INTO users (tenant_id, name, email, status, password) \
         SELECT id, 'Other User', 'user@other.test', 'active', 'x' FROM tenants WHERE slug = 'other'",
    ] {
        shared::connection()?
            .query(db::AssertSqlSafe(sql.to_owned()))
            .insert()
            .await?;
    }

    Ok(())
}

/// A page that the user has open.
pub struct Page<'a> {
    app: &'a Application,
    visitor: Visitor<'a>,
    panel_url: String,
    pub panel: Value,
    pub screen: Value,
}

pub async fn get<'a>(app: &Application, visitor: impl Into<Visitor<'a>>, url: &str) -> TestResponse {
    let visitor = visitor.into();

    visitor
        .sign_in(app.get(url))
        .header("x-inertia", "true")
        .header("x-inertia-version", &asset_version(app).await)
        .await
}

/// The version of the built assets, from a full page load. A visit that names another one is
/// answered with 409, and before the first `npm run build` there is none to name.
async fn asset_version(app: &Application) -> String {
    let html = app.get("/vellix/app/login").await.text();
    let version = html
        .split_once(r#""version":""#)
        .and_then(|(_, rest)| rest.split_once('"'));

    version.map(|(version, _)| version.to_owned()).unwrap_or_default()
}

impl<'a> Page<'a> {
    pub async fn open(app: &'a Application, visitor: impl Into<Visitor<'a>>, url: &str) -> Self {
        let visitor = visitor.into();
        let response = get(app, visitor, url).await;
        response.assert_ok();
        let page = response.json();
        assert_eq!(page["component"], "admin/Screen");
        let panel = page["props"]["panel"].clone();

        Self {
            app,
            visitor,
            panel_url: panel["url"].as_str().expect("the panel has an address").to_owned(),
            panel,
            screen: page["props"]["screen"].clone(),
        }
    }

    pub async fn post(&self, updates: Value, calls: Value) -> TestResponse {
        let message = json!({
            "snapshot": self.screen["snapshot"],
            "checksum": self.screen["checksum"],
            "updates": updates,
            "calls": calls,
        });

        self.visitor
            .sign_in(self.app.post(&format!("{}/_screen", self.panel_url)))
            .header("accept", "application/json")
            .json(&message)
            .await
    }

    /// Posts and shows what comes back.
    pub async fn send(&mut self, updates: Value, calls: Value) -> &Value {
        let response = self.post(updates, calls).await;
        response.assert_ok();
        self.screen = response.json();

        &self.screen
    }

    pub async fn call(&mut self, method: &str, arguments: Value) -> &Value {
        self.send(json!({}), json!([{ "method": method, "arguments": arguments }]))
            .await
    }

    pub fn state(&self) -> Value {
        self.snapshot()["state"].clone()
    }

    /// The screen's own name, such as `suppliers.relations.products`.
    pub fn name(&self) -> String {
        self.snapshot()["screen"].as_str().unwrap_or_default().to_owned()
    }

    fn snapshot(&self) -> Value {
        serde_json::from_str(self.screen["snapshot"].as_str().expect("a snapshot is a text"))
            .expect("a snapshot is JSON")
    }
}

/// The arguments of `mountAction` for a row of the page's table.
pub fn in_row(name: &str, key: u64) -> Value {
    json!([name, {}, { "recordKey": key.to_string(), "table": true }])
}

impl Page<'_> {
    /// Opens an action that asks first, and confirms it.
    pub async fn confirm(&mut self, action: Value) -> &Value {
        self.call("mountAction", action).await;
        self.call("callMountedAction", json!([])).await
    }

    /// The first notification of the last answer.
    pub fn notification(&self) -> &Value {
        &self.screen["effects"]["notifications"][0]
    }
}

impl Page<'_> {
    /// The view of a screen inside this one. A lazy one is asked for, as the browser does.
    pub async fn embedded(&self, node: &Value) -> Value {
        self.inner(node).await.screen["view"].clone()
    }

    /// The screen inside this one.
    async fn inner(&self, node: &Value) -> Self {
        let screen = &node["screen"];
        let mut inner = Self {
            app: self.app,
            visitor: self.visitor,
            panel_url: self.panel_url.clone(),
            panel: self.panel.clone(),
            screen: screen.clone(),
        };
        if !screen["view"].is_object() {
            let response = inner.post(json!({}), json!([])).await;
            response.assert_ok();
            inner.screen = response.json();
        }

        inner
    }

    /// The screen inside this one that has this key.
    pub async fn into_embedded(self, key: &str) -> Self {
        let mut nodes = self.screen["view"]["embedded"].as_array().into_iter().flatten();
        let node = nodes.find(|node| node["key"] == key).expect("the page has the screen");

        self.inner(node).await
    }

    /// Opens a relation manager's tab.
    pub async fn relation_manager(&self, key: &str) -> Value {
        self.open_relation(key).await.screen["view"].clone()
    }

    /// The open tab of the relation manager that shows this relation.
    pub async fn into_relation_manager(self, relation: &str) -> Self {
        let managers = self.screen["view"]["relationManagers"]["items"].as_array();
        for manager in managers.into_iter().flatten() {
            let page = self.open_relation(manager["key"].as_str().expect("a key")).await;
            if page.name().ends_with(relation) {
                return page;
            }
        }

        panic!("no relation manager shows [{relation}]")
    }

    async fn open_relation(&self, key: &str) -> Self {
        let response = self.post(json!({ "activeRelationManager": key }), json!([])).await;
        response.assert_ok();
        let screen = response.json();
        let content = &screen["view"]["relationManagers"]["content"][0];
        let node = match content["keep"] == true {
            true => &self.screen["view"]["relationManagers"]["content"][0],
            false => content,
        };

        self.inner(node).await
    }
}
