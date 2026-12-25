//! `App\Filament\Forms\Components\PermissionPicker`: the permissions by menu section, to tick. Its
//! state is a list of names such as `isms_invoices.create`. Next to it is
//! `PermissionOverridePicker`, whose state is one user's exceptions to their roles.

use admin::prelude::*;
use laravel::db::col;

use crate::models::{Permission, Role};
use crate::services::permission_catalog;
use crate::services::user_access::Overrides;
use crate::support::shared;

/// The picker with the whole catalogue, for the landlord, who sets the most that a business can
/// grant.
pub fn permission_picker(name: &str) -> Component {
    picker(name).view_data(|_: Cx| json!({ "groups": permission_catalog::matrix(None) }))
}

/// `->limitedToTenantEntitlement()->tenantId(..)`: only what that business is entitled to.
pub fn entitled_permission_picker(name: &str, tenant_id: fn(&Cx) -> u64) -> Component {
    picker(name).view_data(move |cx: Cx| async move {
        let groups = permission_catalog::entitled_matrix(Some(tenant_id(&cx))).await?;

        Ok(json!({ "groups": groups }))
    })
}

fn picker(name: &str) -> Component {
    ViewField::make(name)
        .view("filament.forms.permission-picker")
        .column_span_full()
        .multiple()
        .in_values(|_: Cx| permission_catalog::all_permission_names())
}

/// `PermissionOverridePicker`: `{"grant": [..], "revoke": [..]}`. A permission in neither list
/// follows the user's roles, which `roles_field` next to it has. Only what the business is entitled
/// to is listed, since a permission past that has no effect on anyone in it.
pub fn permission_override_picker(name: &str, roles_field: &'static str, tenant_id: fn(&Cx) -> u64) -> Component {
    ViewField::make(name)
        .view("filament.forms.permission-override-picker")
        .column_span_full()
        .default(json!({ "grant": [], "revoke": [] }))
        .format_state_using(|cx: Cx| json!(Overrides::of(&cx.state())))
        .dehydrate_state_using(|cx: Cx| json!(Overrides::of(&cx.state())))
        .view_data(move |cx: Cx| async move {
            Ok(json!({
                "groups": permission_catalog::entitled_matrix(Some(tenant_id(&cx))).await?,
                "inherited": granted_by(&cx.get(roles_field)).await?,
                "overrides": Overrides::of(&cx.state()),
            }))
        })
        .rule(|cx| async move {
            let known = permission_catalog::all_permission_names();
            let Overrides { grant, revoke } = Overrides::of(&cx.state());

            Ok(grant
                .iter()
                .chain(&revoke)
                .find(|name| !known.contains(name))
                .map(|name| format!("\"{name}\" is not a permission this system defines.")))
        })
}

/// What the chosen roles grant, as far as they are active.
async fn granted_by(role_ids: &Value) -> laravel::Result<Vec<String>> {
    let ids: Vec<u64> = role_ids
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(State::id)
        .collect();
    let active = Role::scoped()
        .await?
        .filter(Role::id.is_in(ids))
        .filter(Role::is_active.eq(true))
        .pluck(Role::id)
        .await?;
    let granted = shared::table("role_permissions")
        .filter(col("role_id").is_in(active))
        .select(["permission_id"]);

    Permission::scoped()
        .await?
        .filter(Permission::id.is_in(granted))
        .pluck(Permission::name)
        .await
}
