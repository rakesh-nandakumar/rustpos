//! What a user may do and where: their roles, the exceptions to those roles, and the branches and
//! tills that they work at. `UserResource::applyRolesAndOverrides`, with the state of
//! `PermissionOverridePicker` that it saves.

use std::collections::{HashMap, HashSet};

use laravel::db::{col, values};
use serde::Serialize;
use serde_json::Value;

use crate::models::{Permission, User};
use crate::support::{clock, shared};
use crate::tenancy::context;
use crate::tenancy::scope::Scoped;
use crate::tenants::pivot::Pivot;

const ROLES: Pivot = Pivot {
    table: "user_roles",
    owner: "user_id",
    related: "role_id",
    timestamps: true,
};

const BRANCHES: Pivot = Pivot {
    table: "user_warehouse_access",
    owner: "user_id",
    related: "warehouse_id",
    timestamps: false,
};

const TILLS: Pivot = Pivot {
    table: "user_till_access",
    owner: "user_id",
    related: "till_id",
    timestamps: false,
};

/// A user's own exceptions to what their roles grant: the state of `PermissionOverridePicker`.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Overrides {
    pub grant: Vec<String>,
    pub revoke: Vec<String>,
}

impl Overrides {
    /// `PermissionOverridePicker::normalize($state)`: the browser sends `false` for a group with
    /// nothing ticked. A permission in both lists is revoked, which hands out less access.
    pub fn of(state: &Value) -> Self {
        let revoke = names(&state["revoke"]);
        let mut grant = names(&state["grant"]);
        grant.retain(|name| !revoke.contains(name));

        Self { grant, revoke }
    }
}

fn names(list: &Value) -> Vec<String> {
    let values: Vec<&Value> = match list {
        Value::Array(values) => values.iter().collect(),
        Value::Object(values) => values.values().collect(),
        _ => Vec::new(),
    };
    let mut seen = HashSet::new();

    values
        .into_iter()
        .filter_map(Value::as_str)
        .filter(|name| seen.insert(*name))
        .map(str::to_owned)
        .collect()
}

/// `$user->warehouses()->sync($ids)`.
pub async fn sync_branches(user: &User, branch_ids: &[u64]) -> laravel::Result<()> {
    BRANCHES.sync(user.id, branch_ids).await
}

/// `$user->tills()->sync($ids)`.
pub async fn sync_tills(user: &User, till_ids: &[u64]) -> laravel::Result<()> {
    TILLS.sync(user.id, till_ids).await
}

/// Gives the user exactly these roles, and stores the exceptions to them as they are: a permission
/// in neither list follows the roles, now and after any later change to them.
///
/// An exception that doesn't change keeps who first set it and when. Without a `grantor_id` a new
/// one gets the id of whoever is signed in, as in PHP, even when that is an operator of Master
/// Control, whose id isn't a user's.
pub async fn apply_roles_and_overrides(
    user: &User,
    role_ids: &[u64],
    overrides: &Overrides,
    grantor_id: Option<u64>,
) -> laravel::Result<()> {
    ROLES.sync(user.id, role_ids).await?;

    let grantor_id = grantor_id.or_else(|| context::current().user_id());
    let wanted = wanted_overrides(overrides).await?;
    let rows = shared::table("user_permission_overrides").filter(col("user_id").eq(user.id));
    let stored: HashMap<u64, String> = rows
        .clone()
        .select(["permission_id", "type"])
        .get::<(u64, String)>()
        .await?
        .into_iter()
        .collect();

    let kept: HashSet<u64> = wanted.iter().map(|(id, _)| *id).collect();
    let removed: Vec<u64> = stored.keys().copied().filter(|id| !kept.contains(id)).collect();
    if !removed.is_empty() {
        rows.clone()
            .filter(col("permission_id").is_in(removed))
            .delete()
            .await?;
    }
    for (permission_id, kind) in wanted {
        let details = values! { r#type: kind, granted_by: grantor_id, granted_at: clock::now() };
        match stored.get(&permission_id) {
            Some(stored) if stored == kind => {}
            Some(_) => {
                rows.clone()
                    .filter(col("permission_id").eq(permission_id))
                    .update(details)
                    .await?;
            }
            None => {
                let row = details.set("user_id", user.id).set("permission_id", permission_id);
                shared::table("user_permission_overrides").insert(row).await?;
            }
        }
    }

    user.flush_permission_cache().await
}

/// The permission ids with how they are stored. A name that no permission has is left out.
async fn wanted_overrides(overrides: &Overrides) -> laravel::Result<Vec<(u64, &'static str)>> {
    let names: Vec<String> = overrides.grant.iter().chain(&overrides.revoke).cloned().collect();
    let ids: HashMap<String, u64> = Permission::scoped()
        .await?
        .filter(Permission::name.is_in(names))
        .get()
        .await?
        .into_iter()
        .map(|permission| (permission.name, permission.id))
        .collect();
    let stored_as = |names: &[String], kind| -> Vec<(u64, &'static str)> {
        names
            .iter()
            .filter_map(|name| ids.get(name).map(|id| (*id, kind)))
            .collect()
    };

    Ok([
        stored_as(&overrides.grant, "allow"),
        stored_as(&overrides.revoke, "deny"),
    ]
    .concat())
}
