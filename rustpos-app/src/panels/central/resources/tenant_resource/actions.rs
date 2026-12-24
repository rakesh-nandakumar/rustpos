//! What an operator can do to a business, from its row or its page. Each is written to the
//! business's own audit trail.

use admin::prelude::*;
use laravel::model::update;
use laravel::str;
use serde_json::Map;

use crate::models::User;
use crate::models::central::Tenant;
use crate::services::tenants::administration::{self, administrator_of, audit, set_first_password};
use crate::services::tenants::{impersonation, stock_seeder_service, tenant_provisioner};
use crate::tenancy::context;

/// The business that the action is about, to change.
fn tenant(cx: &Cx) -> Tenant {
    (*cx.record::<Tenant>()).clone()
}

/// Shows the business as it is now, on its own page.
fn show(cx: &Cx, tenant: Tenant) {
    if cx.screen_operation() == "edit" {
        cx.set_record(Record::new(tenant));
    }
}

async fn change_status(cx: &Cx, status: &str, audited: &str, done: &str) -> laravel::Result<()> {
    let mut tenant = tenant(cx);
    update!(tenant { status: status }).await?;
    audit(&tenant, audited, Map::new()).await?;
    Notification::make()
        .title(format!("{} {done}.", tenant.name))
        .success()
        .send(cx);

    Ok(())
}

pub fn suspend() -> Action {
    Action::make("suspend")
        .color("danger")
        .requires_confirmation()
        .modal_description(
            "Blocks the tenant from serving traffic; its users cannot sign in until it is resumed. No data is deleted.",
        )
        .visible_when(|cx: Cx| !cx.record::<Tenant>().is_suspended())
        .action(
            |cx: Cx| async move { change_status(&cx, Tenant::STATUS_SUSPENDED, "tenant.suspended", "suspended").await },
        )
}

pub fn resume() -> Action {
    Action::make("resume")
        .color("success")
        .requires_confirmation()
        .modal_description(
            "Reactivates the tenant so it serves traffic again — its users can sign in and its app is live.",
        )
        .visible_when(|cx: Cx| cx.record::<Tenant>().is_suspended())
        .action(
            |cx: Cx| async move { change_status(&cx, Tenant::STATUS_ACTIVE, "tenant.resumed", "reactivated").await },
        )
}

fn by_master_control() -> Map<String, Value> {
    Map::from_iter([("source".to_owned(), "master_control".into())])
}

/// `TaQuarantineActions::quarantine()`.
pub fn quarantine() -> Action {
    Action::make("quarantineTa")
        .label("Quarantine")
        .icon("heroicon-o-shield-exclamation")
        .color("danger")
        .visible_when(|cx: Cx| !cx.record::<Tenant>().is_ta_quarantined)
        .requires_confirmation()
        .modal_heading("Quarantine archived invoices?")
        .modal_description("Every account in this tenant will be treated as an archived-invoice user and the archived invoices pages will be hidden. Individual user settings are kept; release the quarantine to restore the previous state.")
        .modal_submit_action_label("Confirm")
        .action(|cx: Cx| async move {
            let mut tenant = tenant(&cx);
            tenant.quarantine_ta().await?;
            audit(&tenant, "tenant.ta_quarantined", by_master_control()).await?;
            Notification::make()
                .title(format!("{} quarantined.", tenant.name))
                .success()
                .send(&cx);
            show(&cx, tenant);

            Ok(())
        })
}

/// `TaQuarantineActions::release()`.
pub fn release_quarantine() -> Action {
    Action::make("releaseTaQuarantine")
        .label("Release quarantine")
        .icon("heroicon-o-shield-check")
        .color("success")
        .visible_when(|cx: Cx| cx.record::<Tenant>().is_ta_quarantined)
        .requires_confirmation()
        .modal_heading("Release archived-invoice quarantine?")
        .modal_description("Brings back the archived invoices pages and each user's own archived-invoice setting, exactly as they were before the quarantine.")
        .modal_submit_action_label("Confirm")
        .action(|cx: Cx| async move {
            let mut tenant = tenant(&cx);
            tenant.release_ta_quarantine().await?;
            audit(&tenant, "tenant.ta_quarantine_released", by_master_control()).await?;
            Notification::make()
                .title(format!("{} released from quarantine.", tenant.name))
                .success()
                .send(&cx);
            show(&cx, tenant);

            Ok(())
        })
}

pub fn impersonate() -> Action {
    Action::make("impersonate")
        .icon("heroicon-o-user-circle")
        .requires_confirmation()
        .modal_description(
            "Opens a support session as this tenant's administrator. The hand-off is written to their audit trail.",
        )
        .action(|cx: Cx| async move { start_impersonation(&cx, &cx.record::<Tenant>(), None).await })
}

/// `startImpersonation($tenant, $user)`: a link that signs in as the user, or without one as the
/// first active administrator.
pub async fn start_impersonation(cx: &Cx, tenant: &Tenant, user_id: Option<u64>) -> laravel::Result<()> {
    let (user, refusal) = match user_id {
        Some(id) => (
            impersonation::active_user(tenant, id).await?,
            "Only an active user of this tenant can be impersonated.",
        ),
        None => (
            administrator_of(tenant).await?,
            "This tenant has no active administrator to impersonate.",
        ),
    };
    let Some(user) = user else {
        Notification::make().title(refusal).danger().send(cx);
        return Ok(());
    };

    let url = impersonation::start(tenant, &user).await?;
    let User { name, email, .. } = &user;
    Notification::make()
        .title("Impersonation link ready")
        .body(format!(
            "Signs in as {name} ({email}). Valid for 2 minutes, single use."
        ))
        .link("Open session", url, true)
        .success()
        .persistent()
        .send(cx);

    Ok(())
}

