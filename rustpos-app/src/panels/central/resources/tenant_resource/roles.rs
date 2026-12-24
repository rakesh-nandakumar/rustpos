//! `RolesRelationManager`: a business's roles, as its own Roles screen manages them. A role made
//! here is never a system or a full-admin one, and every change is written to the business's audit
//! trail as made from Master Control.

use std::sync::Arc;

use admin::prelude::*;
use admin::registry;
use laravel::db::col;
use laravel::model::{create, update};

use super::relations::{VIA, owner_id, succeeded, tenant_of};
use crate::models::central::Tenant;
use crate::models::{Permission, Role, User};
use crate::panels::permission_picker::entitled_permission_picker;
use crate::services::audit_log;
use crate::support::{shared, text};
use crate::tenancy::context;
use crate::tenancy::soft_deletes::SoftDeletes;

pub struct RolesRelationManager;

#[async_trait]
impl RelationManager for RolesRelationManager {
    fn relationship(&self) -> &'static str {
        "roles"
    }

    fn title(&self) -> &'static str {
        "Roles"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("description").placeholder("—").limit(60),
                IconColumn::make("is_system").boolean().label("System"),
                IconColumn::make("is_full_admin").boolean().label("Full admin"),
                IconColumn::make("is_active").boolean(),
                TextColumn::make("users_count").label("Members").counts("users"),
                TextColumn::make("permissions_count")
                    .label("Permissions")
                    .state(|cx: Cx| async move { cx.record::<Role>().permissions().count().await }),
                TextColumn::make("updated_at").date_time().sortable().toggleable(),
            ])
            .filters([
                TernaryFilter::make("is_active").label("Active"),
                TernaryFilter::make("is_system").label("Built-in role"),
            ])
            .default_sort("name")
            .header_actions([Action::make("create")
                .label("Create role")
                .icon("heroicon-o-plus")
                .modal_heading(|cx: Cx| format!("Create role for {}", cx.record::<Tenant>().name))
                .schema(role_form())
                .action(create_role)])
            .record_actions([
                Action::make("edit")
                    .label("Edit")
                    .icon("heroicon-o-pencil-square")
                    .schema(role_form())
                    // Only the permissions are filled in, as PHP does: the other fields open blank.
                    .fill_form(|cx| async move {
                        Ok(json!({ "permissions": permission_names(&cx.record::<Role>()).await? }))
                    })
                    .action(update_role),
                Action::make("duplicate")
                    .label("Duplicate")
                    .icon("heroicon-o-document-duplicate")
                    .requires_confirmation()
                    .visible_when(|cx: Cx| !cx.record::<Role>().is_system)
                    .action(duplicate_role),
                Action::make("toggleActive")
                    .label(|cx: Cx| match cx.record::<Role>().is_active {
                        true => "Deactivate",
                        false => "Activate",
                    })
                    .color(|cx: Cx| match cx.record::<Role>().is_active {
                        true => "danger",
                        false => "success",
                    })
                    .requires_confirmation()
                    .visible_when(|cx: Cx| !cx.record::<Role>().is_full_admin)
                    .action(toggle_active),
                Action::make("delete")
                    .label("Delete")
                    .color("danger")
                    .requires_confirmation()
                    .action(delete_role),
            ]))
    }
}

fn role_form() -> Vec<Component> {
    let is_full_admin = |cx: Cx| cx.find_record::<Role>().is_some_and(|role| role.is_full_admin);

    vec![
        Section::make("Role")
            .schema([
                TextInput::make("name")
                    .required()
                    .max_length(120)
                    .unique(Unique::on::<Role>().filter(|cx| async move { Ok(Role::tenant_id.eq(owner_id(&cx))) })),
                Textarea::make("description").max_length(255).column_span_full(),
                // A full-admin role is always active.
                Toggle::make("is_active").default(true).disabled_when(is_full_admin),
                Toggle::make("is_all_branches")
                    .label("All-Branch Access (role-wide)")
                    .helper_text("Every active holder of this role sees every branch, in addition to whatever is separately granted at the user level."),
            ])
            .columns(2),
        Section::make("Permissions")
            .description("A full-admin role bypasses every permission check, so its grant list is not editable here.")
            .visible_when(move |cx: Cx| !is_full_admin(cx))
            .schema([entitled_permission_picker("permissions", owner_id)
                .helper_text("Permissions this role grants its members, capped at the tenant's entitlement ceiling.")]),
    ]
}

async fn create_role(cx: Cx) -> laravel::Result<()> {
    let tenant = cx.record::<Tenant>();
    let mut data = cx.data().clone();
    let names = take_permissions(&mut data);
    data["is_system"] = false.into();
    data["is_full_admin"] = false.into();

    context::current()
        .run_for_tenant(tenant, async {
            let role = (registry::model(Role::PHP_CLASS)?.create)(data).await?;
            let role = role_of(&role)?;
            role.permissions().sync(permission_ids(&names).await?).await?;
            flush_members(role.id).await?;
            let details = json!({
                "name": role.name,
                "permissions_count": names.len(),
                "permissions": names,
                "via": VIA,
            });
            audit_log::record("role.created", &*role, details).await?;

            Ok::<_, laravel::Error>(())
        })
        .await?;
    succeeded(&cx, "Role created.");

    Ok(())
}

