//! How the product form's data becomes the product's columns.

use admin::prelude::*;
use serde_json::Map;

use crate::services::product_attribute_sync::SubmittedAttribute;
use crate::services::product_tracking_settings::{self as tracking, TrackingFlags};

/// `applyTrackingProfile()`: the form's "Tracking" choice, which isn't a column, as the three flags.
pub fn apply_choice(data: &mut Map<String, Value>) {
    let choice = data.remove("tracking_profile").unwrap_or_default();
    if let Some(flags) = choice.as_str().and_then(tracking::fixed_flags) {
        data.extend(columns(flags));
    }
}

/// `applyLockedTracking()`: while Master Control locks every product to one shape, the form has no
/// field for it. A new product starts as that shape, and an old one keeps what it has stored, which
/// counts again when the lock goes.
pub async fn apply_locked(data: &mut Map<String, Value>, is_new: bool) -> laravel::Result<()> {
    let Some(forced) = tracking::forced_flags().await? else {
        return Ok(());
    };
    for (column, value) in columns(forced) {
        match is_new {
            true => data.insert(column, value),
            false => data.remove(&column),
        };
    }

    Ok(())
}

/// Expiry dates and serial numbers are facts about a lot, so they need batches.
pub fn without_batches(data: &mut Map<String, Value>) {
    if !data.get("is_batch_tracked").is_some_and(State::truthy) {
        data.insert("is_expiry_tracked".to_owned(), json!(false));
        data.insert("is_serial_tracked".to_owned(), json!(false));
    }
}

fn columns(flags: TrackingFlags) -> [(String, Value); 3] {
    [
        ("is_batch_tracked", flags.is_batch_tracked),
        ("is_serial_tracked", flags.is_serial_tracked),
        ("is_expiry_tracked", flags.is_expiry_tracked),
    ]
    .map(|(column, on)| (column.to_owned(), on.into()))
}

pub fn submitted_attributes(rows: &Value) -> Vec<SubmittedAttribute> {
    let text = |value: &Value| (!value.is_null()).then(|| value.text());

    admin::value::entries(rows)
        .iter()
        .map(|(_, row)| SubmittedAttribute {
            key: text(&row["key"]),
            value: text(&row["value"]),
        })
        .collect()
}
