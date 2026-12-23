//! `App\Services\TenantSettingsWriter`: the one way a settings screen writes a tenant's settings,
//! so that a value is cleaned the same way whichever screen it was changed on.

use data::models::central::{Tenant, TenantSetting};
use data::models::reference::Currency;
use data::services::product_tracking_settings::{self, MODE_FLEXIBLE, PROFILES};
use data::services::{grn_discount_calculator, price_settings};
use data::support::{exceptions, json as php_json, mixed, php, shared};
use data::tenancy::Scoped;
use laravel::model::create;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value, json};

const ATTRIBUTES_FIELD: &str = "data.settings.pos.default_product_attributes";

/// Writes some keys of a section, such as `loyalty_enabled` of `pos`. Everything else in the
/// section stays as it is.
///
/// The given keys are still cleaned against the whole section as stored: a "Custom" tracking mode
/// with no tracking types left is refused even when only the mode was sent.
pub async fn write(tenant: &Tenant, section: &str, values: &Map<String, Value>) -> laravel::Result<()> {
    if values.is_empty() {
        return Ok(());
    }

    let stored = settings_row(tenant).await?;
    let mut merged = match stored.as_ref().map(|settings| settings.setting(section)) {
        Some(Value::Object(section)) => section,
        _ => Map::new(),
    };
    merged.extend(values.clone());

    let merged = match section {
        "pos" => clean_pos(merged)?,
        "inventory" => clean_inventory(&merged)?,
        "locale" => {
            let symbol = currency_symbol_for(merged.get("currency").unwrap_or(&Value::Null)).await?;
            merged.insert("currency_symbol".to_owned(), json!(symbol));
            merged
        }
        _ => merged,
    };

    let currency_sent = section == "locale" && values.contains_key("currency");
    let changed: Map<String, Value> = merged
        .into_iter()
        .filter(|(key, _)| values.contains_key(key) || (currency_sent && key == "currency_symbol"))
        .collect();
    let mut nested = Map::new();
    nested.insert(section.to_owned(), Value::Object(changed));
    let flat = TenantSetting::flatten(&nested);

    shared::transaction(async |_| {
        let mut settings = match settings_row(tenant).await? {
            Some(settings) => settings,
            None => create!(TenantSetting { tenant_id: tenant.id }).await?,
        };

        settings.fill(&flat).await
    })
    .await?;

    tenant.flush_entitlement_cache().await
}

/// Read from the database: what the request remembers may predate a save made a moment ago.
async fn settings_row(tenant: &Tenant) -> laravel::Result<Option<TenantSetting>> {
    TenantSetting::scoped()
        .await?
        .filter(TenantSetting::tenant_id.eq(tenant.id))
        .first()
        .await
}

/// The Inventory section as it is stored: a known mode and, for "Custom", at least one known
/// tracking shape. A tenant that offers none could not create a single product.
pub fn clean_inventory(data: &Map<String, Value>) -> laravel::Result<Map<String, Value>> {
    let get = |key: &str| data.get(key).unwrap_or(&Value::Null);
    let defaults = TenantSetting::INVENTORY_DEFAULTS;

    let mode = mixed::text(get("tracking_mode"));
    let mode = product_tracking_settings::OPTIONS
        .iter()
        .map(|option| option.mode)
        .find(|known| *known == mode)
        .unwrap_or(defaults.tracking_mode);

    let sent: Vec<String> = match get("allowed_modes") {
        Value::Null => Vec::new(),
        modes => php_json::values(modes)
            .unwrap_or_else(|| vec![modes])
            .into_iter()
            .map(mixed::text)
            .collect(),
    };
    let allowed: Vec<&str> = PROFILES
        .into_iter()
        .filter(|profile| sent.iter().any(|mode| mode == profile))
        .collect();
    if mode == MODE_FLEXIBLE && allowed.is_empty() {
        return Err(exceptions::invalid(
            "data.settings.inventory.allowed_modes",
            "Tick at least one tracking type to offer.",
        ));
    }

    let allowed = if allowed.is_empty() { defaults.allowed_modes } else { &allowed };
    let cost_tracking = get("cost_tracking_mode").as_str().unwrap_or_default();
    let cost_tracking = ["disabled", "optional", "required"]
        .into_iter()
        .find(|known| *known == cost_tracking)
        .unwrap_or("optional");
    let cleaned = json!({
        "tracking_mode": mode,
        "cost_tracking_mode": cost_tracking,
        "cost_price_mode": price_settings::cost_mode(get("cost_price_mode").as_str()),
        "free_goods_allocation": grn_discount_calculator::free_goods_method(get("free_goods_allocation").as_str()),
        "allowed_modes": allowed,
    });

    Ok(match cleaned {
        Value::Object(cleaned) => cleaned,
        _ => Map::new(),
    })
}

