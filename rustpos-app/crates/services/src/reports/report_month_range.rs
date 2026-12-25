//! The dates of `App\Filament\Support\ReportMonthRange`: the month or year of the net profit report.
//! The filter itself is in the panels.

use data::support::{clock, mixed, php};
use laravel::time::ToSpan;
use laravel::time::civil::{Date, date};
use serde_json::Value;

use crate::form_rules::Rules;

pub const OPTIONS: [(&str, &str); 4] = [
    ("this_month", "This Month"),
    ("last_month", "Last Month"),
    ("selected_month", "Selected Month"),
    ("year", "Year"),
];

/// The first and last day of the period that the filter's data stands for.
///
/// The filter applies while it is typed in, so a month or year that is empty or half typed counts
/// as the current one.
pub fn bounds(data: &Value) -> laravel::Result<(Date, Date)> {
    let range = range(data);
    let given = serde_json::json!({ "range": range });
    let mut rules = Rules::new(&given);
    rules.field("range").required().one_of(&OPTIONS.map(|(value, _)| value));
    rules.finish()?;

    let today = clock::today();
    let from = match range.as_str() {
        "last_month" => today.checked_sub(1.month())?.first_of_month(),
        "selected_month" => month(&data["month"]).unwrap_or(today.first_of_month()),
        "year" => date(year(&data["year"]).unwrap_or(today.year()), 1, 1),
        _ => today.first_of_month(),
    };

    Ok((
        from,
        if range == "year" {
            from.last_of_year()
        } else {
            from.last_of_month()
        },
    ))
}

/// The period in words: `June 2026`, or `2026`.
pub fn describe(data: &Value) -> laravel::Result<String> {
    let (from, _) = bounds(data)?;
    let format = if range(data) == "year" { "%Y" } else { "%B %Y" };

    Ok(from.strftime(format).to_string())
}

fn range(data: &Value) -> String {
    match &data["range"] {
        Value::Null => "this_month".to_owned(),
        range => mixed::text(range),
    }
}

/// The first day of `2026-06`.
fn month(value: &Value) -> Option<Date> {
    let text = value.as_str().filter(|text| text.len() == 7)?;

    format!("{text}-01").parse().ok()
}

/// `filter_var($year, FILTER_VALIDATE_INT)` between 1900 and 9999.
fn year(value: &Value) -> Option<i16> {
    let text = mixed::text(value);
    let text = php::trim(&text);
    let digits = text.strip_prefix('+').unwrap_or(text);
    if digits.starts_with('0') || !digits.bytes().all(|byte| byte.is_ascii_digit()) {
        return None;
    }

    digits.parse().ok().filter(|year| (1900..=9999).contains(year))
}
