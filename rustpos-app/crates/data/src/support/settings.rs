//! The sections of a tenant's settings: the arrays that `App\Models\Central\TenantSetting` builds
//! from its columns, with the same keys.

use serde::{Deserialize, Serialize};

/// A tenant's settings in the nested shape that the settings form and the prints use.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct NestedSettings {
    pub branding: BrandingSection,
    pub invoice: InvoiceSection,
    pub locale: LocaleSection,
    pub theme: ThemeSection,
    pub pos: PosSection,
    pub sales_order: SalesOrderSection,
    pub inventory: InventorySection,
    pub ai: AiSection,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct BrandingSection {
    pub app_name: Option<String>,
    pub logo_url: Option<String>,
    pub login_heading: Option<String>,
    pub login_subtitle: Option<String>,
    pub panel_color: Option<String>,
    pub logo_backdrop: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct InvoiceSection {
    pub business_name: Option<String>,
    pub business_logo: Option<String>,
    pub business_address: Option<String>,
    pub business_phone: Option<String>,
    pub business_email: Option<String>,
    pub business_website: Option<String>,
    pub business_registration_no: Option<String>,
    pub tax_registration_no: Option<String>,
    pub tin: Option<String>,
    pub business_description: Option<String>,
    pub branches: Vec<InvoiceBranch>,
    pub vat_enabled: bool,
    pub invoice_note: Option<String>,
    pub template: String,
}

/// A branch printed on every invoice. At least one of the three is filled in.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct InvoiceBranch {
    pub label: Option<String>,
    pub address: Option<String>,
    pub phone: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct LocaleSection {
    pub currency: Option<String>,
    pub currency_symbol: Option<String>,
    pub locale: Option<String>,
    pub timezone: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct ThemeSection {
    pub preset: Option<String>,
    pub font_body: Option<String>,
    pub font_heading: Option<String>,
    pub radius: Option<String>,
    pub scale: Option<String>,
}

/// The till's settings. The last three are `None` where PHP's array has no such key:
/// `posSection()` leaves out both `show_` keys, and `toNestedArray()` the time.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct PosSection {
    pub walkin_only: bool,
    pub credit_sales_enabled: bool,
    pub amend_window_minutes: i64,
    pub allow_amend: bool,
    pub loyalty_enabled: bool,
    pub vouchers_enabled: bool,
    pub unlisted_items_enabled: bool,
    pub employee_commission_enabled: bool,
    pub employee_commission_given: bool,
    /// Percent of each sale: 0.05 is 0.05%.
    pub employee_commission_rate: f64,
    pub customer_display_enabled: bool,
    pub customer_display_numpad_enabled: bool,
    pub customer_display_media_url: Option<String>,
    pub free_lot_selection: bool,
    /// A key of [`TenantSetting::POS_LAYOUTS`](crate::models::central::TenantSetting::POS_LAYOUTS).
    pub default_layout: &'static str,
    pub checkout_keypad: bool,
    pub require_cash_received_confirmation: bool,
    pub approval_passwords_enabled: bool,
    pub allow_negative_stock: bool,
    pub discount_limits_enabled: bool,
    pub cashier_discount_share: f64,
    pub default_product_attributes: Vec<DefaultAttribute>,
    pub line_amount_changes_quantity: bool,
    pub steady_cash_float: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub show_discount_details: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub show_extended_close_report: Option<bool>,
    /// When the default layout last changed, as a Unix timestamp.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub default_layout_set_at: Option<i64>,
}

/// An attribute that every new product starts with.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct DefaultAttribute {
    pub key: String,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct SalesOrderSection {
    pub deadline_warning_days: i64,
    pub auto_invoice: bool,
    pub whatsapp_target: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct InventorySection {
    pub tracking_mode: String,
    pub cost_tracking_mode: String,
    pub cost_price_mode: &'static str,
    pub free_goods_allocation: &'static str,
    pub allowed_modes: Vec<String>,
}

/// `TenantSetting::INVENTORY_DEFAULTS`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct InventoryDefaults {
    pub cost_price_mode: &'static str,
    pub free_goods_allocation: &'static str,
    pub tracking_mode: &'static str,
    pub allowed_modes: &'static [&'static str],
}

/// What the order recommendations calculate with.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct AiSection {
    pub recommendations_enabled: bool,
    pub default_lead_time_days: i64,
    pub safety_stock_days: i64,
    pub order_cover_days: i64,
    pub velocity_window_days: i64,
    pub slow_moving_days: i64,
}
