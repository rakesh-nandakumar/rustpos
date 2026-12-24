//! The roles that every business starts with: `Database\Seeders\Menu\SystemRoleDefinition`, and
//! `Database\Seeders\PermissionsAndRolesSeeder@seedSystemRoles`, which creates them.

use laravel::model::{create, update};

use super::pivot::Pivot;
use crate::models::{Permission, Role};
use crate::support::exceptions;
use crate::tenancy::Scoped;
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::till_cash;

struct SystemRole {
    name: &'static str,
    description: &'static str,
    is_full_admin: bool,
    grants: Grants,
}

enum Grants {
    /// Every permission, except those that are only ever granted on purpose.
    All,
    /// Modules with their actions.
    Only(&'static [(&'static str, &'static [&'static str])]),
}

/// The permissions that even the full administrator's role doesn't hold until someone grants them.
const OPT_IN: [&str; 2] = [till_cash::PERMISSION, "pos_till_details.access"];

const ROLE_PERMISSIONS: Pivot = Pivot {
    table: "role_permissions",
    owner: "role_id",
    related: "permission_id",
    timestamps: false,
};

const ROLES: &[SystemRole] = &[
    SystemRole {
        name: "Full Administrator",
        description: "Technical support users",
        is_full_admin: true,
        grants: Grants::All,
    },
    SystemRole {
        name: "Manager",
        description: "Operational manager with broad access.",
        is_full_admin: false,
        grants: Grants::Only(&[
            ("dashboard", &["access"]),
            (
                "pos",
                &[
                    "access",
                    "checkout",
                    "stock_withdrawal",
                    "edit_price",
                    "cart_discount",
                    "line_discount",
                    "voucher",
                    "loyalty_redeem",
                    "voucher_encash",
                ],
            ),
            ("pos_stock_withdrawals", &["access"]),
            ("reports_vouchers", &["access", "export"]),
            ("pos_cash_movements", &["access", "create"]),
            (
                "pos_card_machines",
                &["access", "view", "create", "edit", "settle", "adjust", "export"],
            ),
            ("pos_sync_issues", &["access", "resolve", "void"]),
            ("pos_discount_codes", &["access", "create", "reveal", "revoke"]),
            ("approval_passwords", &["access", "create", "edit", "delete"]),
            (
                "site_settings",
                &[
                    "access",
                    "edit_branding",
                    "edit_business_details",
                    "edit_customer_display",
                    "edit_invoice_footer",
                ],
            ),
            (
                "isms_sales_orders",
                &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "update_status",
                    "invoice",
                    "cancel",
                    "discount",
                ],
            ),
            (
                "isms_invoices",
                &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "print",
                    "add_payment",
                    "delete",
                    "update_order_status",
                    "export",
                    "discount",
                ],
            ),
            (
                "isms_ta_invoices",
                &[
                    "access",
                    "view",
                    "view_all",
                    "create",
                    "edit",
                    "print",
                    "add_payment",
                    "delete",
                    "update_order_status",
                    "export",
                    "discount",
                ],
            ),
            ("isms_ta", &["mark_as_ta", "mark_random_as_ta"]),
            (
                "isms_quotations",
                &["access", "view", "create", "edit", "confirm", "invoice", "print"],
            ),
            ("isms_custom_orders", &["access", "view_all"]),
            ("inventory_barcode_labels", &["access", "view", "create", "print"]),
            (
                "isms_stock_transfer",
                &["access", "create", "delete", "outward_external"],
            ),
            ("reports_sales_analytics", &["access", "export"]),
            ("reports_cashier_wise_sales", &["access", "export"]),
            ("reports_payment_method", &["access", "export"]),
            ("reports_item_discount_wise_sales", &["access", "export"]),
            ("reports_unlisted_sales", &["access", "export"]),
            ("reports_employee_kpi", &["access", "export"]),
            ("reports_purchases", &["access", "export"]),
            ("reports_inventory", &["access", "export"]),
            ("reports_stock_reorder", &["access", "export"]),
            ("reports_expiry", &["access", "export"]),
            ("reports_suppliers", &["access", "export"]),
            ("analysis_sales", &["access"]),
            ("analysis_product_movement", &["access"]),
            ("analysis_outstanding", &["access"]),
        ]),
    },
    SystemRole {
        name: "Auditor",
        description: "Read-only access to reports and audit logs.",
        is_full_admin: false,
        grants: Grants::Only(&[
            ("dashboard", &["access"]),
            ("reports_sales_analytics", &["access", "export"]),
            ("reports_cashier_wise_sales", &["access", "export"]),
            ("reports_payment_method", &["access", "export"]),
            ("reports_item_discount_wise_sales", &["access", "export"]),
            ("reports_unlisted_sales", &["access", "export"]),
            ("reports_employee_kpi", &["access", "export"]),
            ("reports_purchases", &["access", "export"]),
            ("reports_inventory", &["access", "export"]),
            ("reports_stock_reorder", &["access", "export"]),
            ("reports_expiry", &["access", "export"]),
            ("reports_invoices", &["access", "export"]),
            ("reports_payments", &["access", "export"]),
            ("reports_customers", &["access", "export"]),
            ("reports_suppliers", &["access", "export"]),
            ("reports_invoice_operations_audit", &["access", "export"]),
            ("analysis_sales", &["access"]),
            ("analysis_product_movement", &["access"]),
            ("analysis_outstanding", &["access"]),
            ("audit_logs", &["access", "view", "export"]),
        ]),
    },
    SystemRole {
        name: "Sales Person",
        description: "Field sales representative — Sales Orders workflow only (mobile).",
        is_full_admin: false,
        grants: Grants::Only(&[
            (
                "isms_sales_orders",
                &["access", "view", "create", "edit", "update_status"],
            ),
            ("isms_custom_orders", &["access"]),
            ("isms_customers", &["access", "view", "create", "edit"]),
            ("isms_invoices", &["access", "view", "create", "add_payment", "print"]),
            (
                "isms_ta_invoices",
                &["access", "view", "create", "add_payment", "print"],
            ),
            ("isms_ta", &["mark_as_ta", "mark_random_as_ta"]),
            ("isms_quotations", &["access", "view", "create", "edit", "print"]),
        ]),
    },
];

