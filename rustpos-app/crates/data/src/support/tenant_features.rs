//! `App\Support\TenantFeatures`: the features that Master Control switches on and off for each
//! tenant, on its Entitlements tab.
//!
//! They are settings, not entitlements: a tenant without entitlements can use everything, so a
//! feature that is off would come back on for it.

use serde_json::{Map, Value, json};

use super::json as php_json;
use crate::models::central::TenantSetting;

#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Serialize)]
pub struct TenantFeature {
    #[serde(skip)]
    pub key: &'static str,
    /// Where the switch is stored: a section of the settings, and a key in it.
    pub section: &'static str,
    pub setting: &'static str,
    pub label: &'static str,
    pub hint: &'static str,
    /// The features it needs. The screen shows it indented under the first of them.
    #[serde(skip_serializing_if = "<[_]>::is_empty")]
    pub needs: &'static [&'static str],
}

/// `all()`, in the order the screen lists them.
pub const ALL: &[TenantFeature] = &[
    TenantFeature {
        key: "loyalty",
        section: "pos",
        setting: "loyalty_enabled",
        label: "Loyalty programs",
        hint: "Points earning, redemption and balances. Off hides loyalty at the till and stops the loyalty engine.",
        needs: &[],
    },
    TenantFeature {
        key: "vouchers",
        section: "pos",
        setting: "vouchers_enabled",
        label: "Vouchers & promotions",
        hint: "Voucher codes and promotional discounts. Off removes the voucher field at checkout and rejects every code.",
        needs: &[],
    },
    TenantFeature {
        key: "employee_commission",
        section: "pos",
        setting: "employee_commission_enabled",
        label: "Employee commission",
        hint: "Employees picked at checkout share sale points and commission. The business sets the rate in HRIS → Employee Master.",
        needs: &[],
    },
    TenantFeature {
        key: "customer_display",
        section: "pos",
        setting: "customer_display_enabled",
        label: "Customer display",
        hint: "A second screen facing the shopper, opened from the POS toolbar.",
        needs: &[],
    },
    TenantFeature {
        key: "customer_display_numpad",
        section: "pos",
        setting: "customer_display_numpad_enabled",
        label: "Customer number pad",
        hint: "The shopper types their loyalty phone number on the display. Needs Customer display and Loyalty programs.",
        needs: &["customer_display", "loyalty"],
    },
    TenantFeature {
        key: "walkin_only",
        section: "pos",
        setting: "walkin_only",
        label: "Walk-in only",
        hint: "No customer accounts anywhere, so no credit notes or credit sales.",
        needs: &[],
    },
    TenantFeature {
        key: "credit_sales",
        section: "pos",
        setting: "credit_sales_enabled",
        label: "Credit sales",
        hint: "A sale to a registered customer may leave a balance on their account, within their credit limit. No effect while Walk-in only is on.",
        needs: &[],
    },
    TenantFeature {
        key: "unlisted_items",
        section: "pos",
        setting: "unlisted_items_enabled",
        label: "Unlisted items",
        hint: "Sell a typed-in line for goods not in the system yet. It moves no stock and must be reconciled later.",
        needs: &[],
    },
    TenantFeature {
        key: "negative_stock",
        section: "pos",
        setting: "allow_negative_stock",
        label: "Allow negative stock",
        hint: "Sales and sales-order invoices go ahead when stock is short; the shortfall is recorded as negative stock.",
        needs: &[],
    },
    TenantFeature {
        key: "approval_passwords",
        section: "pos",
        setting: "approval_passwords_enabled",
        label: "Approval passwords",
        hint: "Managers approve restricted till and GRN steps with their own password. Create an Administrator password before switching this on.",
        needs: &[],
    },
    TenantFeature {
        key: "extended_close_report",
        section: "pos",
        setting: "show_extended_close_report",
        label: "Extended close report",
        hint: "Adds more detail to the till close report.",
        needs: &[],
    },
    TenantFeature {
        key: "steady_cash_float",
        section: "pos",
        setting: "steady_cash_float",
        label: "Steady cash float",
        hint: "Tills open on the amount they were last opened with. Closing only asks to confirm: no cash count, no figures and no till summary.",
        needs: &[],
    },
    TenantFeature {
        key: "ai_recommendations",
        section: "ai",
        setting: "recommendations_enabled",
        label: "Vellix AI recommendations",
        hint: "AI order suggestions on purchase orders, the AI Recommendations hub and the dashboard widget.",
        needs: &[],
    },
];

/// Which features are on, by key.
pub fn values_for(settings: Option<&TenantSetting>) -> Vec<(&'static str, bool)> {
    let sections = match settings {
        Some(settings) => json!({ "pos": settings.setting("pos"), "ai": settings.setting("ai") }),
        None => json!({ "pos": TenantSetting::POS_DEFAULTS, "ai": TenantSetting::AI_DEFAULTS }),
    };

    ALL.iter()
        .map(|feature| {
            (
                feature.key,
                php_json::truthy(&sections[feature.section][feature.setting]),
            )
        })
        .collect()
}

/// The sent features as settings by section, for `tenant_settings_writer::write`.
pub fn to_sections(values: &Map<String, Value>) -> Map<String, Value> {
    let mut sections = Map::new();
    for feature in ALL {
        if let Some(value) = values.get(feature.key) {
            let section = sections.entry(feature.section).or_insert_with(|| json!({}));
            section[feature.setting] = json!(php_json::truthy(value));
        }
    }

    sections
}
