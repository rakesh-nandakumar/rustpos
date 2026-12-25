//! `App\Services\ProductTrackingSettings`: which tracking shapes the tenant's products may have,
//! which the landlord sets.
//!
//! A product has one of five shapes ("profiles"). Serials and expiry dates exist only inside a
//! batch, so there are no others. The landlord either locks every product to one shape, or picks
//! `flexible` and ticks the shapes that an operator may choose from.
//!
//! A locked shape only covers what a product says. The product's own columns stay as they were
//! saved, and [`forced_flags`], [`overlay`] and [`sql_flag`] apply the shape when they're read.

use laravel::db::Driver;
use serde::{Deserialize, Serialize};

use crate::models::central::{Tenant, TenantSetting};
use crate::support::{json, shared};
use crate::tenancy::context;

pub const MODE_NONE: &str = "none";
pub const MODE_BATCH: &str = "batch";
pub const MODE_BATCH_EXPIRY: &str = "batch_expiry";
pub const MODE_BATCH_SERIAL: &str = "batch_serial";
pub const MODE_BATCH_EXPIRY_SERIAL: &str = "batch_expiry_serial";
pub const MODE_FLEXIBLE: &str = "flexible";

/// Every shape, in the order they are listed. [`nearest_allowed`] prefers the earlier of two.
pub const PROFILES: [&str; 5] = [
    MODE_NONE,
    MODE_BATCH,
    MODE_BATCH_EXPIRY,
    MODE_BATCH_SERIAL,
    MODE_BATCH_EXPIRY_SERIAL,
];

/// A product's tracking switches.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct TrackingFlags {
    pub is_batch_tracked: bool,
    pub is_serial_tracked: bool,
    pub is_expiry_tracked: bool,
}

/// `FIXED_FLAGS[$profile]`, or `None` for `flexible` and anything unknown.
pub fn fixed_flags(profile: &str) -> Option<TrackingFlags> {
    let (is_batch_tracked, is_serial_tracked, is_expiry_tracked) = match profile {
        MODE_NONE => (false, false, false),
        MODE_BATCH => (true, false, false),
        MODE_BATCH_EXPIRY => (true, false, true),
        MODE_BATCH_SERIAL => (true, true, false),
        MODE_BATCH_EXPIRY_SERIAL => (true, true, true),
        _ => return None,
    };

    Some(TrackingFlags {
        is_batch_tracked,
        is_serial_tracked,
        is_expiry_tracked,
    })
}

/// A mode as Master Control offers it.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct TrackingOption {
    pub mode: &'static str,
    pub label: &'static str,
    pub description: &'static str,
}

pub const OPTIONS: [TrackingOption; 6] = [
    TrackingOption {
        mode: MODE_NONE,
        label: "No tracking",
        description: "Simple stock only — no batches, no serials, no expiry dates. Good for services or simple retail with no lot or shelf-life concerns.",
    },
    TrackingOption {
        mode: MODE_BATCH,
        label: "Batch tracking",
        description: "Every product is tracked by batch/lot, with per-consignment cost and price. No serial numbers, no expiry dates.",
    },
    TrackingOption {
        mode: MODE_BATCH_EXPIRY,
        label: "Batch + Expiry tracking",
        description: "Every product is batch-tracked with an expiry date per batch, sold FEFO (soonest expiry first). Typical of pharmacies, FMCG and groceries.",
    },
    TrackingOption {
        mode: MODE_BATCH_SERIAL,
        label: "Batch + Serial tracking",
        description: "Every product is batch-tracked and every unit carries its own serial number. No expiry dates. Typical of appliances and electronics.",
    },
    TrackingOption {
        mode: MODE_BATCH_EXPIRY_SERIAL,
        label: "Full tracking (Batch + Expiry + Serial)",
        description: "Every product is batch-tracked with both an expiry date per batch and a serial number per unit. Typical of high-value pharmaceuticals or medical devices.",
    },
    TrackingOption {
        mode: MODE_FLEXIBLE,
        label: "Custom — choose per product",
        description: "Each product keeps the tracking it is set to — the person adding a product picks it, from the shapes you tick below. Best for a business whose stock genuinely mixes tracked and untracked goods; untick what the business never uses and it is never offered.",
    },
];