pub fn view_credentials() -> Action {
    Action::make("viewCredentials")
        .label("Manual — View credentials")
        .icon("heroicon-o-key")
        .requires_confirmation()
        .modal_description("Generates a fresh one-time password for the tenant owner and shows the sign-in details.")
        .action(|cx: Cx| async move { show_owner_credentials(&cx, &cx.record::<Tenant>()).await })
}

/// `viewOwnerCredentials($tenant)`: a new password for the owner, shown once.
async fn show_owner_credentials(cx: &Cx, tenant: &Tenant) -> laravel::Result<()> {
    let password = str::password(14);
    let Some(mut owner) = administrator_of(tenant).await? else {
        Notification::make()
            .title("This tenant has no active administrator.")
            .danger()
            .send(cx);
        return Ok(());
    };
    set_first_password(tenant, &mut owner, &password).await?;
    audit(tenant, "tenant.owner_credentials_generated", admin_email(&owner)).await?;

    let url = tenant.url("/app");
    let email = &owner.email;
    Notification::make()
        .title("Owner credentials ready")
        .body(format!("URL: {url}\nEmail: {email}\nPassword: {password}\n\nThe owner must change this password at their next login. This is shown once."))
        .link("Open sign-in page", url, true)
        .success()
        .persistent()
        .send(cx);

    Ok(())
}

pub fn admin_email(user: &User) -> Map<String, Value> {
    Map::from_iter([("admin_email".to_owned(), user.email.clone().into())])
}

pub fn reset_admin_password() -> Action {
    Action::make("resetAdminPassword")
        .label("Reset admin password")
        .icon("heroicon-o-lock-closed")
        .color("warning")
        .requires_confirmation()
        .modal_description("Resets the tenant administrator to the default password and forces a change at next login.")
        .action(|cx: Cx| async move {
            let tenant = cx.record::<Tenant>();
            let Some(mut owner) = administrator_of(&tenant).await? else {
                Notification::make()
                    .title("No active administrator found for this tenant.")
                    .danger()
                    .send(&cx);
                return Ok(());
            };
            let password = tenant_provisioner::INITIAL_PASSWORD;
            set_first_password(&tenant, &mut owner, password).await?;
            audit(&tenant, "tenant.admin_password_reset", admin_email(&owner)).await?;
            Notification::make()
                .title(format!("Password for {} reset to \"{password}\".", owner.email))
                .body("The administrator must change it at next login.".to_owned())
                .success()
                .persistent()
                .send(&cx);

            Ok(())
        })
}

/// Adds stock to a business that is trading. `color` is the button's and the dialog's.
pub fn seed_stock_units(color: &'static str) -> Action {
    Action::make("seedStockUnits")
        .label("Seed Stock Units")
        .icon("heroicon-o-cube")
        .color(color)
        .requires_confirmation()
        .modal_heading("Seed stock units on this LIVE tenant?")
        .modal_icon("heroicon-o-exclamation-triangle")
        .modal_icon_color(color)
        .modal_description("This writes stock into a live, trading tenant. For every product with at least one active, priced lot, adds 100 stock units to that lot at its existing selling price. Existing stock is not removed or changed, but the added quantity is real and will appear as sellable stock immediately.")
        .modal_submit_action_label("Seed Stock Units")
        .action(|cx: Cx| async move {
            let tenant = cx.record::<Tenant>();
            let seeded = context::current()
                .run_for_tenant(tenant.clone(), stock_seeder_service::seed_priced_batches(100))
                .await;
            let seeded = match seeded {
                Ok(seeded) => seeded,
                Err(error) => {
                    Notification::make()
                        .title("Seeding failed")
                        .body(error.to_string())
                        .danger()
                        .persistent()
                        .send(&cx);
                    return Ok(());
                }
            };

            let details = Map::from_iter([
                ("products".to_owned(), seeded.products.into()),
                ("units".to_owned(), seeded.units.into()),
            ]);
            audit(&tenant, "tenant.stock_units_seeded", details).await?;
            Notification::make()
                .title("Stock units seeded")
                .body(format!(
                    "Added {} stock units across {} products, at each product's existing lot price.",
                    seeded.units, seeded.products,
                ))
                .success()
                .persistent()
                .send(&cx);

            Ok(())
        })
}

/// `Artisan::call('storage:recalculate-usage')`.
pub fn recalculate_storage() -> Action {
    Action::make("recalculateStorage")
        .label("Recalculate storage")
        .icon("heroicon-o-arrow-path")
        .color("gray")
        .requires_confirmation()
        .modal_description(
            "Re-scans the bucket and refreshes every tenant's usage figures. On a large bucket this can take a while.",
        )
        .action(|cx: Cx| async move {
            administration::recalculate_storage().await?;
            Notification::make()
                .title("Storage usage recalculated")
                .success()
                .send(&cx);

            Ok(())
        })
}

/// The way back from a business's own pages.
pub async fn back_to_tenants() -> laravel::Result<Action> {
    Ok(Action::make("backToTenants")
        .label("Back to Tenants")
        .icon("heroicon-o-arrow-left")
        .color("gray")
        .url(super::TenantResource.url("index", None).await?))
}
