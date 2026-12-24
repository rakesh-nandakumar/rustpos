//! Reads dates the way PHP's `strtotime()` and Carbon do, as far as forms need it.

use data::support::{clock, php};
use data::tenancy::context;
use laravel::time::civil::{Date, DateTime, Time};
use laravel::time::tz::{Offset, TimeZone};
use laravel::time::{Span, ToSpan};
use regex::Regex;
use std::sync::LazyLock;

/// A date or time that a text gives. What the text leaves out is today's.
#[derive(Clone, Copy, Debug, PartialEq)]
pub(crate) struct Parsed {
    /// The wall clock that the text gives, in its own timezone.
    pub wall: DateTime,
    /// The offset, when the text names one.
    offset: Option<Offset>,
    /// Whether it names an existing day of the calendar: PHP's `checkdate()`.
    pub is_calendar_day: bool,
}

impl Parsed {
    /// The wall clock in the application's timezone.
    pub fn local(self) -> DateTime {
        let instant = self.offset.and_then(|offset| offset.to_timestamp(self.wall).ok());

        instant.map_or(self.wall, |instant| {
            instant.to_zoned_datetime(context::current().app_timezone()).datetime()
        })
    }
}

macro_rules! pattern {
    ($name:ident, $pattern:literal) => {
        static $name: LazyLock<Regex> = LazyLock::new(|| Regex::new($pattern).expect("a valid pattern"));
    };
}

pattern!(YEAR_FIRST, r"^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[T\s]+|$)");
pattern!(DAY_FIRST, r"^(\d{1,2})[-.](\d{1,2})[-.](\d{4})(?:\s+|$)");
pattern!(MONTH_FIRST, r"^(\d{1,2})/(\d{1,2})/(\d{4})(?:\s+|$)");
pattern!(
    DAY_NAMED,
    r"(?i)^(\d{1,2})(?:st|nd|rd|th)?[\s-]+([a-z]{3,9})\.?[\s,-]+(\d{4})(?:\s+|$)"
);
pattern!(
    MONTH_NAMED,
    r"(?i)^([a-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?:\s+|$)"
);
pattern!(DAY_ONLY, r"(?i)^(now|today|midnight|noon|tomorrow|yesterday)\b\s*");
pattern!(CLOCK, r"(?i)^(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\s*(am|pm)?\s*");
pattern!(ZONE, r"(?i)^(?:(z|utc|gmt)|([+-])(\d{2}):?(\d{2}))$");
pattern!(
    SHIFT,
    r"(?i)^([+-]?\d+)\s*(second|minute|hour|day|week|month|year)s?\s*(ago)?\s*"
);

fn number(text: &str) -> i64 {
    php::int(text)
}

fn month(name: &str) -> Option<i64> {
    const MONTHS: [&str; 12] = [
        "january",
        "february",
        "march",
        "april",
        "may",
        "june",
        "july",
        "august",
        "september",
        "october",
        "november",
        "december",
    ];
    let name = name.to_lowercase();

    MONTHS
        .iter()
        .position(|month| month.starts_with(&name))
        .and_then(|index| i64::try_from(index + 1).ok())
}

/// The day, which may be past its month's end as PHP allows: February 31 is March 3.
fn day(year: i64, month: i64, day: i64) -> Option<(Date, bool)> {
    if !(0..=31).contains(&day) {
        return None;
    }
    let (year, month, day) = (
        i16::try_from(year).ok()?,
        i8::try_from(month).ok()?,
        i8::try_from(day).ok()?,
    );
    if let Ok(date) = Date::new(year, month, day) {
        return Some((date, true));
    }
    let first = Date::new(year, month, 1).ok()?;

    Some((first.checked_add((i64::from(day) - 1).days()).ok()?, false))
}