/// What a shape means as one of several on offer, by shape.
pub const CHOICE_HINTS: [(&str, &str); 5] = [
    (
        MODE_NONE,
        "Simple stock, one pool — no batches, serials or expiry dates.",
    ),
    (MODE_BATCH, "Tracked by batch, each with its own cost and price."),
    (
        MODE_BATCH_EXPIRY,
        "Batches with an expiry date, sold soonest-expiry first.",
    ),
    (
        MODE_BATCH_SERIAL,
        "Batches where every unit carries its own serial number.",
    ),
    (
        MODE_BATCH_EXPIRY_SERIAL,
        "Batches with an expiry date and a serial number per unit.",
    ),
];

/// `OPTIONS[$mode]['label']`.
pub fn label(mode: &str) -> Option<&'static str> {
    OPTIONS
        .iter()
        .find(|option| option.mode == mode)
        .map(|option| option.label)
}

/// The label of every shape, in list order.
pub fn profile_labels() -> Vec<(&'static str, &'static str)> {
    PROFILES
        .into_iter()
        .filter_map(|profile| Some((profile, label(profile)?)))
        .collect()
}

pub async fn for_current_tenant() -> laravel::Result<String> {
    match context::current().tenant().await? {
        Some(tenant) => for_tenant(&tenant).await,
        None => Ok(MODE_FLEXIBLE.to_owned()),
    }
}

pub async fn for_tenant(tenant: &Tenant) -> laravel::Result<String> {
    let settings = tenant.settings().await?;
    let mode = settings
        .as_ref()
        .map_or(TenantSetting::INVENTORY_DEFAULTS.tracking_mode, |settings| {
            settings.tracking_mode()
        });

    Ok(mode.to_owned())
}

/// The mode that the landlord picked: a shape, or `flexible`.
pub async fn mode() -> laravel::Result<String> {
    for_current_tenant().await
}

/// The shapes that the landlord ticked for `flexible`, in list order. None ticked means all.
pub async fn configured_profiles() -> laravel::Result<Vec<&'static str>> {
    let settings = context::current().settings().await?;
    let stored = settings
        .as_ref()
        .and_then(|settings| settings.inventory_allowed_modes.as_deref());
    let stored = stored.and_then(json::values).unwrap_or_default();
    let allowed: Vec<_> = PROFILES
        .into_iter()
        .filter(|profile| stored.iter().any(|mode| mode.as_str() == Some(profile)))
        .collect();

    Ok(if allowed.is_empty() { PROFILES.to_vec() } else { allowed })
}

/// The one shape that every product must have, or `None` when the operator gets a choice.
pub async fn locked_profile() -> laravel::Result<Option<&'static str>> {
    let mode = mode().await?;
    if let Some(profile) = PROFILES.into_iter().find(|profile| *profile == mode) {
        return Ok(Some(profile));
    }

    Ok(match configured_profiles().await?[..] {
        [only] => Some(only),
        _ => None,
    })
}

/// Every shape that a product in this workspace may have.
pub async fn allowed_profiles() -> laravel::Result<Vec<&'static str>> {
    match locked_profile().await? {
        Some(locked) => Ok(vec![locked]),
        None => configured_profiles().await,
    }
}

/// Whether the operator picks a shape per product at all.
pub async fn is_flexible() -> laravel::Result<bool> {
    Ok(allowed_profiles().await?.len() > 1)
}

/// Whether every shape is on offer. The product form then has three independent switches.
pub async fn is_unrestricted() -> laravel::Result<bool> {
    Ok(allowed_profiles().await?.len() == PROFILES.len())
}

/// The flags that every product is read with, or `None` when the product's own values stand.
/// Never write them onto a product.
pub async fn forced_flags() -> laravel::Result<Option<TrackingFlags>> {
    Ok(locked_profile().await?.and_then(fixed_flags))
}

/// A row that was read straight off the products table, for [`overlay`].
pub trait TrackedRow {
    /// Sets the tracking columns that the row has.
    fn track(&mut self, flags: TrackingFlags);
}

impl TrackedRow for TrackingFlags {
    fn track(&mut self, flags: TrackingFlags) {
        *self = flags;
    }
}

/// Applies the locked shape to rows that skipped the model, such as those of `shared::table`.
pub async fn overlay<'a, R: TrackedRow + 'a>(rows: impl IntoIterator<Item = &'a mut R>) -> laravel::Result<()> {
    if let Some(forced) = forced_flags().await? {
        for row in rows {
            row.track(forced);
        }
    }

    Ok(())
}

