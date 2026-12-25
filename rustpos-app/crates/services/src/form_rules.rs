//! The rules of Laravel's validator that the purchasing services check their data with, and its
//! messages.
//!
//! ```ignore
//! let mut rules = Rules::new(data);
//! rules.field("amount").required().numeric().above_zero().decimals(2);
//! rules.field("notes").nullable().text().max(5000.0);
//! rules.finish()?;
//! ```
//!
//! The data stays JSON: these services treat a field that wasn't sent, one that is null and one that
//! is empty differently, and a form may send a number as text.

use laravel::time::civil::{Date, DateTime};
use laravel::validation::InvalidInput;
use serde_json::{Map, Value};

use crate::support::json::{get, numeric};
use crate::support::{clock, exceptions, mixed, php};

/// Collects the errors of a form, in the order that Laravel finds them.
pub struct Rules<'a> {
    data: &'a Value,
    invalid: InvalidInput,
}

impl<'a> Rules<'a> {
    pub fn new(data: &'a Value) -> Self {
        Self {
            data,
            invalid: InvalidInput::new(),
        }
    }

    /// Checks one field, with dots for a nested one.
    pub fn field(&mut self, path: &str) -> Field<'_, 'a> {
        Field {
            value: get(self.data, path),
            label: path.replace('_', " "),
            path: path.to_owned(),
            message: None,
            required_message: None,
            is_nullable: false,
            is_number: false,
            is_stopped: false,
            rules: self,
        }
    }

    pub fn add(&mut self, path: &str, message: impl Into<String>) {
        let message = message.into();
        let has = self
            .invalid
            .errors()
            .get(path)
            .is_some_and(|messages| messages.iter().any(|known| *known == message));
        if !has {
            self.invalid = std::mem::take(&mut self.invalid).with(path, message);
        }
    }

    /// The number of items in the list at this path.
    pub fn count(&self, path: &str) -> usize {
        get(self.data, path).and_then(Value::as_array).map_or(0, Vec::len)
    }

    pub fn has(&self, path: &str) -> bool {
        self.invalid.errors().contains_key(path)
    }

    /// `$validator->errors()->all()`.
    pub fn messages(&self) -> Vec<String> {
        self.invalid.errors().values().flatten().cloned().collect()
    }

    pub fn finish(self) -> laravel::Result<()> {
        if self.invalid.errors().is_empty() {
            Ok(())
        } else {
            Err(self.invalid.into())
        }
    }
}

/// A field that is being checked. Call its rules in the order that PHP lists them.
pub struct Field<'r, 'a> {
    rules: &'r mut Rules<'a>,
    path: String,
    label: String,
    value: Option<&'a Value>,
    message: Option<String>,
    required_message: Option<String>,
    is_nullable: bool,
    is_number: bool,
    is_stopped: bool,
}

