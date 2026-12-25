//! The time as point-filament writes it.
//!
//! PHP stores the wall-clock time of the application's timezone (`IdentifyTenant` sets the
//! tenant's; everything else runs in UTC) with no offset. A `timestamp` column of the shared
//! database therefore holds a local time, not an instant, and models read it as
//! [`civil::DateTime`](laravel::time::civil::DateTime). Never store `laravel::now()` there.

use laravel::time::Timestamp;
use laravel::time::civil::{Date, DateTime};
use laravel::time::tz::TimeZone;

use crate::tenancy::context;

/// PHP's `now()`, to the second.
pub fn now() -> DateTime {
    now_in(&context::current().app_timezone())
}

/// PHP's `now($timezone)`, to the second.
pub fn now_in(timezone: &TimeZone) -> DateTime {
    let now = laravel::now().with_time_zone(timezone.clone()).datetime();

    now.with()
        .subsec_nanosecond(0)
        .build()
        .expect("a time without a fraction is valid")
}

/// PHP's `today()`.
pub fn today() -> Date {
    now().date()
}

/// `$date->getTimestamp()` of a stored time, which has the application's timezone.
pub fn timestamp(at: DateTime) -> i64 {
    instant(at).as_second()
}

/// The moment that a stored time names, for comparing it with [`laravel::now`].
pub fn instant(at: DateTime) -> Timestamp {
    let timezone = context::current().app_timezone();

    timezone.to_timestamp(at).expect("a stored time is within range")
}

/// `$date->isPast()` of a stored time.
pub fn is_past(at: DateTime) -> bool {
    instant(at) < laravel::now().timestamp()
}

/// `$date->toIso8601String()`, such as `2026-12-24T09:30:00+05:30`.
pub fn iso8601(at: DateTime) -> String {
    instant(at)
        .to_zoned_datetime(context::current().app_timezone())
        .strftime("%Y-%m-%dT%H:%M:%S%:z")
        .to_string()
}

/// PHP's `Y-m-d H:i:s`, as Laravel writes a datetime attribute.
pub fn format(at: DateTime) -> String {
    at.strftime("%Y-%m-%d %H:%M:%S").to_string()
}