/// The POS section as it is stored: a layout that the terminal knows, a cashier share and a
/// commission rate that are percentages, and a name for every default product attribute.
pub fn clean_pos(mut data: Map<String, Value>) -> laravel::Result<Map<String, Value>> {
    let layout = TenantSetting::pos_layout(data.get("default_layout").and_then(Value::as_str));
    data.insert("default_layout".to_owned(), json!(layout));
    let share = TenantSetting::cashier_share(data.get("cashier_discount_share").and_then(mixed::numeric));
    data.insert("cashier_discount_share".to_owned(), json!(share));

    // A rate that was not sent is left as it is, never reset to 0.
    if let Some(rate) = data.get_mut("employee_commission_rate") {
        *rate = json!(TenantSetting::commission_rate(mixed::numeric(rate)));
    }
    if let Some(attributes) = data.get_mut("default_product_attributes") {
        *attributes = clean_attributes(attributes)?;
    }

    Ok(data)
}

fn clean_attributes(attributes: &Value) -> laravel::Result<Value> {
    let rows: Vec<(String, &Value)> = match attributes {
        Value::Null => Vec::new(),
        Value::Array(rows) => rows.iter().enumerate().map(|(index, row)| (index.to_string(), row)).collect(),
        Value::Object(rows) => rows.iter().map(|(key, row)| (key.clone(), row)).collect(),
        _ => {
            let message = format!("The {} field must be an array.", displayed(ATTRIBUTES_FIELD));

            return Err(exceptions::invalid(ATTRIBUTES_FIELD, message));
        }
    };

    let mut errors = InvalidInput::new();
    let mut cleaned = Vec::with_capacity(rows.len());
    for (index, row) in rows {
        let field = format!("{ATTRIBUTES_FIELD}.{index}.key");
        let problem = match &row["key"] {
            Value::Null => Some("is required"),
            Value::String(key) if php::trim(key).is_empty() => Some("is required"),
            Value::Array(items) if items.is_empty() => Some("is required"),
            Value::String(key) if key.chars().count() > 100 => Some("must not be greater than 100 characters"),
            Value::String(key) => {
                cleaned.push(json!({ "key": php::trim(key) }));
                None
            }
            _ => Some("must be a string"),
        };
        if let Some(problem) = problem {
            let message = format!("The {} field {problem}.", displayed(&field));
            errors = errors.with(field, message);
        }
    }

    if errors.is_empty() { Ok(Value::Array(cleaned)) } else { Err(errors.into()) }
}

/// An attribute's name in Laravel's messages.
fn displayed(field: &str) -> String {
    field.replace('_', " ")
}

/// The symbol comes from the picked currency and is never typed, so what the prints show can't
/// drift from the currency itself.
pub async fn currency_symbol_for(code: &Value) -> laravel::Result<Option<String>> {
    let Some(code) = code.as_str().filter(|code| !php::trim(code).is_empty()) else {
        return Ok(None);
    };
    let currency = Currency::find_by_code(code).await?;

    Ok(currency.map(|currency| currency.symbol))
}