impl<'a> Field<'_, 'a> {
    /// The name to use for the field in messages.
    pub fn label(mut self, label: &str) -> Self {
        self.label = label.to_owned();
        self
    }

    /// The message for every rule from here on: PHP's `'amount.*' => $message`.
    pub fn message(mut self, message: &str) -> Self {
        self.message = Some(message.to_owned());
        self
    }

    /// The message when the field is required but empty.
    pub fn required_message(mut self, message: &str) -> Self {
        self.required_message = Some(message.to_owned());
        self
    }

    pub fn nullable(mut self) -> Self {
        self.is_nullable = true;
        self
    }

    pub fn required(self) -> Self {
        self.require("is required")
    }

    /// Requires the field for a reason that the caller checked.
    pub fn required_as(self, problem: &str) -> Self {
        self.require(problem)
    }

    /// Requires the field when another one has one of these values.
    pub fn required_if(self, other: &str, values: &[&str]) -> Self {
        let given = get(self.rules.data, other).map(mixed::text).unwrap_or_default();
        if !values.contains(&given.as_str()) {
            return self;
        }

        self.require(&format!("is required when {} is {given}", other.replace('_', " ")))
    }

    pub fn integer(mut self) -> Self {
        self.is_number = true;
        self.check("must be an integer", |value| whole_number(value).is_some())
    }

    pub fn numeric(mut self) -> Self {
        self.is_number = true;
        self.check("must be a number", |value| numeric(value).is_some())
    }

    pub fn text(self) -> Self {
        self.check("must be a string", Value::is_string)
    }

    pub fn array(self) -> Self {
        self.check("must be an array", |value| value.is_array() || value.is_object())
    }

    pub fn boolean(self) -> Self {
        self.check("must be true or false", |value| {
            value.is_boolean() || matches!(value.as_i64(), Some(0 | 1)) || value == "0" || value == "1"
        })
    }

    /// `gt:0`.
    pub fn above_zero(self) -> Self {
        self.check("must be greater than 0", |value| {
            numeric(value).is_some_and(|value| value > 0.0)
        })
    }

    /// `max`: the highest number, or the longest text.
    pub fn max(self, max: f64) -> Self {
        let is_number = self.is_number;
        let unit = if is_number { "" } else { " characters" };
        let problem = format!("must not be greater than {}{unit}", php::float_to_string(max));

        self.check(&problem, |value| size(value, is_number) <= max)
    }

    /// `max` for a list.
    pub fn max_items(self, max: usize) -> Self {
        self.check(&format!("must not have more than {max} items"), |value| {
            size(value, false) <= max as f64
        })
    }

    /// `min`, for a number.
    pub fn min(self, min: f64) -> Self {
        let problem = format!("must be at least {}", php::float_to_string(min));

        self.check(&problem, |value| size(value, true) >= min)
    }

    pub fn between(self, min: f64, max: f64) -> Self {
        let is_number = self.is_number;
        let unit = if is_number { "" } else { " characters" };
        let problem = format!(
            "must be between {} and {}{unit}",
            php::float_to_string(min),
            php::float_to_string(max)
        );

        self.check(&problem, |value| (min..=max).contains(&size(value, is_number)))
    }

    /// `decimal:0,$places`.
    pub fn decimals(self, places: usize) -> Self {
        let problem = format!("must have 0-{places} decimal places");

        self.check(&problem, |value| {
            let text = mixed::text(value);
            let unsigned = text.strip_prefix(['+', '-']).unwrap_or(&text);
            let (whole, decimals) = unsigned.split_once('.').unwrap_or((unsigned, ""));

            numeric(value).is_some() && is_digits(whole) && is_digits(decimals) && decimals.len() <= places
        })
    }

    /// `digits_between:$min,$max`.
    pub fn digits_between(self, min: usize, max: usize) -> Self {
        let problem = format!("must be between {min} and {max} digits");

        self.check(&problem, |value| {
            let text = mixed::text(value);

            is_digits(&text) && (min..=max).contains(&text.len())
        })
    }

    pub fn one_of(self, allowed: &[&str]) -> Self {
        let message = format!("The selected {} is invalid.", self.label);

        self.check_with(message, |value| {
            !value.is_array() && !value.is_object() && allowed.contains(&mixed::text(value).as_str())
        })
    }

    /// `exists`. Laravel doesn't ask the database about a field that already has an error.
    pub fn selected(self, exists: impl FnOnce(&Value) -> bool) -> Self {
        if self.rules.has(&self.path) {
            return self;
        }
        let message = format!("The selected {} is invalid.", self.label);

        self.check_with(message, exists)
    }

    /// `date_format:Y-m-d`.
    pub fn date(self) -> Self {
        self.check("must match the format Y-m-d", |value| {
            value.as_str().is_some_and(|text| form_date(text).is_some())
        })
    }

    /// `before_or_equal:today`.
    pub fn until_today(self) -> Self {
        self.check("must be a date before or equal to today", |value| {
            any_date(value).is_some_and(|date| date <= clock::today())
        })
    }

    /// `after_or_equal:$other`, another field's date. A missing one allows any.
    pub fn since(self, other: &str) -> Self {
        let earliest = get(self.rules.data, other).filter(|date| !date.is_null());
        let problem = format!("must be a date after or equal to {}", other.replace('_', " "));

        self.check(&problem, |value| {
            earliest.is_none_or(|earliest| match (any_date(value), any_date(earliest)) {
                (Some(date), Some(earliest)) => date >= earliest,
                _ => false,
            })
        })
    }

    /// Any other rule. Laravel skips every rule but the required ones for an empty field.
    pub fn check(self, problem: &str, passes: impl FnOnce(&Value) -> bool) -> Self {
        let message = format!("The {} field {problem}.", self.label);

        self.check_with(message, passes)
    }

    fn check_with(self, message: String, passes: impl FnOnce(&Value) -> bool) -> Self {
        let Some(value) = self.value.filter(|_| !self.is_stopped) else {
            return self;
        };
        let is_skipped = match value {
            Value::Null => self.is_nullable,
            Value::String(text) => php::trim(text).is_empty(),
            _ => false,
        };
        if !is_skipped && !passes(value) {
            let message = self.message.clone().unwrap_or(message);
            self.rules.add(&self.path, message);
        }

        self
    }

    fn require(mut self, problem: &str) -> Self {
        if self.is_stopped || !self.value.is_none_or(mixed::blank) {
            return self;
        }
        let message = self
            .required_message
            .clone()
            .or(self.message.clone())
            .unwrap_or_else(|| format!("The {} field {problem}.", self.label));
        self.rules.add(&self.path, message);
        self.is_stopped = true;

        self
    }
}