/// Creates the current business's system roles, or puts them back as they were defined.
pub async fn seed() -> laravel::Result<()> {
    for definition in ROLES {
        let role = role(definition).await?;

        let ids = match definition.grants {
            Grants::All => {
                let names = Permission::scoped()
                    .await?
                    .filter(Permission::name.is_not_in(OPT_IN.map(str::to_owned)))
                    .pluck(Permission::name)
                    .await?;

                ids_of(names).await?
            }
            Grants::Only(modules) => {
                let names = modules
                    .iter()
                    .flat_map(|(module, actions)| actions.iter().map(move |action| format!("{module}.{action}")))
                    .collect();

                known_ids(definition.name, names).await?
            }
        };
        ROLE_PERMISSIONS.sync(role.id, &ids).await?;
    }

    Ok(())
}

/// The role as defined. A deleted one still holds its name, so it's restored.
async fn role(definition: &SystemRole) -> laravel::Result<Role> {
    let found = Role::with_trashed()
        .await?
        .filter(Role::name.eq(definition.name))
        .first()
        .await?;
    let Some(mut role) = found else {
        return create!(Role {
            name: definition.name,
            description: definition.description,
            is_system: true,
            is_full_admin: definition.is_full_admin,
            is_active: true,
        })
        .await;
    };

    if role.is_trashed() {
        role.restore().await?;
    }
    update!(role {
        description: definition.description,
        is_system: true,
        is_full_admin: definition.is_full_admin,
        is_active: true,
    })
    .await?;

    Ok(role)
}

async fn ids_of(names: Vec<String>) -> laravel::Result<Vec<u64>> {
    Permission::scoped()
        .await?
        .filter(Permission::name.is_in(names))
        .pluck(Permission::id)
        .await
}

async fn known_ids(role: &str, names: Vec<String>) -> laravel::Result<Vec<u64>> {
    let known = Permission::scoped()
        .await?
        .filter(Permission::name.is_in(names.clone()))
        .pluck(Permission::name)
        .await?;
    let missing: Vec<String> = names.iter().filter(|name| !known.contains(name)).cloned().collect();
    if !missing.is_empty() {
        return Err(exceptions::runtime(format!(
            "System role '{role}' references unknown permissions: {}. Check MenuDefinition module_keys against \
             SystemRoleDefinition.",
            missing.join(", ")
        )));
    }

    ids_of(names).await
}
