//! The dates of `App\Filament\Support\ReportDateRange`: the period that a report's date filter stands
//! for. The filter itself is in the panels.

use data::support::{clock, mixed};
use data::tenancy::Scoped;
use laravel::db::{Builder, Condition, col};
use laravel::time::ToSpan;
use laravel::time::civil::{Date, DateTime, Time, Weekday};
use serde_json::Value;

/// The period without a limit.
pub const ALL: &str = "all";

const PERIODS: [(&str, &str); 8] = [
    ("today", "Today"),
    ("yesterday", "Yesterday"),
    ("this_week", "This Week"),
    ("last_week", "Last Week"),
    ("this_month", "This Month"),
    ("last_month", "Last Month"),
    ("this_year", "This Year"),
    ("custom", "Custom"),
];

/// The choices of the list, by value.
pub fn periods(with_all: bool) -> impl Iterator<Item = (&'static str, &'static str)> {
    with_all.then_some((ALL, "All Time")).into_iter().chain(PERIODS)
}

fn label(range: &str) -> &str {
    periods(true)
        .find(|(value, _)| *value == range)
        .map_or(range, |(_, label)| label)
}

/// The first and last second of a period. A side without a limit is `None`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Bounds {
    pub from: Option<DateTime>,
    pub to: Option<DateTime>,
}

/// The period that the filter's data stands for. Without a choice it is today.
pub fn bounds(data: &Value) -> laravel::Result<Bounds> {
    let today = clock::today();
    let monday = today.checked_sub(i64::from(today.weekday().since(Weekday::Monday)).days())?;
    let (from, to) = match &*range(data) {
        ALL => return Ok(Bounds::default()),
        "custom" => custom_dates(data)?,
        "yesterday" => {
            let yesterday = today.yesterday()?;
            (Some(yesterday), Some(yesterday))
        }
        "this_week" => (Some(monday), Some(monday.checked_add(6.days())?)),
        "last_week" => (Some(monday.checked_sub(7.days())?), Some(monday.checked_sub(1.day())?)),
        "this_month" => (Some(today.first_of_month()), Some(today.last_of_month())),
        "last_month" => {
            let last = today.first_of_month().yesterday()?;
            (Some(last.first_of_month()), Some(last))
        }
        "this_year" => (Some(today.first_of_year()), Some(today.last_of_year())),
        _ => (Some(today), Some(today)),
    };
    let (starts, ends) = (time(&data["from_time"]), time(&data["to_time"]));

    Ok(Bounds {
        from: from.map(|date| {
            let (hour, minute) = starts.unwrap_or_default();
            date.at(hour, minute, 0, 0)
        }),
        to: to.map(|date| {
            let (hour, minute) = ends.unwrap_or((23, 59));
            date.at(hour, minute, 59, 0)
        }),
    })
}

/// Keeps the rows whose `column` is in the period.
pub fn apply<M: Scoped>(query: Builder<M>, data: &Value, column: &str) -> laravel::Result<Builder<M>> {
    Ok(match condition(data, column)? {
        Some(condition) => query.filter(condition),
        None => query,
    })
}

/// [`apply`] for a subquery, or `None` when the period has no limit.
pub fn condition(data: &Value, column: &str) -> laravel::Result<Option<Condition>> {
    let Bounds { from, to } = bounds(data)?;

    Ok([from.map(|from| col(column).ge(from)), to.map(|to| col(column).le(to))]
        .into_iter()
        .flatten()
        .reduce(|both, condition| both & condition))
}

/// The period in words, as a printed report names it.
pub fn describe(data: &Value) -> laravel::Result<String> {
    let range = range(data);
    let (starts, ends) = (time(&data["from_time"]), time(&data["to_time"]));
    let clock = |at: Option<(i8, i8)>, default: &str| {
        at.map_or(default.to_owned(), |(hour, minute)| format!("{hour:02}:{minute:02}"))
    };
    let times = match range == ALL || (starts.is_none() && ends.is_none()) {
        true => String::new(),
        false => format!(", {} – {}", clock(starts, "00:00"), clock(ends, "23:59")),
    };

    Ok(match &*range {
        "custom" => match custom_dates(data)? {
            (Some(from), Some(to)) => format!("{from} – {to}{times}"),
            (Some(from), None) => format!("From {from}{times}"),
            (None, Some(to)) => format!("Until {to}{times}"),
            (None, None) => label(ALL).to_owned(),
        },
        range => format!("{}{times}", label(range)),
    })
}

fn range(data: &Value) -> String {
    match &data["range"] {
        Value::Null => "today".to_owned(),
        range => mixed::text(range),
    }
}

/// A date that was cleared is an empty text, which is no limit.
fn custom_dates(data: &Value) -> laravel::Result<(Option<Date>, Option<Date>)> {
    let date = |name: &str| -> laravel::Result<Option<Date>> {
        if mixed::blank(&data[name]) {
            return Ok(None);
        }
        let text = mixed::text(&data[name]);

        Ok(Some(text.get(..10).unwrap_or(&text).parse()?))
    };

    Ok((date("from")?, date("to")?))
}

/// The hour and minute of `14:30` or `14:30:00`.
fn time(value: &Value) -> Option<(i8, i8)> {
    let text = value.as_str()?.trim();
    let (hour, rest) = text.split_once(':')?;
    let minute = rest.get(..2)?;
    let digits = |text: &str| text.bytes().all(|byte| byte.is_ascii_digit());
    if !(1..=2).contains(&hour.len()) || !digits(hour) || !digits(minute) {
        return None;
    }
    let at = Time::new(
        hour.parse::<i8>().ok()?.min(23),
        minute.parse::<i8>().ok()?.min(59),
        0,
        0,
    )
    .ok()?;

    Some((at.hour(), at.minute()))
}