/// `validated()`: the fields among these that were sent, as they were sent.
pub fn sent(data: &Value, fields: &[&str]) -> Map<String, Value> {
    fields
        .iter()
        .filter_map(|field| Some(((*field).to_owned(), data.get(field)?.clone())))
        .collect()
}

/// A date that a form field sends: `2026-06-15`, and nothing else.
pub fn form_date(text: &str) -> Option<Date> {
    let bytes = text.as_bytes();
    let has_dashes = bytes.len() == 10 && bytes[4] == b'-' && bytes[7] == b'-';

    has_dashes.then(|| text.parse().ok()).flatten()
}

/// The number that `filter_var($value, FILTER_VALIDATE_INT)` accepts.
fn whole_number(value: &Value) -> Option<i64> {
    match value {
        Value::Bool(value) => value.then_some(1),
        Value::Number(number) => number.as_i64().or_else(|| {
            number
                .as_f64()
                .filter(|number| number.fract() == 0.0)
                .map(|number| number as i64)
        }),
        Value::String(text) => {
            let text = php::trim(text);
            let digits = text.strip_prefix(['+', '-']).unwrap_or(text);
            let is_plain = digits == "0" || !digits.starts_with('0');

            text.parse().ok().filter(|_| is_plain)
        }
        _ => None,
    }
}

/// A date in any of the forms that a form or an import sends.
pub fn any_date(value: &Value) -> Option<Date> {
    let text = php::trim(value.as_str()?);

    text.parse::<Date>()
        .or_else(|_| text.trim_end_matches('Z').parse::<DateTime>().map(|at| at.date()))
        .or_else(|_| Date::strptime("%d-%m-%Y", text))
        .or_else(|_| Date::strptime("%m/%d/%Y", text))
        .ok()
}

/// A date that a form may leave empty. PHP stops at one that it can't read, too.
pub fn optional_date(value: &Value) -> laravel::Result<Option<Date>> {
    if mixed::text(value).trim().is_empty() {
        return Ok(None);
    }

    any_date(value).map(Some).ok_or_else(|| unreadable_date(value))
}

pub fn unreadable_date(value: &Value) -> laravel::Error {
    exceptions::invalid_argument(format!("Could not parse '{}' as a date.", mixed::text(value)))
}

/// [`any_date`], with its time if it has one.
pub fn any_time(value: &Value) -> Option<DateTime> {
    let text = php::trim(value.as_str()?);

    text.parse()
        .ok()
        .or_else(|| any_date(value).map(|date| date.at(0, 0, 0, 0)))
}

/// What `max` and `between` measure.
fn size(value: &Value, is_number: bool) -> f64 {
    match value {
        Value::Array(items) => items.len() as f64,
        Value::Object(items) => items.len() as f64,
        value => numeric(value)
            .filter(|_| is_number)
            .unwrap_or_else(|| mixed::text(value).chars().count() as f64),
    }
}

fn is_digits(text: &str) -> bool {
    text.bytes().all(|byte| byte.is_ascii_digit())
}
