//! `ManageTenantEntitlements`: everything that a business may use.
//!
//! Features are switches in the business's settings; modules & permissions are the most that its
//! roles can grant. Each has its own save button, so that saving one never writes the other.

use admin::prelude::*;
use serde_json::Map;

use super::{TenantResource, actions};
use crate::models::central::Tenant;
use crate::panels::permission_picker::permission_picker;
use crate::services::tenant_settings_writer;
use crate::services::tenants::administration::{audit, update_entitlements};
use crate::support::{exceptions, tenant_features};

pub struct ManageTenantEntitlements;

#[async_trait]
impl Page for ManageTenantEntitlements {
    fn kind(&self) -> PageKind {
        PageKind::Page
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TenantResource)
    }

    fn navigation(&self) -> Option<Navigation> {
        Some(Navigation {
            label: "Entitlements",
            icon: "heroicon-o-key",
            ..Navigation::default()
        })
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        let tenant = cx.record::<Tenant>();
        let state = json!({
            "features": features_of(&tenant).await?,
            "permissions": tenant.entitled_permission_names().await?,
        });

        form().fill(cx, Some(state)).await
    }

    async fn title(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some(format!("Entitlements — {}", cx.record::<Tenant>().name)))
    }

    async fn heading(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some(cx.record::<Tenant>().name.clone()))
    }

    async fn subheading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some("What this business may use. The business sets its own day-to-day preferences in its app, under Administration → Business Settings.".to_owned()))
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![actions::back_to_tenants().await?])
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(form()))
    }
}

async fn features_of(tenant: &Tenant) -> laravel::Result<Map<String, Value>> {
    let settings = tenant.settings().await?;

    Ok(tenant_features::values_for(settings.as_deref())
        .into_iter()
        .map(|(key, on)| (key.to_owned(), on.into()))
        .collect())
}

fn form() -> Schema {
    let mut features: Vec<Component> = tenant_features::ALL.iter().map(feature_toggle).collect();
    features.push(
        Actions::make([Action::make("saveFeatures")
            .label("Save features")
            .action(|cx: Cx| async move { save_features(&cx).await })])
        .column_span_full(),
    );

    Schema::components([
        Section::make("Features")
            .description("Switch whole features on or off for this business. Who may use a feature inside the business is still decided by its roles.")
            .schema(features)
            .columns(2),
        Section::make("Modules & permissions")
            .description("The outer ceiling: the business's own roles can never grant beyond what is ticked here, and unticking a module hides it for the whole business.")
            .schema([
                permission_picker("permissions").label("Permissions this tenant may use"),
                Actions::make([Action::make("saveModules")
                    .label("Save modules")
                    .action(|cx: Cx| async move { save_modules(&cx).await })]),
            ]),
    ])
    .state_path("data")
}

fn feature_toggle(feature: &'static tenant_features::TenantFeature) -> Component {
    let toggle = Toggle::make(format!("features.{}", feature.key))
        .label(feature.label)
        .helper_text(feature.hint);
    let is_on = |cx: &Cx, key: &str| cx.get(&format!("features.{key}")).truthy();

    match feature.key {
        "credit_sales" => toggle
            .disabled_when(move |cx: Cx| is_on(&cx, "walkin_only"))
            .dehydrated(),
        // What the others depend on repaints them as it changes.
        "loyalty" | "customer_display" | "walkin_only" => toggle.live(),
        _ if !feature.needs.is_empty() => toggle
            .disabled_when(move |cx: Cx| feature.needs.iter().any(|need| !is_on(&cx, need)))
            .dehydrated(),
        _ => toggle,
    }
}

/// `saveFeatures()`: saves what the switches show, and audits those that changed.
async fn save_features(cx: &Cx) -> laravel::Result<()> {
    let tenant = cx.record::<Tenant>();
    let before = features_of(&tenant).await?;
    let sent = cx.property("data.features");
    let sections = tenant_features::to_sections(sent.as_object().unwrap_or(&Map::new()));
    for (section, settings) in &sections {
        let settings = settings.as_object().cloned().unwrap_or_default();
        tenant_settings_writer::write(&tenant, section, &settings).await?;
    }

    let after = features_of(&tenant).await?;
    let changes: Map<String, Value> = after
        .into_iter()
        .filter(|(key, on)| before.get(key) != Some(on))
        .map(|(key, on)| {
            let change = json!({ "from": before.get(&key), "to": on });
            (key, change)
        })
        .collect();
    if !changes.is_empty() {
        let details = Map::from_iter([("changes".to_owned(), changes.into())]);
        audit(&tenant, "tenant.features_updated", details).await?;
    }
    Notification::make().title("Features saved.").success().send(cx);

    Ok(())
}

/// `saveModules()`.
async fn save_modules(cx: &Cx) -> laravel::Result<()> {
    let ticked: Vec<String> = match cx.property("data.permissions") {
        Value::Array(names) => names.iter().map(State::text).collect(),
        _ => Vec::new(),
    };
    if !update_entitlements(&cx.record::<Tenant>(), &ticked).await? {
        Notification::make()
            .title("Entitlements were not saved")
            .body("The permission catalog is out of date. Run the application migrations, then try again.".to_owned())
            .danger()
            .send(cx);

        return Err(exceptions::invalid(
            "permissions",
            "Some selected permissions are not registered. Sync the menu and permissions, then try again.",
        ));
    }
    Notification::make().title("Entitlements updated.").success().send(cx);

    Ok(())
}
