//! `UsersRelationManager`: who has access to a business, without signing in to it to find out. It
//! does what the business's own Users screen does, and every change is written to the business's
//! audit trail as made from Master Control.
//!
//! The operator isn't a user of the business, so everything here writes inside its context.

use std::sync::Arc;

use admin::prelude::*;
use admin::registry;
use laravel::db::col;
use laravel::model::update;
use laravel::{hash, str};
use serde_json::Map;

use super::actions::start_impersonation;
use super::relations::{VIA, owner_id, succeeded, tenant_of};
use crate::models::central::Tenant;
use crate::models::sales::Till;
use crate::models::{Branch, Role, User};
use crate::panels::central::operator;
use crate::panels::device_sessions::device_sessions_action;
use crate::panels::permission_picker::permission_override_picker;
use crate::services::audit_log;
use crate::services::user_access::{self, Overrides};
use crate::support::{clock, shared};
use crate::tenancy::context;

pub struct UsersRelationManager;

#[async_trait]
impl RelationManager for UsersRelationManager {
    fn relationship(&self) -> &'static str {
        "users"
    }

    fn title(&self) -> &'static str {
        "Users"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("email").searchable().sortable(),
                TextColumn::make("phone").placeholder("—"),
                TextColumn::make("status")
                    .badge()
                    .color(|cx: Cx| match cx.state().text().as_str() {
                        User::STATUS_ACTIVE => "success",
                        User::STATUS_SUSPENDED => "danger",
                        _ => "gray",
                    }),
                TextColumn::make("roles.name").label("Roles").badge().placeholder("—"),
                IconColumn::make("is_ta_user").label("TA User").boolean().sortable(),
                IconColumn::make("locked")
                    .label("Locked")
                    .boolean()
                    .state(|cx: Cx| cx.record::<User>().is_locked()),
                TextColumn::make("last_login_at")
                    .date_time()
                    .placeholder("Never")
                    .toggleable(),
            ])
            .filters([
                SelectFilter::make("status").options(statuses()),
                SelectFilter::make("roles")
                    .relationship("roles", "name")
                    .multiple()
                    .preload(),
                TernaryFilter::make("is_ta_user").label("Archived-invoice user"),
            ])
            .default_sort("name")
            .header_actions([Action::make("create")
                .label("Create user")
                .icon("heroicon-o-user-plus")
                .modal_heading(|cx: Cx| format!("Create user for {}", cx.record::<Tenant>().name))
                .schema(user_form(true))
                .action(create_user)])
            .record_actions([
                device_sessions_action("web").authorize(|_: Cx| may_look_inside()),
                Action::make("impersonate")
                    .label("Impersonate")
                    .icon("heroicon-o-user-circle")
                    .requires_confirmation()
                    .modal_heading(|cx: Cx| format!("Impersonate {}", cx.record::<User>().name))
                    .modal_description("Opens a support session in the tenant's app signed in as this user, with their roles, branches and tills, to see what they see. The hand-off is written to the tenant's audit trail.")
                    .modal_submit_action_label("Create link")
                    .visible_when(|cx: Cx| cx.record::<User>().is_active())
                    .authorize(|_: Cx| may_look_inside())
                    .action(|cx: Cx| async move {
                        let user = cx.record::<User>();

                        start_impersonation(&cx, &*business_of(&user).await?, Some(user.id)).await
                    }),
                ViewAction::make().schema([Section::make(())
                    .schema([
                        TextEntry::make("name"),
                        TextEntry::make("email"),
                        TextEntry::make("phone").placeholder("—"),
                        TextEntry::make("status").badge(),
                        TextEntry::make("roles.name").label("Roles").badge().placeholder("—"),
                        TextEntry::make("last_login_at").date_time().placeholder("Never"),
                    ])
                    .columns(2)]),
                Action::make("edit")
                    .label("Edit")
                    .icon("heroicon-o-pencil-square")
                    .schema(user_form(false))
                    // Only these two are filled in, as PHP does: the other fields open blank, and
                    // saving them blank clears them.
                    .fill_form(|cx| async move {
                        let user = cx.record::<User>();

                        Ok(json!({
                            "role_ids": user.roles().pluck(Role::id).await?,
                            "permission_overrides": user.permission_override_lists().await?,
                        }))
                    })
                    .action(update_user),
                status_action("suspend", "danger", User::STATUS_SUSPENDED, "user.suspended", "User suspended."),
                status_action("reactivate", "success", User::STATUS_ACTIVE, "user.reactivated", "User reactivated."),
                status_action("deactivate", "gray", User::STATUS_INACTIVE, "user.deactivated", "User set to inactive."),
                Action::make("unlock")
                    .icon("heroicon-o-lock-open")
                    .requires_confirmation()
                    .visible_when(|cx: Cx| cx.record::<User>().is_locked())
                    .action(unlock),
                Action::make("resetPassword")
                    .label("Reset password")
                    .icon("heroicon-o-key")
                    .color("warning")
                    .requires_confirmation()
                    .modal_description("Generates a new one-time password and forces a change at next login.")
                    .action(reset_password),
                Action::make("setPin")
                    .label("Set PIN")
                    .icon("heroicon-o-key")
                    .schema([TextInput::make("pin")
                        .label("PIN")
                        .numeric()
                        .rules("digits_between:4,6")
                        .helper_text("4–6 digits. Leave blank to clear the PIN.")])
                    .action(set_pin),
                DeleteAction::make().before(|cx| async move {
                    let user = cx.record::<User>();
                    let details = json!({ "name": user.name, "email": user.email, "via": VIA });
                    context::current()
                        .run_for_tenant(business_of(&user).await?, async {
                            user.flush_permission_cache().await?;
                            audit_log::record("user.deleted", &*user, details).await
                        })
                        .await?;

                    Ok(())
                }),
            ]))
    }
}

