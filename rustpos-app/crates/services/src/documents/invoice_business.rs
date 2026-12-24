//! Port of `App\Support\Invoice\InvoiceBusiness`: the landlord-managed identity printed on every
//! invoice.

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::models::central::{Tenant, TenantSetting};
use crate::storage::tenant_storage;
use crate::tenancy::Scoped;

/// A branch row of the letterhead.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct BranchRow {
    pub label: Option<String>,
    pub address: Option<String>,
    pub phone: Option<String>,
}

/// A label and its value, as the letterhead lists them.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct LabelValue {
    pub label: String,
    pub value: String,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct InvoiceBusiness {
    pub name: Option<String>,
    pub logo: Option<String>,
    pub address: Option<String>,
    pub phone: Option<String>,
    pub email: Option<String>,
    pub website: Option<String>,
    pub registration_no: Option<String>,
    pub tax_registration_no: Option<String>,
    pub tin: Option<String>,
    pub description: Option<String>,
    pub branches: Vec<BranchRow>,
    pub vat_enabled: bool,
    pub footer_note: Option<String>,
}

fn clean(value: &Value) -> Option<String> {
    let value = value.as_str()?.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']);

    (!value.is_empty()).then(|| value.to_owned())
}

/// PHP's `(bool) $value`.
fn truthy(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_f64() != Some(0.0),
        Value::String(text) => !text.is_empty() && text != "0",
        Value::Array(items) => !items.is_empty(),
        Value::Object(map) => !map.is_empty(),
    }
}

/// Build from the nested settings shape, or from live form state with the same keys.
pub fn from_settings(settings: &Value) -> InvoiceBusiness {
    let invoice = &settings["invoice"];
    let branding = &settings["branding"];

    InvoiceBusiness {
        name: clean(&invoice["business_name"]),
        // Falls back to the branding logo so it's only uploaded once.
        logo: clean(&invoice["business_logo"]).or_else(|| clean(&branding["logo_url"])),
        address: clean(&invoice["business_address"]),
        phone: clean(&invoice["business_phone"]),
        email: clean(&invoice["business_email"]),
        website: clean(&invoice["business_website"]),
        registration_no: clean(&invoice["business_registration_no"]),
        tax_registration_no: clean(&invoice["tax_registration_no"]),
        tin: clean(&invoice["tin"]),
        description: clean(&invoice["business_description"]),
        branches: TenantSetting::normalize_branches(&invoice["branches"])
            .into_iter()
            .map(|row| BranchRow {
                label: row.label,
                address: row.address,
                phone: row.phone,
            })
            .collect(),
        vat_enabled: truthy(&invoice["vat_enabled"]),
        footer_note: clean(&invoice["invoice_note"]),
    }
}

/// The tenant's saved identity, with each logo turned into a URL.
pub async fn for_tenant(tenant: Option<&Tenant>) -> laravel::Result<InvoiceBusiness> {
    let row = match tenant {
        Some(tenant) => {
            TenantSetting::unscoped()
                .filter(TenantSetting::tenant_id.eq(tenant.id))
                .first()
                .await?
        }
        None => None,
    };
    let mut settings = row.map_or_else(|| json!({}), |row| json!(row.to_nested()));

    for (section, key) in [("invoice", "business_logo"), ("branding", "logo_url")] {
        if let Some(value) = settings.get_mut(section).and_then(|section| section.get_mut(key))
            && !value.is_null()
        {
            *value = json!(tenant_storage::resolve_url(value.as_str(), tenant).await?);
        }
    }

    Ok(from_settings(&settings))
}

impl InvoiceBusiness {
    /// The name on the letterhead, even before the landlord fills one in.
    pub fn display_name(&self, fallback: Option<&str>) -> String {
        self.name
            .clone()
            .or_else(|| fallback.and_then(|text| clean(&json!(text))))
            .unwrap_or_else(|| "Your business name".into())
    }

    /// The single letter used when no logo has been uploaded.
    pub fn monogram(&self, fallback: Option<&str>) -> String {
        self.display_name(fallback)
            .chars()
            .take(1)
            .flat_map(char::to_uppercase)
            .collect()
    }

    pub fn registration_lines(&self) -> Vec<LabelValue> {
        let vat = self.tax_registration_no.as_ref().filter(|_| self.vat_enabled);

        labelled([
            ("Reg. No", self.registration_no.as_ref()),
            ("TIN", self.tin.as_ref()),
            ("VAT No", vat),
        ])
    }

    pub fn contact_lines(&self) -> Vec<LabelValue> {
        labelled([
            ("Tel", self.phone.as_ref()),
            ("Email", self.email.as_ref()),
            ("Web", self.website.as_ref()),
        ])
    }
}

fn labelled(lines: [(&str, Option<&String>); 3]) -> Vec<LabelValue> {
    lines
        .into_iter()
        .filter_map(|(label, value)| {
            Some(LabelValue {
                label: label.into(),
                value: value?.clone(),
            })
        })
        .collect()
}
