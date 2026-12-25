//! `App\Support\Returns\InvoiceSearchRange`: the sale dates between which a return or a repair looks
//! for its invoice.

use data::support::php;
use laravel::time::ToSpan;
use laravel::time::civil::{Date, DateTime};

/// The first moment of the minute that a form field names.
pub fn from(value: &str) -> laravel::Result<DateTime> {
    start_of_minute(value)
}

/// The end, which isn't part of the range: after the named minute, or after the whole day when only
/// a date was given.
pub fn until_exclusive(value: &str) -> laravel::Result<DateTime> {
    if value.len() == 10 {
        return Ok(value.parse::<Date>()?.tomorrow()?.at(0, 0, 0, 0));
    }

    Ok(start_of_minute(value)?.checked_add(1.minute())?)
}

pub fn contains(sold_at: DateTime, from: Option<&str>, until: Option<&str>) -> laravel::Result<bool> {
    let given = |value: Option<&'_ str>| value.filter(|value| php::filled(Some(value))).map(str::to_owned);

    Ok(match given(from) {
        Some(value) => sold_at >= self::from(&value)?,
        None => true,
    } && match given(until) {
        Some(value) => sold_at < until_exclusive(&value)?,
        None => true,
    })
}

fn start_of_minute(value: &str) -> laravel::Result<DateTime> {
    let at = value.parse::<DateTime>()?;

    Ok(at.date().at(at.hour(), at.minute(), 0, 0))
}