/// The list has only its own business's users, so the operator is what's left to check.
fn may_look_inside() -> bool {
    operator().is_some_and(|admin| admin.is_active)
}

fn statuses() -> Value {
    pairs(User::STATUSES.iter().map(|status| (*status, *status)))
}

fn user_form(is_create: bool) -> Vec<Component> {
    let mut is_ta_user = Toggle::make("is_ta_user").label("TA User");
    let mut status = Select::make("status").options(statuses()).required();
    let mut password = TextInput::make("password")
        .password()
        .revealable()
        .confirmed()
        .max_length(128)
        .password_rule(Password::min(12).mixed_case().numbers().uncompromised());
    if is_create {
        is_ta_user = is_ta_user.default(false);
        status = status.default(User::STATUS_ACTIVE);
        password = password.helper_text("Leave blank to generate a strong one-time password, shown once after saving.");
    } else {
        password = password
            .dehydrated_when(|cx: Cx| cx.state().filled())
            .helper_text("Leave blank to keep the current password. Setting one forces a change at next login.");
    }

    vec![
        Section::make("Profile")
            .schema([
                TextInput::make("name").required().max_length(120),
                TextInput::make("email")
                    .required()
                    .email()
                    .max_length(255)
                    .unique(Unique::on::<User>()),
                TextInput::make("phone").tel().max_length(20),
                is_ta_user,
                status,
                password,
                TextInput::make("password_confirmation")
                    .password()
                    .revealable()
                    .dehydrated_when(false),
            ])
            .columns(2),
        Section::make("Roles").schema([Select::make("role_ids")
            .label("Roles")
            .multiple()
            .options(|cx: Cx| async move { roles(owner_id(&cx)).await })
            .searchable()
            .preload()
            // The overrides below show at once what the chosen roles grant.
            .live()]),
        Section::make("Permission overrides")
            .description("Exceptions for this user only. Everything else follows the roles above.")
            .schema([permission_override_picker("permission_overrides", "role_ids", owner_id).label("Permissions")]),
        Section::make("Access")
            .schema([
                Toggle::make("is_all_branches").label("All-Branch Access").live(),
                Select::make("warehouses")
                    .label("Warehouses")
                    .multiple()
                    .options(|cx: Cx| async move { branches(owner_id(&cx)).await })
                    .searchable()
                    .preload()
                    .visible_when(|cx: Cx| !cx.get("is_all_branches").truthy()),
                Select::make("tills")
                    .label("Tills")
                    .multiple()
                    .options(|cx: Cx| async move { tills(owner_id(&cx)).await })
                    .searchable()
                    .preload(),
            ])
            .columns(2),
    ]
}

// What a user of the business can be given: never another business's.

async fn roles(tenant_id: u64) -> laravel::Result<Value> {
    let roles = Role::scoped()
        .await?
        .filter(Role::tenant_id.eq(tenant_id))
        .filter(Role::is_active.eq(true))
        .order_by(Role::name.asc())
        .get()
        .await?;

    Ok(pairs(roles.iter().map(|role| (role.id, role.name.clone()))))
}