async fn update_role(cx: Cx) -> laravel::Result<()> {
    let row = cx.any_record().ok_or_else(|| laravel::abort(404))?;
    let role = cx.record::<Role>();
    let old = permission_names(&role).await?;
    let mut data = cx.data().clone();
    let new = take_permissions(&mut data);

    context::current()
        .run_for_tenant(business_of(&role).await?, async {
            if role.is_full_admin {
                data["is_active"] = true.into();
            } else if data.at("is_active").is_null() {
                data["is_active"] = role.is_active.into();
            }
            let saved = role_of(&(registry::model(Role::PHP_CLASS)?.update)(row, data).await?)?;
            if !role.is_full_admin {
                saved.permissions().sync(permission_ids(&new).await?).await?;
            }
            flush_members(saved.id).await?;
            let missing_from = |list: &[String], names: &[String]| -> Vec<String> {
                names.iter().filter(|name| !list.contains(name)).cloned().collect()
            };
            let details = json!({
                "added": missing_from(&old, &new),
                "removed": missing_from(&new, &old),
                "via": VIA,
            });
            audit_log::record("role.updated", &*saved, details).await?;

            Ok::<_, laravel::Error>(())
        })
        .await?;
    succeeded(&cx, "Role updated.");

    Ok(())
}

/// A copy with the same permissions, which is never system, full-admin or all-branch: giving that
/// is always a choice of its own.
async fn duplicate_role(cx: Cx) -> laravel::Result<()> {
    let source = cx.record::<Role>();

    let name = context::current()
        .run_for_tenant(business_of(&source).await?, async {
            let copy = create!(Role {
                tenant_id: source.tenant_id,
                name: copy_name(&source.name).await?,
                description: source.description.clone(),
                is_system: false,
                is_full_admin: false,
                is_all_branches: false,
                is_active: source.is_active,
                created_by: source.created_by,
                updated_by: source.updated_by,
            })
            .await?;
            let ids: Vec<u64> = source.permissions().pluck(Permission::id).await?;
            copy.permissions().sync(ids).await?;
            let details = json!({
                "name": copy.name,
                "source": source.name,
                "source_role_id": source.id,
                "via": VIA,
            });
            audit_log::record("role.duplicated", &copy, details).await?;

            Ok::<_, laravel::Error>(copy.name)
        })
        .await?;
    succeeded(&cx, format!("Role duplicated as \"{name}\"."));

    Ok(())
}

async fn toggle_active(cx: Cx) -> laravel::Result<()> {
    let mut role = (*cx.record::<Role>()).clone();

    let is_active = context::current()
        .run_for_tenant(business_of(&role).await?, async {
            let is_active = !role.is_active;
            update!(role { is_active: is_active }).await?;
            flush_members(role.id).await?;
            let details = json!({ "name": role.name, "is_active": role.is_active, "via": VIA });
            audit_log::record("role.toggled_active", &role, details).await?;

            Ok::<_, laravel::Error>(role.is_active)
        })
        .await?;
    succeeded(
        &cx,
        if is_active {
            "Role activated."
        } else {
            "Role deactivated."
        },
    );

    Ok(())
}

async fn delete_role(cx: Cx) -> laravel::Result<()> {
    let mut role = (*cx.record::<Role>()).clone();
    let refused = |title: &str| Notification::make().title(title).danger().send(&cx);

    let deleted = context::current()
        .run_for_tenant(business_of(&role).await?, async {
            if role.is_system {
                refused("A system role cannot be deleted.");

                return Ok::<_, laravel::Error>(false);
            }
            if !members(role.id).await?.is_empty() {
                refused("Cannot delete: role still has members assigned.");

                return Ok(false);
            }
            let details = json!({ "name": role.name, "via": VIA });
            audit_log::record("role.deleted", &role, details).await?;
            role.trash().await?;

            Ok(true)
        })
        .await?;
    if deleted {
        succeeded(&cx, "Role deleted.");
    }

    Ok(())
}

/// The business of a row, which is the one whose list it is.
async fn business_of(role: &Role) -> laravel::Result<Arc<Tenant>> {
    tenant_of(role.tenant_id).await?.ok_or_else(|| laravel::abort(404))
}

fn role_of(record: &Record) -> laravel::Result<Arc<Role>> {
    record.model::<Role>().ok_or_else(|| laravel::abort(404))
}

/// The picker sends `false` in place of an empty list.
fn take_permissions(data: &mut Value) -> Vec<String> {
    let picked = data.as_object_mut().and_then(|data| data.remove("permissions"));

    match picked {
        Some(Value::Array(names)) => names.iter().map(State::text).collect(),
        _ => Vec::new(),
    }
}

async fn permission_names(role: &Role) -> laravel::Result<Vec<String>> {
    role.permissions().pluck(Permission::name).await
}

async fn permission_ids(names: &[String]) -> laravel::Result<Vec<u64>> {
    Permission::scoped()
        .await?
        .filter(Permission::name.is_in(names.to_vec()))
        .pluck(Permission::id)
        .await
}

/// Who holds the role: as their main one, or among several.
async fn members(role_id: u64) -> laravel::Result<Vec<User>> {
    let among_several: Vec<u64> = shared::table("user_roles")
        .filter(col("role_id").eq(role_id))
        .pluck("user_id")
        .await?;

    User::scoped()
        .await?
        .filter(User::role_id.eq(role_id) | User::id.is_in(among_several))
        .get()
        .await
}

async fn flush_members(role_id: u64) -> laravel::Result<()> {
    for user in members(role_id).await? {
        user.flush_permission_cache().await?;
    }

    Ok(())
}

/// "Copy of X", or "Copy of X (2)" and on while that name is taken.
async fn copy_name(name: &str) -> laravel::Result<String> {
    let mut candidate = format!("Copy of {name}");
    let mut number = 1;
    while Role::scoped()
        .await?
        .filter(text::eq("roles.name", &candidate)?)
        .exists()
        .await?
    {
        number += 1;
        candidate = format!("Copy of {name} ({number})");
    }

    Ok(candidate)
}
