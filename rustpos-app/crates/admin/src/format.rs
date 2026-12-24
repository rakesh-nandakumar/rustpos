//! Texts that Filament makes from values: money, numbers, dates, limits and labels.
//!
//! PHP's `NumberFormatter` runs in the `en` locale, which `app.locale` is. `tests/formats.rs`
//! compares every function here with PHP.

use data::support::{exceptions, php, text};
use data::tenancy::context;
use laravel::time::civil::{Date, DateTime};
use laravel::time::{Timestamp, ToSpan, Unit, ZonedDateTime, tz};
use serde_json::Value;

use crate::value::State;

/// `Number::currency($value, $currency)`. A code that isn't three letters gives PHP's `false`, an
/// empty text.
pub fn money(value: f64, currency: &str) -> String {
    let code = match currency {
        "" => "USD".to_owned(),
        code => code.chars().take(3).collect::<String>().to_uppercase(),
    };
    if code.len() < 3 {
        return String::new();
    }
    let places = currency_places(&code);
    let sign = if value.is_sign_negative() { "-" } else { "" };
    let amount = grouped(&value.abs().to_string(), places, places);

    match currency_symbol(&code) {
        Some(symbol) => format!("{sign}{symbol}{amount}"),
        // ICU puts a no-break space between letters and digits.
        None => format!("{sign}{code}\u{a0}{amount}"),
    }
}

fn currency_symbol(code: &str) -> Option<&'static str> {
    Some(match code {
        "AUD" => "A$",
        "BRL" => "R$",
        "CAD" => "CA$",
        "CNY" => "CN¥",
        "EUR" => "€",
        "GBP" => "£",
        "HKD" => "HK$",
        "ILS" => "₪",
        "INR" => "₹",
        "JPY" => "¥",
        "KRW" => "₩",
        "MXN" => "MX$",
        "NZD" => "NZ$",
        "PHP" => "₱",
        "TWD" => "NT$",
        "USD" => "$",
        "VND" => "₫",
        "XAF" => "FCFA\u{a0}",
        "XCD" => "EC$",
        "XOF" => "F\u{202f}CFA\u{a0}",
        "XPF" => "CFPF\u{a0}",
        "XXX" => "¤",
        _ => return None,
    })
}

fn currency_places(code: &str) -> usize {
    match code {
        "ADP" | "AFN" | "ALL" | "BIF" | "BYR" | "CLP" | "DJF" | "ESP" | "GNF" | "IQD" | "IRR" | "ISK" | "ITL"
        | "JPY" | "KMF" | "KPW" | "KRW" | "LAK" | "LBP" | "LUF" | "MGA" | "MGF" | "MMK" | "MRO" | "PYG" | "RSD"
        | "RWF" | "SLL" | "SOS" | "STD" | "SYP" | "TMM" | "TRL" | "UGX" | "UYI" | "VND" | "VUV" | "XAF" | "XOF"
        | "XPF" | "YER" | "ZMK" | "ZWD" => 0,
        "BHD" | "JOD" | "KWD" | "LYD" | "OMR" | "TND" => 3,
        "CLF" | "UYW" => 4,
        _ => 2,
    }
}

/// `Number::format($value, $places)`: at most three decimals when `places` isn't given.
pub fn number(value: &Value, places: Option<usize>) -> String {
    let (least, most) = places.map_or((0, 3), |places| (places, places));
    let text = decimal_text(value);
    let (sign, digits) = text
        .strip_prefix('-')
        .map_or(("", text.as_str()), |digits| ("-", digits));

    format!("{sign}{}", grouped(digits, least, most))
}

/// The number written out: a whole one keeps every digit, as PHP's integers do.
fn decimal_text(value: &Value) -> String {
    let whole = match value {
        Value::Number(number) => number.as_i64(),
        Value::String(text) => text.trim().parse().ok(),
        value => Some(value.int()),
    };

    whole.map_or_else(|| value.float().to_string(), |whole: i64| whole.to_string())
}

/// Groups the thousands of an unsigned number and rounds it half to even, as ICU does.
fn grouped(digits: &str, least: usize, most: usize) -> String {
    let (whole, fraction) = digits.split_once('.').unwrap_or((digits, ""));
    let (whole, fraction) = round_half_even(whole, fraction, most);
    let mut text = String::with_capacity(whole.len() * 4 / 3 + fraction.len() + 1);
    for (index, digit) in whole.chars().enumerate() {
        if index > 0 && (whole.len() - index).is_multiple_of(3) {
            text.push(',');
        }
        text.push(digit);
    }
    let shown = fraction.trim_end_matches('0').len().max(least);
    if shown > 0 {
        text.push('.');
        text.push_str(&format!("{fraction:0<shown$}")[..shown]);
    }

    text
}