async fn branches(tenant_id: u64) -> laravel::Result<Value> {
    let branches = Branch::scoped()
        .await?
        .filter(Branch::tenant_id.eq(tenant_id))
        .order_by(Branch::name.asc())
        .get()
        .await?;

    Ok(pairs(branches.iter().map(|branch| (branch.id, branch.name.clone()))))
}

async fn tills(tenant_id: u64) -> laravel::Result<Value> {
    let tills = Till::scoped()
        .await?
        .filter(Till::tenant_id.eq(tenant_id))
        .filter(Till::is_active.eq(true))
        .order_by(Till::name.asc())
        .get()
        .await?;

    Ok(pairs(tills.iter().map(|till| (till.id, till.name.clone()))))
}

/// What the form has that isn't a column of the user.
struct Access {
    role_ids: Vec<u64>,
    overrides: Overrides,
    branch_ids: Vec<u64>,
    till_ids: Vec<u64>,
}

impl Access {
    /// Takes it out of the data, which gets the first role as the user's main one.
    fn take(data: &mut Value) -> Self {
        let mut taken = |name: &str| {
            data.as_object_mut()
                .and_then(|data| data.remove(name))
                .unwrap_or_default()
        };
        let ids = |list: Value| -> Vec<u64> { list.as_array().into_iter().flatten().filter_map(State::id).collect() };
        let access = Self {
            role_ids: ids(taken("role_ids")),
            overrides: Overrides::of(&taken("permission_overrides")),
            branch_ids: ids(taken("warehouses")),
            till_ids: ids(taken("tills")),
        };
        data["role_id"] = access.role_ids.first().copied().into();

        access
    }

    async fn give_places(&self, user: &User) -> laravel::Result<()> {
        user_access::sync_branches(user, &self.branch_ids).await?;
        user_access::sync_tills(user, &self.till_ids).await
    }

    async fn give_permissions(&self, user: &User) -> laravel::Result<()> {
        user_access::apply_roles_and_overrides(user, &self.role_ids, &self.overrides, None).await
    }
}

async fn create_user(cx: Cx) -> laravel::Result<()> {
    let mut data = cx.data().clone();
    let access = Access::take(&mut data);
    let generated = data.at("password").blank().then(|| str::password(14));
    if let Some(password) = &generated {
        data["password"] = password.as_str().into();
    }
    data["must_change_password"] = true.into();
    data["email_verified_at"] = json!(clock::now());
    data["is_ta_user"] = data.at("is_ta_user").truthy().into();

    let user = context::current()
        .run_for_tenant(cx.record::<Tenant>(), async {
            let user = user_of(&(registry::model(User::PHP_CLASS)?.create)(data).await?)?;
            access.give_places(&user).await?;
            access.give_permissions(&user).await?;
            let details = json!({
                "roles": role_names(&user).await?,
                "allow_overrides": access.overrides.grant,
                "deny_overrides": access.overrides.revoke,
                "via": VIA,
            });
            audit_log::record("user.created", &*user, details).await?;

            Ok::<_, laravel::Error>(user)
        })
        .await?;

    match generated {
        Some(password) => Notification::make()
            .title(format!("User {} created.", user.email))
            .body(format!(
                "Temporary password: {password}\n\nThe user must change it at next login. This is shown once."
            ))
            .success()
            .persistent()
            .send(&cx),
        None => succeeded(&cx, "User created."),
    }

    Ok(())
}

async fn update_user(cx: Cx) -> laravel::Result<()> {
    let row = cx.any_record().ok_or_else(|| laravel::abort(404))?;
    let user = cx.record::<User>();
    let old_roles = role_names(&user).await?;
    let old_tills = till_ids(&user).await?;
    let mut data = cx.data().clone();
    let access = Access::take(&mut data);
    if data.at("password").filled() {
        data["must_change_password"] = true.into();
    }

    context::current()
        .run_for_tenant(business_of(&user).await?, async {
            let saved = user_of(&(registry::model(User::PHP_CLASS)?.update)(row, data).await?)?;
            access.give_places(&saved).await?;

            let mut changes = Map::new();
            let mut compare = |field: &str, from: Value, to: Value| {
                if from != to {
                    changes.insert(field.to_owned(), json!({ "from": from, "to": to }));
                }
            };
            for ((field, from), (_, to)) in audited_fields(&user).into_iter().zip(audited_fields(&saved)) {
                compare(field, from, to);
            }
            // PHP reads these through the operator's idea of a current branch, so the audit entry
            // can leave out tills that the user does have.
            compare("till_ids", json!(old_tills), json!(till_ids(&saved).await?));
            access.give_permissions(&saved).await?;
            compare("roles", json!(old_roles), json!(role_names(&saved).await?));

            let details = json!({
                "changes": if changes.is_empty() { json!([]) } else { changes.into() },
                "allow_overrides": access.overrides.grant,
                "deny_overrides": access.overrides.revoke,
                "via": VIA,
            });
            audit_log::record("user.updated", &*saved, details).await?;

            Ok::<_, laravel::Error>(())
        })
        .await?;
    succeeded(&cx, "User updated.");

    Ok(())
}

