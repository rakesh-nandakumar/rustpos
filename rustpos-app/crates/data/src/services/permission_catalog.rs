//! `App\Services\PermissionCatalog`: the section → module → actions permission matrix of the menu
//! definition. The role and user editors and the landlord's entitlement editor all show this one.

use serde::{Deserialize, Serialize};

use crate::models::User;
use crate::models::central::Tenant;
use crate::support::menu_definition;
use crate::tenancy::context;

/// A section of the matrix, such as "Sales".
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Section {
    pub section: String,
    pub icon: Option<String>,
    pub modules: Vec<Module>,
}

/// A row of the matrix: a menu, with the actions of its permission module.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Module {
    pub key: String,
    pub label: String,
    pub icon: Option<String>,
    /// The other menus that these same permissions open.
    pub shared_with: Vec<String>,
    pub actions: Vec<String>,
}

impl Module {
    /// The names of its permissions, such as `isms_invoices.create`.
    pub fn permission_names(&self) -> impl Iterator<Item = String> {
        self.actions.iter().map(|action| format!("{}.{action}", self.key))
    }
}

/// The matrix, limited to the permissions in `limit_to`, if any. Modules and sections left with
/// no actions drop out.
///
/// It reads the shipped definition, so an older `menu_items` snapshot can't hide or mislabel
/// current menus in the permission editors.
pub fn matrix(limit_to: Option<&[String]>) -> Vec<Section> {
    let allowed = |name: &str| limit_to.is_none_or(|names| names.iter().any(|allowed| allowed == name));

    menu_definition::permission_tree()
        .into_iter()
        .map(|section| Section {
            section: section.name.to_owned(),
            icon: section.icon.map(str::to_owned),
            modules: section
                .children
                .into_iter()
                .filter_map(|node| {
                    let key = node.module_key?;
                    let actions: Vec<String> = node
                        .actions
                        .iter()
                        .filter(|action| allowed(&format!("{key}.{action}")))
                        .map(|action| (*action).to_owned())
                        .collect();

                    (!actions.is_empty()).then(|| Module {
                        key: key.to_owned(),
                        label: node.name.to_owned(),
                        icon: node.icon.map(str::to_owned),
                        shared_with: node.shared_with.into_iter().map(str::to_owned).collect(),
                        actions,
                    })
                })
                .collect(),
        })
        .filter(|section| !section.modules.is_empty())
        .collect()
}

/// The matrix as the acting user's editor shows it: capped by the tenant's entitlement ceiling.
///
/// A permission the landlord has not entitled the tenant to is refused by
/// [`User::has_permission_to`] for everyone in that tenant, full admins included, so offering it
/// in an editor would advertise access that can never take effect. A tenant with no entitlement
/// rows has no ceiling, and sees the whole catalog.
///
/// It is deliberately not capped by what the acting administrator holds: they must still be able
/// to see and revoke a permission they cannot grant. That direction is guarded when saving.
///
/// `tenant_id` names the tenant for an editor outside that tenant's own panel, such as the central
/// one. It defaults to the signed-in user's tenant.
pub async fn entitled_matrix(tenant_id: Option<u64>) -> laravel::Result<Vec<Section>> {
    let tenant_id = tenant_id.or_else(|| context::current().user().map(|user| user.tenant_id));

    Ok(matrix(ceiling(tenant_id).await?.as_deref()))
}

/// The permissions an actor may grant in a tenant's role or user editor, capped by the tenant's
/// entitlement ceiling. `None` is no limit: a full admin of a tenant with no ceiling.
pub async fn grantable_for(actor: Option<&User>) -> laravel::Result<Option<Vec<String>>> {
    let Some(actor) = actor else {
        return Ok(Some(Vec::new()));
    };
    let ceiling = ceiling(Some(actor.tenant_id)).await?;
    if actor.is_full_admin().await? {
        return Ok(ceiling);
    }

    let mut names = actor.cached_permission_names().await?.to_vec();
    if let Some(ceiling) = ceiling {
        names.retain(|name| ceiling.contains(name));
    }

    Ok(Some(names))
}

/// The tenant's entitled permission names, or `None` when it has no ceiling.
async fn ceiling(tenant_id: Option<u64>) -> laravel::Result<Option<Vec<String>>> {
    let Some(tenant_id) = tenant_id.filter(|id| *id != 0) else {
        return Ok(None);
    };
    let names = Tenant::entitled_permission_names_for(tenant_id).await?;

    Ok((!names.is_empty()).then_some(names))
}

/// Every permission name, with its label "Section / Module — action", for a checkbox list.
///
/// Menus that share a module share its names. As in PHP's array, such a name keeps its first
/// place and takes the last menu's label.
pub fn labelled_options() -> Vec<(String, String)> {
    let mut options: Vec<(String, String)> = Vec::new();
    for section in matrix(None) {
        for module in &section.modules {
            for (name, action) in module.permission_names().zip(&module.actions) {
                let label = format!("{} / {} — {action}", section.section, module.label);
                match options.iter_mut().find(|(known, _)| *known == name) {
                    Some(option) => option.1 = label,
                    None => options.push((name, label)),
                }
            }
        }
    }

    options
}

/// Every permission name the platform knows about.
pub fn all_permission_names() -> Vec<String> {
    labelled_options().into_iter().map(|(name, _)| name).collect()
}