fn round_half_even(whole: &str, fraction: &str, places: usize) -> (String, String) {
    if fraction.len() <= places {
        return (whole.to_owned(), fraction.to_owned());
    }
    let (kept, rest) = fraction.split_at(places);
    let mut digits: Vec<u8> = whole.bytes().chain(kept.bytes()).collect();
    let is_odd = digits.last().is_some_and(|digit| digit % 2 == 1);
    let rounds_up = match rest.as_bytes()[0] {
        b'5' => is_odd || rest[1..].bytes().any(|digit| digit != b'0'),
        digit => digit > b'5',
    };
    if rounds_up {
        let nines = digits.iter().rev().take_while(|digit| **digit == b'9').count();
        let end = digits.len();
        digits[end - nines..].fill(b'0');
        match end.checked_sub(nines + 1) {
            Some(index) => digits[index] += 1,
            None => digits.insert(0, b'1'),
        }
    }
    let fraction = digits.split_off(digits.len() - places);
    let text = |digits| String::from_utf8(digits).expect("digits are ASCII");

    (text(digits), text(fraction))
}

/// `Carbon::parse($value)->setTimezone(config('app.timezone'))->translatedFormat($format)`. A
/// stored time has no offset and keeps its wall clock.
pub fn date(format: &str, value: &str) -> laravel::Result<String> {
    Ok(php_date(format, &parse_date(value)?))
}

/// `Carbon::parse($value)->diffForHumans()`.
pub fn since(value: &str) -> laravel::Result<String> {
    let now = laravel::now().with_time_zone(context::current().app_timezone());

    since_time(&parse_date(value)?, &now)
}

fn since_time(at: &ZonedDateTime, now: &ZonedDateTime) -> laravel::Result<String> {
    // Carbon counts whole seconds, from the earlier time to the later.
    let (at, now) = (at.round(Unit::Second)?, now.round(Unit::Second)?);
    let (from, to, ending) = if at > now {
        (&now, &at, "from now")
    } else {
        (&at, &now, "ago")
    };
    let (from, to) = (from.datetime(), to.datetime());
    let mut months = i64::from(to.year() - from.year()) * 12 + i64::from(to.month() - from.month());
    while months > 0 && add_months(from, months)? > to {
        months -= 1;
    }
    let seconds = to.duration_since(add_months(from, months)?).as_secs();
    let (count, unit) = [
        (months / 12, "year"),
        (months, "month"),
        (seconds / 604_800, "week"),
        (seconds / 86_400, "day"),
        (seconds / 3600, "hour"),
        (seconds / 60, "minute"),
    ]
    .into_iter()
    .find(|(count, _)| *count > 0)
    .unwrap_or((seconds, "second"));
    let plural = if count == 1 { "" } else { "s" };

    Ok(format!("{count} {unit}{plural} {ending}"))
}

/// PHP's `modify('+n months')`: 31 May and nine months is 3 March, not 28 February.
fn add_months(at: DateTime, months: i64) -> laravel::Result<DateTime> {
    let first = at.first_of_month().checked_add(months.months())?;

    Ok(first.checked_add(i64::from(at.day() - 1).days())?)
}

pub(crate) fn parse_date(value: &str) -> laravel::Result<ZonedDateTime> {
    let timezone = context::current().app_timezone();
    let value = value.trim();
    if let Ok(instant) = value.parse::<Timestamp>() {
        return Ok(instant.to_zoned_datetime(timezone));
    }
    let wall_clock = value
        .parse::<DateTime>()
        .or_else(|_| value.parse::<Date>().map(|date| date.at(0, 0, 0, 0)))
        .or_else(|_| {
            value
                .parse()
                .map(|time| laravel::now().with_time_zone(timezone.clone()).date().to_datetime(time))
        })
        .map_err(|_| exceptions::invalid_argument(format!("Could not parse '{value}'")))?;

    Ok(timezone.to_ambiguous_zoned_datetime(wall_clock).compatible()?)
}

/// PHP's `date()`, but for `e` and `p`, which Carbon's `translatedFormat()` leaves as they are.
fn php_date(format: &str, at: &ZonedDateTime) -> String {
    let mut text = String::new();
    let mut letters = format.chars();
    while let Some(letter) = letters.next() {
        match letter {
            '\\' => text.extend(letters.next()),
            'c' => text.push_str(&php_date("Y-m-d\\TH:i:sP", at)),
            'r' => text.push_str(&php_date("D, d M Y H:i:s O", at)),
            'S' => text.push_str(ordinal(at.day())),
            'z' => text.push_str(&(at.day_of_year() - 1).to_string()),
            't' => text.push_str(&at.days_in_month().to_string()),
            'L' => text.push(if at.in_leap_year() { '1' } else { '0' }),
            'n' => text.push_str(&at.month().to_string()),
            'j' => text.push_str(&at.day().to_string()),
            'G' => text.push_str(&at.hour().to_string()),
            'g' => text.push_str(&((at.hour() + 11) % 12 + 1).to_string()),
            'B' => text.push_str(&format!("{:03}", swatch_beat(at))),
            'u' => text.push_str(&format!("{:06}", at.subsec_nanosecond() / 1000)),
            'v' => text.push_str(&format!("{:03}", at.subsec_nanosecond() / 1_000_000)),
            'I' => text.push(if at.time_zone().to_offset_info(at.timestamp()).dst().is_dst() {
                '1'
            } else {
                '0'
            }),
            'Z' => text.push_str(&at.offset().seconds().to_string()),
            'P' => text.push_str(&offset(at.offset(), ":")),
            'O' => text.push_str(&offset(at.offset(), "")),
            letter => match strftime(letter) {
                Some(directive) => text.push_str(&at.strftime(directive).to_string()),
                None => text.push(letter),
            },
        }
    }

    text
}

