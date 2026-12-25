//! `Timeline`: a customer's activity as one rail, newest first.

use admin::prelude::*;

/// `Timeline::make($name)`: the state is a list of events with `type`, `label`, `date`,
/// `reference`, `method` and `amount`.
pub fn make(name: &str) -> Component {
    ViewEntry::make(name)
        .view("filament.infolists.timeline")
        .column_span_full()
}

/// `Timeline::classesFor($type)`, which the view reads from each event.
pub fn classes_for(kind: &str) -> [&'static str; 3] {
    match kind {
        "invoice" => ["heroicon-m-receipt-percent", "bg-blue-500", "ring-blue-100"],
        "payment" => ["heroicon-m-banknotes", "bg-emerald-500", "ring-emerald-100"],
        "return" => ["heroicon-m-arrow-uturn-left", "bg-amber-500", "ring-amber-100"],
        "credit_note" => ["heroicon-m-document-text", "bg-purple-500", "ring-purple-100"],
        _ => ["heroicon-m-information-circle", "bg-gray-400", "ring-gray-100"],
    }
}

/// The events with their classes.
pub fn with_classes(mut events: Vec<Value>) -> Value {
    for event in &mut events {
        let kind = event.at("type").filled_text().unwrap_or_else(|| "info".to_owned());
        event["timeline_classes_for"] = json!(classes_for(&kind));
    }

    events.into()
}