fn audited_fields(user: &User) -> [(&'static str, Value); 6] {
    [
        ("name", json!(user.name)),
        ("email", json!(user.email)),
        ("phone", json!(user.phone)),
        ("status", json!(user.status)),
        ("is_all_branches", json!(user.is_all_branches)),
        ("is_ta_user", json!(user.is_ta_user)),
    ]
}

fn status_action(
    name: &'static str,
    color: &'static str,
    status: &'static str,
    audited: &'static str,
    done: &'static str,
) -> Action {
    Action::make(name)
        .color(color)
        .requires_confirmation()
        .visible_when(move |cx: Cx| cx.record::<User>().status != status)
        .action(move |cx: Cx| async move {
            let mut user = (*cx.record::<User>()).clone();
            context::current()
                .run_for_tenant(business_of(&user).await?, async {
                    update!(user { status: status }).await?;
                    user.flush_permission_cache().await?;
                    audit_log::record(audited, &user, json!({ "via": VIA })).await
                })
                .await?;
            succeeded(&cx, done);

            Ok(())
        })
}

async fn unlock(cx: Cx) -> laravel::Result<()> {
    let mut user = (*cx.record::<User>()).clone();
    context::current()
        .run_for_tenant(business_of(&user).await?, async {
            update!(user {
                locked_until: None,
                failed_login_count: 0
            })
            .await?;
            audit_log::record("user.unlocked", &user, json!({ "via": VIA })).await
        })
        .await?;
    succeeded(&cx, "User unlocked.");

    Ok(())
}

async fn reset_password(cx: Cx) -> laravel::Result<()> {
    let mut user = (*cx.record::<User>()).clone();
    let password = str::password(14);
    let hashed = hash::make(&password).await?;
    context::current()
        .run_for_tenant(business_of(&user).await?, async {
            update!(user {
                password: hashed,
                failed_login_count: 0,
                locked_until: None,
                must_change_password: true
            })
            .await?;
            audit_log::record("user.password_reset_by_admin", &user, json!({ "via": VIA })).await
        })
        .await?;
    Notification::make()
        .title(format!("Password for {} reset.", user.email))
        .body(format!(
            "New password: {password}\n\nThe user must change it at next login. This is shown once."
        ))
        .success()
        .persistent()
        .send(&cx);

    Ok(())
}

async fn set_pin(cx: Cx) -> laravel::Result<()> {
    let mut user = (*cx.record::<User>()).clone();
    let pin_hash = match cx.data().at("pin").filled_text() {
        // The field is a number, as in PHP, so a PIN loses the zeros that it starts with.
        Some(pin) => Some(hash::make(&pin).await?.into_string()),
        None => None,
    };
    let (audited, done) = match pin_hash {
        Some(_) => ("user.pin_set", "PIN set."),
        None => ("user.pin_cleared", "PIN cleared."),
    };
    context::current()
        .run_for_tenant(business_of(&user).await?, async {
            update!(user { pin_hash: pin_hash }).await?;
            audit_log::record(audited, &user, json!({ "via": VIA })).await
        })
        .await?;
    succeeded(&cx, done);

    Ok(())
}

/// The business of a row, which is the one whose list it is.
async fn business_of(user: &User) -> laravel::Result<Arc<Tenant>> {
    tenant_of(user.tenant_id).await?.ok_or_else(|| laravel::abort(404))
}

fn user_of(record: &Record) -> laravel::Result<Arc<User>> {
    record.model::<User>().ok_or_else(|| laravel::abort(404))
}

async fn role_names(user: &User) -> laravel::Result<Vec<String>> {
    user.roles().pluck(Role::name).await
}

async fn till_ids(user: &User) -> laravel::Result<Vec<u64>> {
    let given = shared::table("user_till_access")
        .filter(col("user_id").eq(user.id))
        .select(["till_id"]);

    Till::scoped()
        .await?
        .filter(Till::id.is_in(given))
        .order_by(Till::id.asc())
        .pluck(Till::id)
        .await
}