fn strftime(letter: char) -> Option<&'static str> {
    Some(match letter {
        'd' => "%d",
        'D' => "%a",
        'l' => "%A",
        'N' => "%u",
        'w' => "%w",
        'W' => "%V",
        'o' => "%G",
        'F' => "%B",
        'M' => "%b",
        'm' => "%m",
        'Y' => "%Y",
        'y' => "%y",
        'a' => "%P",
        'A' => "%p",
        'h' => "%I",
        'H' => "%H",
        'i' => "%M",
        's' => "%S",
        'T' => "%Z",
        'U' => "%s",
        _ => return None,
    })
}

fn ordinal(day: i8) -> &'static str {
    match (day % 10, day / 10) {
        (1, tens) if tens != 1 => "st",
        (2, tens) if tens != 1 => "nd",
        (3, tens) if tens != 1 => "rd",
        _ => "th",
    }
}

/// Swatch internet time: thousandths of a day at UTC+1.
fn swatch_beat(at: &ZonedDateTime) -> i64 {
    (at.timestamp().as_second() + 3600).rem_euclid(86400) * 10 / 864
}

fn offset(offset: tz::Offset, separator: &str) -> String {
    let minutes = offset.seconds() / 60;
    let sign = if minutes < 0 { '-' } else { '+' };

    format!("{sign}{:02}{separator}{:02}", minutes.abs() / 60, minutes.abs() % 60)
}

/// `Str::limit($text, $width)`.
pub fn limit(value: &str, width: usize) -> String {
    let kept = text::limit(value, width);

    if kept == value { kept } else { format!("{kept}...") }
}

/// `Str::words($text, $words)`.
pub fn words(value: &str, count: usize) -> String {
    let mut seen = 0;
    let mut in_word = false;
    let end = value.char_indices().find_map(|(index, letter)| {
        let starts_word = !letter.is_whitespace() && !in_word;
        in_word = !letter.is_whitespace();
        seen += usize::from(starts_word);

        (seen > count).then_some(index)
    });

    end.map_or_else(|| value.to_owned(), |end| format!("{}...", value[..end].trim_end()))
}

/// A field's or an entry's label: `customer.first_name` is "First name".
pub fn label(name: &str) -> String {
    headline(name.rsplit('.').next().unwrap_or(name))
}

/// A column's or a group's label: `customer.first_name` is "Customer".
pub fn column_label(name: &str) -> String {
    label(name.rsplit_once('.').map_or(name, |(relation, _)| relation))
}

/// A filter's or an action's label: the name up to its first dot.
pub fn action_label(name: &str) -> String {
    headline(name.split('.').next().unwrap_or(name))
}

/// `str($name)->kebab()->replace(['-', '_'], ' ')->ucfirst()`.
fn headline(name: &str) -> String {
    let mut text = String::with_capacity(name.len());
    let mut starts_word = true;
    for letter in name.chars() {
        if letter.is_whitespace() {
            starts_word = true;
            continue;
        }
        let letter = if starts_word {
            letter.to_ascii_uppercase()
        } else {
            letter
        };
        starts_word = false;
        if letter.is_ascii_uppercase() && !text.is_empty() {
            text.push(' ');
        }
        text.extend(letter.to_lowercase());
    }
    let text = text.replace(['-', '_'], " ");
    let mut letters = text.chars();

    letters
        .next()
        .map_or_else(String::new, |first| first.to_uppercase().chain(letters).collect())
}

/// `is_numeric($state)`.
pub fn is_numeric(value: &Value) -> bool {
    match value {
        Value::Number(_) => true,
        Value::String(text) => php::is_numeric(text),
        _ => false,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn times_since_match_carbon() {
        let fixture: Value = serde_json::from_str(include_str!("../tests/fixtures/formats.json")).expect("valid JSON");
        let time = |value: &Value| parse_date(value.as_str().expect("a time")).expect("a valid time");

        for case in fixture["since"].as_array().expect("a list") {
            let since = since_time(&time(&case[1]), &time(&case[0])).expect("a span");
            assert_eq!(since, case[2], "{case}");
        }
    }
}