/// A tracking column as SQL, with the locked shape applied: the column itself, or a constant.
/// `flag` is the column's name, such as `is_batch_tracked`.
///
/// Compare it with `TRUE`, not with `1`: PostgreSQL's booleans aren't numbers.
pub async fn sql_flag(column: &str, flag: &str) -> laravel::Result<String> {
    let Some(forced) = forced_flags().await? else {
        return Ok(column.to_owned());
    };
    let on = match flag {
        "is_batch_tracked" => forced.is_batch_tracked,
        "is_serial_tracked" => forced.is_serial_tracked,
        "is_expiry_tracked" => forced.is_expiry_tracked,
        _ => false,
    };
    let postgres = shared::connection()?.driver() == Driver::Postgres;

    Ok(match (postgres, on) {
        (true, true) => "TRUE",
        (true, false) => "FALSE",
        (false, true) => "1",
        (false, false) => "0",
    }
    .to_owned())
}

/// The shape that a set of flags amounts to. Without batches it's `none`, whatever the others say.
pub fn profile_of(batch: bool, serial: bool, expiry: bool) -> &'static str {
    match (batch, serial, expiry) {
        (false, _, _) => MODE_NONE,
        (true, true, true) => MODE_BATCH_EXPIRY_SERIAL,
        (true, true, false) => MODE_BATCH_SERIAL,
        (true, false, true) => MODE_BATCH_EXPIRY,
        (true, false, false) => MODE_BATCH,
    }
}

/// Whether this workspace allows a product tracked with exactly these flags.
pub async fn allows(batch: bool, serial: bool, expiry: bool) -> laravel::Result<bool> {
    Ok(allowed_profiles().await?.contains(&profile_of(batch, serial, expiry)))
}

/// The allowed shape with the fewest switches different from the flags asked for, for a write
/// that didn't come from the form.
pub async fn nearest_allowed(batch: bool, serial: bool, expiry: bool) -> laravel::Result<&'static str> {
    let switches = |profile: &str| {
        let flags = fixed_flags(profile).unwrap_or_default();
        [flags.is_batch_tracked, flags.is_serial_tracked, flags.is_expiry_tracked]
    };
    let wanted = switches(profile_of(batch, serial, expiry));
    let allowed = allowed_profiles().await?;
    // The first of the nearest ones, as PHP's `<` keeps it.
    let nearest = allowed.into_iter().min_by_key(|profile| {
        let differ = switches(profile)
            .into_iter()
            .zip(wanted)
            .filter(|(is, wanted)| is != wanted);
        differ.count()
    });

    Ok(nearest.unwrap_or(MODE_NONE))
}

/// The shape that a new product starts as when the operator has a choice.
pub async fn default_profile() -> laravel::Result<&'static str> {
    Ok(allowed_profiles().await?[0])
}

/// The choices of the product form's "Tracking" select, by shape. `current` is the product's own
/// shape, which stays on the list even when it's no longer allowed.
pub async fn choices(current: Option<&str>) -> laravel::Result<Vec<(String, String)>> {
    let allowed = allowed_profiles().await?;
    let mut options: Vec<(String, String)> = profile_labels()
        .into_iter()
        .filter(|(profile, _)| allowed.contains(profile))
        .map(|(profile, label)| (profile.to_owned(), label.to_owned()))
        .collect();
    if let Some(current) = current
        && !allowed.contains(&current)
        && let Some(label) = label(current)
    {
        options.push((current.to_owned(), format!("{label} (no longer offered)")));
    }

    Ok(options)
}

/// Whether flipping one switch of a product is a change that this workspace allows. `field` is the
/// switch's column. A flip that changes nothing isn't allowed either, such as an expiry switch on
/// a product without batches.
pub async fn allows_toggling(batch: bool, serial: bool, expiry: bool, field: &str) -> laravel::Result<bool> {
    let before = profile_of(batch, serial, expiry);
    let (batch, serial, expiry) = after_toggle(batch, serial, expiry, field);

    Ok(profile_of(batch, serial, expiry) != before && allows(batch, serial, expiry).await?)
}

/// The batch, serial and expiry flags after flipping one switch. Without batches, the other two go
/// off as well.
pub fn after_toggle(batch: bool, serial: bool, expiry: bool, field: &str) -> (bool, bool, bool) {
    let batch = batch != (field == "is_batch_tracked");
    let serial = serial != (field == "is_serial_tracked");
    let expiry = expiry != (field == "is_expiry_tracked");

    (batch, batch && serial, batch && expiry)
}

/// A sentence about the locked shape, which the product form shows instead of the switches.
pub async fn description() -> laravel::Result<String> {
    let profile = locked_profile().await?.unwrap_or(MODE_FLEXIBLE);

    Ok(format!(
        "Every product in this workspace is tracked as: {}.",
        label(profile).unwrap_or(profile)
    ))
}