/// The date at the start of a text, and what follows it.
fn date(text: &str) -> Option<(Date, bool, &str)> {
    let parts = |pattern: &Regex| {
        pattern.captures(text).map(|found| {
            let part = |index: usize| found.get(index).map_or("", |part| part.as_str()).to_owned();
            (part(1), part(2), part(3), found.get(0).map_or(0, |all| all.end()))
        })
    };
    let (year, month, day_of_month, end) = if let Some((year, month, day, end)) = parts(&YEAR_FIRST) {
        (number(&year), number(&month), number(&day), end)
    } else if let Some((day, month, year, end)) = parts(&DAY_FIRST) {
        (number(&year), number(&month), number(&day), end)
    } else if let Some((month, day, year, end)) = parts(&MONTH_FIRST) {
        (number(&year), number(&month), number(&day), end)
    } else if let Some((day, name, year, end)) = parts(&DAY_NAMED) {
        (number(&year), month(&name)?, number(&day), end)
    } else if let Some((name, day, year, end)) = parts(&MONTH_NAMED) {
        (number(&year), month(&name)?, number(&day), end)
    } else {
        return None;
    };
    let (date, exists) = day(year, month, day_of_month)?;

    Some((date, exists, &text[end..]))
}

fn time(hour: &str, minute: &str, second: Option<&str>, half: Option<&str>) -> Option<(Time, bool)> {
    let (mut hour, minute, second) = (number(hour), number(minute), second.map_or(0, number));
    if let Some(half) = half {
        if !(1..=12).contains(&hour) {
            return None;
        }
        hour = hour % 12 + if half.eq_ignore_ascii_case("pm") { 12 } else { 0 };
    }
    let is_midnight = hour == 24 && minute == 0 && second == 0;
    let hour = if is_midnight { 0 } else { hour };

    Time::new(
        i8::try_from(hour).ok()?,
        i8::try_from(minute).ok()?,
        i8::try_from(second).ok()?,
        0,
    )
    .ok()
    .map(|time| (time, is_midnight))
}

fn span(amount: i64, unit: &str) -> Span {
    match unit {
        "second" => amount.seconds(),
        "minute" => amount.minutes(),
        "hour" => amount.hours(),
        "day" => amount.days(),
        "week" => amount.weeks(),
        "month" => amount.months(),
        _ => amount.years(),
    }
}

/// `strtotime($text)`, or `None` for PHP's `false`.
pub(crate) fn parse(text: &str) -> Option<Parsed> {
    let mut rest = text.trim();
    if rest.is_empty() {
        return None;
    }
    let now = clock::now();
    let (mut wall, mut offset, mut is_calendar_day) = (now, None, false);
    let mut had_date = false;
    if let Some((date, exists, after)) = date(rest) {
        (wall, is_calendar_day, rest) = (date.at(0, 0, 0, 0), exists, after);
        had_date = true;
    } else if let Some(found) = DAY_ONLY.captures(rest) {
        let today = now.date().at(0, 0, 0, 0);
        wall = match found[1].to_lowercase().as_str() {
            "now" => now,
            "noon" => now.date().at(12, 0, 0, 0),
            "tomorrow" => today.checked_add(1.day()).ok()?,
            "yesterday" => today.checked_sub(1.day()).ok()?,
            _ => today,
        };
        had_date = true;
        rest = &rest[found[0].len()..];
    }
    if let Some(found) = CLOCK.captures(rest) {
        let part = |index: usize| found.get(index).map(|part| part.as_str());
        let (time, is_next_day) = time(&found[1], &found[2], part(3), part(4))?;
        wall = wall.date().to_datetime(time);
        if is_next_day {
            wall = wall.checked_add(1.day()).ok()?;
        }
        had_date = true;
        rest = &rest[found[0].len()..];
    }
    if had_date && let Some(found) = ZONE.captures(rest) {
        let seconds = found.get(1).map_or_else(
            || {
                let seconds = number(&found[3]) * 3600 + number(&found[4]) * 60;
                if &found[2] == "-" { -seconds } else { seconds }
            },
            |_| 0,
        );
        offset = Some(Offset::from_seconds(i32::try_from(seconds).ok()?).ok()?);
        rest = "";
    }
    while let Some(found) = SHIFT.captures(rest) {
        let amount = number(&found[1]) * if found.get(3).is_some() { -1 } else { 1 };
        wall = wall.checked_add(span(amount, &found[2].to_lowercase())).ok()?;
        rest = &rest[found[0].len()..];
    }

    rest.is_empty().then_some(Parsed {
        wall,
        offset,
        is_calendar_day,
    })
}

/// The moment that a text names, to compare two of them.
pub(crate) fn seconds(text: &str) -> Option<i64> {
    let parsed = parse(text)?;
    let zone = parsed
        .offset
        .map_or_else(|| context::current().app_timezone(), TimeZone::fixed);

    zone.to_timestamp(parsed.wall).ok().map(|instant| instant.as_second())
}
