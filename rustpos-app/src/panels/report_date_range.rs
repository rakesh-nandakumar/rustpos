//! `App\Filament\Support\ReportDateRange`: the date filter that reports and histories share. One
//! list of periods, and two dates that only show for "Custom".
//!
//! A report is about a period, so it always has one; a list that is a running history also offers
//! "All Time" and opens with it.

use admin::prelude::*;
pub use services::reports::report_date_range::{ALL, Bounds, apply, bounds, describe, periods};

/// How a screen wants its filter: the arguments of `ReportDateRange::filter()`.
#[derive(Clone, Copy, Debug)]
pub struct DateFilter {
    pub column: &'static str,
    /// Offers "All Time", and opens with it.
    pub allow_all: bool,
    /// Also asks for the time of day at both ends.
    pub with_time: bool,
    pub name: &'static str,
    pub label: &'static str,
}

impl Default for DateFilter {
    fn default() -> Self {
        Self {
            column: "created_at",
            allow_all: false,
            with_time: false,
            name: "date",
            label: "Date range",
        }
    }
}

/// `TableFilters::date($column, $label)`: for a list, which opens with everything.
pub fn list_filter<M: Scoped + Clone + Sync>(column: &'static str, label: &'static str) -> Filter {
    filter::<M>(DateFilter {
        column,
        label,
        allow_all: true,
        ..DateFilter::default()
    })
}

pub fn filter<M: Scoped + Clone + Sync>(options: DateFilter) -> Filter {
    let DateFilter {
        column,
        allow_all,
        with_time,
        name,
        label,
    } = options;
    let is_custom = |cx: Cx| cx.get("range") == "custom";
    let has_times = move |cx: Cx| with_time && cx.get("range") != ALL;

    Filter::make(name)
        .label(label)
        .schema([
            Select::make("range")
                .label("Range")
                .options(pairs(periods(allow_all)))
                .default(if allow_all { ALL } else { "this_week" })
                .live(),
            DatePicker::make("from").label("From date").visible_when(is_custom),
            DatePicker::make("to").label("To date").visible_when(is_custom),
            TimePicker::make("from_time")
                .label("From time")
                .seconds_when(false)
                .visible_when(has_times),
            TimePicker::make("to_time")
                .label("To time")
                .seconds_when(false)
                .visible_when(has_times),
        ])
        .indicate_using(|cx: Cx| async move {
            let data = cx.data();
            let limits = data.at("range").filled() && bounds(data)? != Bounds::default();

            Ok(match limits {
                true => Some(format!("Range: {}", describe(data)?)),
                false => None,
            })
        })
        .query(move |cx: Cx, query: Builder<M>| async move { apply(query, cx.data(), column) })
}
