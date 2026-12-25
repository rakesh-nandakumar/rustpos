//! Laravel's validator, on JSON: its rules, their order and their English messages.

use std::cmp::Ordering;
use std::collections::BTreeMap;
use std::sync::LazyLock;

use data::support::exceptions::logic;
use data::support::{php, shared};
use data::tenancy::context::{self, Principal};
use futures_util::future::BoxFuture;
use laravel::db::col;
use laravel::numeric::Decimal;
use laravel::str::Str;
use laravel::validation::InvalidInput;
use regex::Regex;
use serde_json::Value;

use super::tree::is_list;
use super::{Password, dates};
use crate::cx::Cx;
use crate::dynamic::{Boxed, Hook};
use crate::upload::Upload;
use crate::value::{self, State, to_db};

/// One rule of a field.
#[derive(Clone)]
pub(crate) enum Check {
    /// `name:parameter,parameter`.
    Rule {
        name: String,
        parameters: Vec<String>,
    },
    Closure(Hook<Option<String>>),
    Password(Password),
    Unique(Uniqueness),
    /// `->distinct()`, with the field's value in the repeater's other rows.
    Distinct {
        others: Vec<Value>,
        is_required: bool,
    },
    /// The rules of each uploaded file, under the field's name.
    Files {
        name: String,
        checks: Vec<Check>,
    },
}

/// Laravel's `Rule::unique($table, $column)`.
#[derive(Clone)]
pub(crate) struct Uniqueness {
    pub table: &'static str,
    pub column: String,
    /// The key column and value of the row that may have the value: the record itself.
    pub except: Option<(&'static str, Value)>,
    pub condition: Option<std::sync::Arc<dyn Fn(Cx) -> Boxed<laravel::db::Condition> + Send + Sync>>,
}

impl Check {
    pub fn rule<P: Into<String>>(name: &str, parameters: impl IntoIterator<Item = P>) -> Self {
        Self::Rule {
            name: name.to_owned(),
            parameters: parameters.into_iter().map(Into::into).collect(),
        }
    }

    pub fn flag(name: &str) -> Self {
        Self::rule(name, [] as [String; 0])
    }

    /// `ValidationRuleParser::parse()`: a pattern is one parameter; the others are read as CSV.
    pub fn parse(rule: &str) -> Self {
        let Some((name, parameters)) = rule.split_once(':') else {
            return Self::flag(rule.trim());
        };
        match name {
            "regex" | "not_regex" => Self::rule(name, [parameters]),
            name => Self::rule(name, csv(parameters)),
        }
    }

    fn is(&self, rule: &str) -> bool {
        matches!(self, Self::Rule { name, .. } if name == rule)
    }

    /// Whether it says when there must be a file, not what the file is like.
    pub fn is_about_presence(&self) -> bool {
        const PRESENCE: [&str; 3] = ["required_if", "required_with", "required_without"];

        PRESENCE.iter().any(|name| self.is(name))
    }

    /// `isImplicit()`: whether it also runs without a value.
    fn is_implicit(&self) -> bool {
        const IMPLICIT: [&str; 5] = [
            "accepted",
            "required",
            "required_if",
            "required_with",
            "required_without",
        ];

        IMPLICIT.iter().any(|name| self.is(name))
    }
}

/// PHP's `str_getcsv($text)`.
fn csv(text: &str) -> Vec<String> {
    let (mut fields, mut field, mut is_quoted) = (Vec::new(), String::new(), false);
    let mut characters = text.chars().peekable();
    while let Some(character) = characters.next() {
        match character {
            '"' if is_quoted && characters.peek() == Some(&'"') => {
                characters.next();
                field.push('"');
            }
            '"' => is_quoted = !is_quoted,
            ',' if !is_quoted => fields.push(std::mem::take(&mut field)),
            character => field.push(character),
        }
    }
    fields.push(field);

    fields
}

/// A state path with its rules.
pub(crate) struct Target {
    pub path: String,
    /// What the field's closures see.
    pub cx: Cx,
    pub checks: Vec<Check>,
}

impl Target {
    pub fn has(&self, rule: &str) -> bool {
        self.checks.iter().any(|check| check.is(rule))
    }

    fn is_numeric(&self) -> bool {
        ["numeric", "integer", "decimal"].iter().any(|rule| self.has(rule))
    }
}

/// Which of a size rule's messages applies.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Of {
    Numeric,
    Array,
    File,
    String,
}

pub(crate) struct Validator {
    data: Value,
    pub targets: Vec<Target>,
    /// The fields' names in messages, by state path.
    pub names: BTreeMap<String, String>,
    /// The screen's own messages, by state path and rule: `data.name.required`.
    pub messages: BTreeMap<String, String>,
}

/// The messages by state path.
#[derive(Default)]
struct Bag(BTreeMap<String, Vec<String>>);

impl Bag {
    fn add(&mut self, path: &str, message: String) {
        let messages = self.0.entry(path.to_owned()).or_default();
        if !messages.contains(&message) {
            messages.push(message);
        }
    }
}

impl Validator {
    pub fn new(data: Value) -> Self {
        Self {
            data,
            targets: Vec::new(),
            names: BTreeMap::new(),
            messages: BTreeMap::new(),
        }
    }

    /// Runs the rules.
    ///
    /// # Errors
    ///
    /// An `InvalidInput` with the messages, when one of them fails.
    pub async fn finish(&self) -> laravel::Result<()> {
        let mut bag = Bag::default();
        for target in &self.targets {
            for check in &target.checks {
                let failures = self.run(target, check, &bag).await?;
                let stops = !failures.is_empty() && check.is_implicit();
                failures.into_iter().for_each(|message| bag.add(&target.path, message));
                if stops {
                    break;
                }
            }
        }
        let mut invalid = InvalidInput::new();
        for (path, messages) in bag.0 {
            for message in messages {
                invalid.add(path.clone(), message);
            }
        }

        if invalid.is_empty() {
            Ok(())
        } else {
            Err(invalid.into())
        }
    }

    /// The messages of a rule that fails.
    async fn run(&self, target: &Target, check: &Check, bag: &Bag) -> laravel::Result<Vec<String>> {
        let value = self.data.at(&target.path);
        if !self.applies(target, check, value) {
            return Ok(Vec::new());
        }

        match check {
            Check::Rule { name, parameters } => {
                let passes = self.passes(target, name, parameters, value).await?;

                Ok(if passes {
                    Vec::new()
                } else {
                    vec![self.message(target, name, parameters)]
                })
            }
            Check::Closure(check) => {
                let message = check(target.cx.with_state(value.clone())).await?;

                Ok(message
                    .map(|message| self.filled_in(&target.path, message))
                    .into_iter()
                    .collect())
            }
            Check::Password(password) => self.password(target, *password, value).await,
            Check::Unique(_) if bag.0.contains_key(&target.path) => Ok(Vec::new()),
            Check::Unique(unique) => {
                let is_free = unique.is_free(&target.cx, value).await?;

                Ok(if is_free {
                    Vec::new()
                } else {
                    vec![self.message(target, "unique", &[])]
                })
            }
            Check::Distinct { others, is_required } => {
                let message = distinct(value, others, *is_required);

                Ok(message
                    .map(|(rule, default)| self.text(target, rule, default))
                    .into_iter()
                    .collect())
            }
            Check::Files { name, checks } => self.files(target, name, checks, value).await,
        }
    }

    /// `isValidatable()`.
    fn applies(&self, target: &Target, check: &Check, value: &Value) -> bool {
        if check.is_implicit() {
            return true;
        }
        if value.as_str().is_some_and(|text| php::trim(text).is_empty()) || !value::has(&self.data, &target.path) {
            return false;
        }

        !(value.is_null() && target.has("nullable"))
    }

    async fn passes(&self, target: &Target, rule: &str, parameters: &[String], value: &Value) -> laravel::Result<bool> {
        let parameter = parameters.first().map_or("", String::as_str);

        Ok(match rule {
            "" | "nullable" | "bail" | "sometimes" | "file" => true,
            "required" => is_present(value),
            "required_with" => !parameters.iter().any(|path| is_present(self.data.at(path))) || is_present(value),
            "required_without" => parameters.iter().all(|path| is_present(self.data.at(path))) || is_present(value),
            "required_if" => !self.is_required_if(parameters) || is_present(value),
            "accepted" => is_accepted(value),
            "array" => is_list(value),
            "string" => value.is_string(),
            "boolean" => is_boolean(value),
            "numeric" => is_numeric(value),
            "integer" => is_integer(value),
            "decimal" => has_decimals(value, parameters),
            "digits" => digits(value).is_some_and(|digits| compares(&digits, parameter, Ordering::is_eq)),
            "digits_between" => digits(value).is_some_and(|digits| {
                compares(&digits, parameter, Ordering::is_ge)
                    && compares(&digits, parameters.get(1).map_or("", String::as_str), Ordering::is_le)
            }),
            "max_digits" => digits(value).is_some_and(|digits| compares(&digits, parameter, Ordering::is_le)),
            "min_digits" => digits(value).is_some_and(|digits| compares(&digits, parameter, Ordering::is_ge)),
            "size" => compares(size(target.is_numeric(), value), parameter, Ordering::is_eq),
            "min" => compares(size(target.is_numeric(), value), parameter, Ordering::is_ge),
            "max" => compares(size(target.is_numeric(), value), parameter, Ordering::is_le),
            "between" => {
                let size = size(target.is_numeric(), value);
                compares(&size, parameter, Ordering::is_ge)
                    && compares(&size, parameters.get(1).map_or("", String::as_str), Ordering::is_le)
            }
            "gt" => self.compares_to_field(target, value, parameter, Ordering::is_gt),
            "gte" => self.compares_to_field(target, value, parameter, Ordering::is_ge),
            "lt" => self.compares_to_field(target, value, parameter, Ordering::is_lt),
            "lte" => self.compares_to_field(target, value, parameter, Ordering::is_le),
            "in" => is_in(value, parameters, target.has("array")),
            "not_in" => !is_in(value, parameters, target.has("array")),
            "regex" => matches(parameter, value)?,
            "not_regex" => !matches(parameter, value)?,
            "email" => value.as_str().is_some_and(is_email),
            "url" => value.as_str().is_some_and(is_url),
            "alpha_dash" => scalar_matches(&ALPHA_DASH, value),
            "alpha_num" => scalar_matches(&ALPHA_NUM, value),
            "same" => value == self.data.at(parameter),
            "confirmed" => value == self.data.at(&format!("{}_confirmation", target.path)),
            "different" => !value::has(&self.data, parameter) || value != self.data.at(parameter),
            "date" => value
                .as_str()
                .and_then(dates::parse)
                .is_some_and(|date| date.is_calendar_day),
            "after" => self.compares_dates(value, parameter, |one, other| one > other),
            "after_or_equal" => self.compares_dates(value, parameter, |one, other| one >= other),
            "before" => self.compares_dates(value, parameter, |one, other| one < other),
            "before_or_equal" => self.compares_dates(value, parameter, |one, other| one <= other),
            "current_password" => is_current_password(value, parameter).await,
            // They're about an uploaded file, which a value outside an upload isn't.
            "extensions" | "mimetypes" => false,
            rule => return Err(logic(format!("The kit has no validation rule [{rule}]."))),
        })
    }

    /// `validateRequiredIf()`: whether the other field has one of the values.
    fn is_required_if(&self, parameters: &[String]) -> bool {
        let Some((path, values)) = parameters.split_first() else {
            return false;
        };
        if !value::has(&self.data, path) {
            return false;
        }

        match self.data.at(path) {
            Value::Null => values.iter().any(|value| value.eq_ignore_ascii_case("null")),
            Value::Bool(other) => values.iter().any(|value| *value == other.to_string()),
            other => values
                .iter()
                .any(|value| is_loosely(other, &Value::from(value.as_str()))),
        }
    }

    /// `validateGt()` and its like: with another field, or with a number.
    fn compares_to_field(&self, target: &Target, value: &Value, parameter: &str, holds: fn(Ordering) -> bool) -> bool {
        let other = self.data.at(parameter);
        if php::is_numeric(parameter) {
            return other.is_null() && is_numeric(value) && compares(value.text(), parameter, holds);
        }
        if target.is_numeric() && is_numeric(value) && is_numeric(other) {
            return compares(value.text(), &other.text(), holds);
        }
        if std::mem::discriminant(value) != std::mem::discriminant(other) {
            return false;
        }
        let is_numeric = target.is_numeric();

        compares(size(is_numeric, value), &size(is_numeric, other), holds)
    }

    /// `compareDates()`. PHP compares a missing date as `false`.
    fn compares_dates(&self, value: &Value, parameter: &str, holds: fn(i64, i64) -> bool) -> bool {
        if !value.is_string() && !value.is_number() {
            return false;
        }
        let date = dates::seconds(&value.text());
        let other = dates::seconds(parameter).or_else(|| match self.data.at(parameter) {
            Value::Null => None,
            other => dates::seconds(&other.text()),
        });

        match (date, other) {
            (Some(date), Some(other)) => holds(date, other),
            (date, other) => {
                let truth = |date: Option<i64>| i64::from(date.is_some_and(|date| date != 0));
                holds(truth(date), truth(other))
            }
        }
    }

    /// Laravel's `Password` rule, whose failures come together.
    async fn password(&self, target: &Target, rule: Password, value: &Value) -> laravel::Result<Vec<String>> {
        let mut failures = Vec::new();
        if !value.is_string() {
            failures.push(self.message(target, "string", &[]));
        }
        let size = [rule.min.to_string()];
        if !compares(self::size(false, value), &size[0], Ordering::is_ge) {
            failures.push(self.message(target, "min", &size));
        }
        if let Some(text) = value.as_str() {
            let parts = [
                (rule.needs_mixed_case, &MIXED_CASE, "password.mixed"),
                (rule.needs_letters, &LETTERS, "password.letters"),
                (rule.needs_symbols, &SYMBOLS, "password.symbols"),
                (rule.needs_numbers, &NUMBERS, "password.numbers"),
            ];
            for (_, _, name) in parts
                .iter()
                .filter(|(is_needed, pattern, _)| *is_needed && !pattern.is_match(text))
            {
                failures.push(self.message(target, name, &[]));
            }
        }
        if failures.is_empty() && rule.is_uncompromised && has_leaked(&value.text()).await {
            failures.push(self.message(target, "password.uncompromised", &[]));
        }

        Ok(failures)
    }

    /// The first message about an uploaded file. The names of stored ones have no rules.
    fn files<'a>(
        &'a self,
        target: &'a Target,
        name: &'a str,
        checks: &'a [Check],
        value: &'a Value,
    ) -> BoxFuture<'a, laravel::Result<Vec<String>>> {
        Box::pin(async move {
            for (_, file) in value::entries(value) {
                let Some(upload) = Upload::from_state(&file).await? else {
                    continue;
                };
                for check in checks {
                    let message = match check {
                        Check::Rule { name: rule, parameters } if !upload.passes(rule, parameters)? => {
                            let message = self.template(&target.path, rule, Of::File);
                            Some(fill(message, name).replace(":values", &parameters.join(", ")))
                                .map(|message| self.with_parameters(message, target, rule, parameters))
                        }
                        Check::Closure(check) => check(target.cx.with_state(file.clone()))
                            .await?
                            .map(|message| fill(message, name)),
                        _ => None,
                    };
                    if message.is_some() {
                        return Ok(message.into_iter().collect());
                    }
                }
            }

            Ok(Vec::new())
        })
    }

    // Messages.

    fn message(&self, target: &Target, rule: &str, parameters: &[String]) -> String {
        let of = match () {
            () if target.is_numeric() => Of::Numeric,
            () if target.has("array") => Of::Array,
            () => Of::String,
        };
        let message = self.filled_in(&target.path, self.template(&target.path, rule, of));

        self.with_parameters(message, target, rule, parameters)
    }

    /// The screen's own message, or Laravel's.
    fn template(&self, path: &str, rule: &str, of: Of) -> String {
        self.messages
            .get(&format!("{path}.{rule}"))
            .cloned()
            .unwrap_or_else(|| default_message(rule, of).to_owned())
    }

    /// A message that isn't one of Laravel's rules.
    fn text(&self, target: &Target, rule: &str, default: &str) -> String {
        let message = self
            .messages
            .get(&format!("{}.{rule}", target.path))
            .map_or(default, String::as_str);

        self.filled_in(&target.path, message.to_owned())
    }

    fn filled_in(&self, path: &str, message: String) -> String {
        let message = fill(message, &self.name(path));
        if !message.contains(":input") {
            return message;
        }
        match self.data.at(path) {
            Value::Array(_) | Value::Object(_) => message,
            value => message.replace(":input", &displayed(value)),
        }
    }

    /// `getDisplayableAttribute()`.
    fn name(&self, path: &str) -> String {
        self.names
            .get(path)
            .cloned()
            .unwrap_or_else(|| path.snake().replace('_', " "))
    }

    /// Laravel's `ReplacesAttributes`.
    fn with_parameters(&self, message: String, target: &Target, rule: &str, parameters: &[String]) -> String {
        let parameter = |index: usize| parameters.get(index).map_or("", String::as_str);

        match rule {
            "min" | "min_digits" => message.replace(":min", parameter(0)),
            "max" | "max_digits" => message.replace(":max", parameter(0)),
            "size" => message.replace(":size", parameter(0)),
            "digits" => message.replace(":digits", parameter(0)),
            "between" | "digits_between" => message.replace(":min", parameter(0)).replace(":max", parameter(1)),
            "decimal" => message.replace(":decimal", &parameters.join("-")),
            "after" | "after_or_equal" | "before" | "before_or_equal" => {
                let is_date = dates::seconds(parameter(0)).is_some_and(|seconds| seconds != 0);
                message.replace(
                    ":date",
                    &if is_date {
                        parameter(0).to_owned()
                    } else {
                        self.name(parameter(0))
                    },
                )
            }
            "gt" | "gte" | "lt" | "lte" => {
                let shown = match self.data.at(parameter(0)) {
                    Value::Null => self.name(parameter(0)),
                    other => size(target.is_numeric(), other),
                };
                message.replace(":value", &shown)
            }
            "same" | "different" => with_case(message, "other", &self.name(parameter(0))),
            "required_if" => {
                let message = with_case(message, "other", &self.name(parameter(0)));
                with_case(message, "value", &displayed(self.data.at(parameter(0))))
            }
            "required_with" | "required_without" => {
                let names: Vec<_> = parameters.iter().map(|path| self.name(path)).collect();
                with_list(message, &names, " / ")
            }
            "in" | "not_in" | "extensions" | "mimetypes" => with_list(message, parameters, ", "),
            _ => message,
        }
    }
}

impl Uniqueness {
    async fn is_free(&self, cx: &Cx, value: &Value) -> laravel::Result<bool> {
        let mut query = shared::table(self.table).filter(col(self.column.clone()).eq(to_db(value)));
        if let Some((column, key)) = &self.except {
            query = query.filter(col(*column).ne(to_db(key)));
        }
        if let Some(condition) = &self.condition {
            query = query.filter(condition(cx.clone()).await?);
        }

        Ok(!query.exists().await?)
    }
}

/// `:attribute`, as the message writes it.
fn fill(message: String, name: &str) -> String {
    message
        .replace(":attribute", name)
        .replace(":ATTRIBUTE", &name.to_uppercase())
        .replace(":Attribute", &ucfirst(name))
}

/// `replaceWhileKeepingCase()`.
fn with_case(message: String, placeholder: &str, value: &str) -> String {
    message
        .replace(&format!(":{placeholder}"), value)
        .replace(&format!(":{}", placeholder.to_uppercase()), &value.to_uppercase())
        .replace(&format!(":{}", ucfirst(placeholder)), &ucfirst(value))
}

fn with_list(message: String, values: &[String], separator: &str) -> String {
    let list = values.join(separator);
    let upper_first: Vec<_> = values.iter().map(|value| ucfirst(value)).collect();

    message
        .replace(":values", &list)
        .replace(":VALUES", &list.to_uppercase())
        .replace(":Values", &upper_first.join(separator))
}

fn ucfirst(text: &str) -> String {
    let mut characters = text.chars();

    characters
        .next()
        .map(|first| first.to_uppercase().chain(characters).collect())
        .unwrap_or_default()
}

/// `getDisplayableValue()`.
fn displayed(value: &Value) -> String {
    match value {
        Value::Array(_) | Value::Object(_) => "array".to_owned(),
        Value::Bool(value) => value.to_string(),
        Value::Null => "empty".to_owned(),
        value => value.text(),
    }
}

/// `validateRequired()`.
fn is_present(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::String(text) => !php::trim(text).is_empty(),
        Value::Array(items) => !items.is_empty(),
        Value::Object(items) => !items.is_empty(),
        Value::Bool(_) | Value::Number(_) => true,
    }
}

fn is_accepted(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_i64() == Some(1),
        Value::String(text) => matches!(text.as_str(), "yes" | "on" | "1" | "true"),
        _ => false,
    }
}

fn is_boolean(value: &Value) -> bool {
    match value {
        Value::Bool(_) => true,
        Value::Number(number) => matches!(number.as_i64(), Some(0 | 1)),
        Value::String(text) => matches!(text.as_str(), "0" | "1"),
        _ => false,
    }
}

fn is_numeric(value: &Value) -> bool {
    match value {
        Value::Number(_) => true,
        Value::String(text) => php::is_numeric(text),
        _ => false,
    }
}

/// `filter_var($value, FILTER_VALIDATE_INT)`.
fn is_integer(value: &Value) -> bool {
    if is_list(value) {
        return false;
    }
    let text = value.text();
    let digits = php::trim(&text);
    let digits = digits.strip_prefix(['+', '-']).unwrap_or(digits);
    let is_plain = digits == "0" || (!digits.starts_with('0') && !digits.is_empty());

    is_plain && digits.bytes().all(|byte| byte.is_ascii_digit()) && php::trim(&text).parse::<i64>().is_ok()
}

fn has_decimals(value: &Value, parameters: &[String]) -> bool {
    static NUMBER: LazyLock<Regex> = LazyLock::new(|| pattern(r"^[+-]?[0-9]*\.?([0-9]*)$"));

    if !is_numeric(value) {
        return false;
    }
    let text = value.text();
    let Some(places) = NUMBER.captures(&text).map(|parts| parts[1].len().to_string()) else {
        return false;
    };

    match parameters {
        [exactly] => compares(places, exactly, Ordering::is_eq),
        [least, most, ..] => compares(&places, least, Ordering::is_ge) && compares(&places, most, Ordering::is_le),
        [] => false,
    }
}

/// How many digits a value has, when it has nothing else.
fn digits(value: &Value) -> Option<String> {
    let text = value.text();

    (!is_list(value) && text.bytes().all(|byte| byte.is_ascii_digit())).then(|| text.len().to_string())
}

/// `getSize()`: a number itself, how many items a list has, or how many characters a text has.
fn size(is_numeric_field: bool, value: &Value) -> String {
    match value {
        value if is_numeric_field && is_numeric(value) => php::trim(&value.text()).to_owned(),
        Value::Array(items) => items.len().to_string(),
        Value::Object(items) => items.len().to_string(),
        value => value.text().chars().count().to_string(),
    }
}

/// Compares two numbers exactly. A text that isn't a number never compares.
fn compares(one: impl AsRef<str>, other: &str, holds: fn(Ordering) -> bool) -> bool {
    let number = |text: &str| php::trim(text).trim_start_matches('+').parse::<Decimal>().ok();

    match (number(one.as_ref()), number(other)) {
        (Some(one), Some(other)) => holds(one.cmp(&other)),
        _ => false,
    }
}

/// `validateIn()`, which compares as PHP's `==` does.
fn is_in(value: &Value, accepted: &[String], is_array: bool) -> bool {
    let is_accepted = |value: &Value| accepted.iter().any(|known| *known == value.text());
    if is_list(value) {
        let items = value::entries(value);

        return is_array && items.iter().all(|(_, item)| !is_list(item) && is_accepted(item));
    }
    let text = Value::from(value.text());

    accepted
        .iter()
        .any(|known| is_loosely(&text, &Value::from(known.as_str())))
}

/// PHP's `==` of two scalars.
fn is_loosely(one: &Value, other: &Value) -> bool {
    match (one, other) {
        (Value::Bool(one), other) | (other, Value::Bool(one)) => *one == other.truthy(),
        (Value::Null, other) | (other, Value::Null) => match other {
            Value::String(text) => text.is_empty(),
            other => !other.truthy(),
        },
        (one, other) if is_list(one) || is_list(other) => one == other,
        (one, other) if is_numeric(one) && is_numeric(other) => compares(one.text(), &other.text(), Ordering::is_eq),
        (one, other) => one.text() == other.text(),
    }
}

/// `->distinct()`: the rule that fails, with its message.
fn distinct(value: &Value, others: &[Value], is_required: bool) -> Option<(&'static str, &'static str)> {
    const DUPLICATE: (&str, &str) = ("distinct", "The :attribute field has a duplicate value.");

    if value.blank() || others.is_empty() {
        return None;
    }

    match value {
        Value::Bool(is_chosen) => match (is_chosen, others.iter().any(State::truthy)) {
            (true, true) => Some((
                "distinct.only_one_must_be_selected",
                "Only one :attribute field must be selected.",
            )),
            (false, false) if is_required => Some((
                "distinct.must_be_selected",
                "At least one :attribute field must be selected.",
            )),
            _ => None,
        },
        Value::Array(_) | Value::Object(_) => {
            let own: Vec<_> = value::entries(value).iter().map(|(_, item)| item.text()).collect();
            let is_shared = |other: &Value| value::entries(other).iter().any(|(_, item)| own.contains(&item.text()));

            others.iter().any(is_shared).then_some(DUPLICATE)
        }
        value => others.iter().any(|other| is_loosely(other, value)).then_some(DUPLICATE),
    }
}

/// `preg_match($pattern, $value) > 0`, for a pattern with its delimiters and flags.
fn matches(expression: &str, value: &Value) -> laravel::Result<bool> {
    if !value.is_string() && !value.is_number() {
        return Ok(false);
    }
    let invalid = || logic(format!("The kit can't read the pattern [{expression}]."));
    let delimiter = expression.chars().next().ok_or_else(invalid)?;
    let (body, flags) = expression[delimiter.len_utf8()..]
        .rsplit_once(delimiter)
        .ok_or_else(invalid)?;
    let has = |flag: char| flags.contains(flag);
    let pattern = regex::RegexBuilder::new(body)
        .case_insensitive(has('i'))
        .multi_line(has('m'))
        .dot_matches_new_line(has('s'))
        .ignore_whitespace(has('x'))
        .build()
        .map_err(|_| invalid())?;
    let text = value.text();

    // PHP's `$` also matches before a line break at the end.
    Ok(pattern.is_match(&text) || (!has('D') && text.strip_suffix('\n').is_some_and(|text| pattern.is_match(text))))
}

fn pattern(pattern: &str) -> Regex {
    Regex::new(pattern).expect("the pattern is valid")
}

static ALPHA_DASH: LazyLock<Regex> = LazyLock::new(|| pattern(r"^[\pL\pM\pN_-]+$"));
static ALPHA_NUM: LazyLock<Regex> = LazyLock::new(|| pattern(r"^[\pL\pM\pN]+$"));
static MIXED_CASE: LazyLock<Regex> = LazyLock::new(|| pattern(r"(\p{Ll}+.*\p{Lu})|(\p{Lu}+.*\p{Ll})"));
static LETTERS: LazyLock<Regex> = LazyLock::new(|| pattern(r"\pL"));
static SYMBOLS: LazyLock<Regex> = LazyLock::new(|| pattern(r"\p{Z}|\p{S}|\p{P}"));
static NUMBERS: LazyLock<Regex> = LazyLock::new(|| pattern(r"\pN"));

fn scalar_matches(pattern: &Regex, value: &Value) -> bool {
    (value.is_string() || value.is_number()) && pattern.is_match(&value.text())
}

/// Laravel's `email`, the RFC's syntax: `user@localhost` is an address.
pub fn is_email(text: &str) -> bool {
    static ADDRESS: LazyLock<Regex> = LazyLock::new(|| {
        let atom = r"[A-Za-z0-9!#$%&'*+/=?^_`{|}~\x{80}-\x{10FFFF}-]+";
        let quoted = r#""(?:[^"\\\r\n]|\\.)*""#;
        let label = r"[A-Za-z0-9_\x{80}-\x{10FFFF}](?:[A-Za-z0-9_\x{80}-\x{10FFFF}-]*[A-Za-z0-9_\x{80}-\x{10FFFF}])?";

        pattern(&format!(
            r"^(?:{atom}(?:\.{atom})*|{quoted})@(?:{label}(?:\.{label})*|\[[^\[\]\\]+\])$"
        ))
    });

    ADDRESS.is_match(text)
}

/// `Str::isUrl($value)`.
fn is_url(text: &str) -> bool {
    static URL: LazyLock<Regex> = LazyLock::new(|| pattern(&include_str!("url.regex").replace(['\r', '\n'], "")));

    URL.is_match(text)
}

async fn is_current_password(value: &Value, guard: &str) -> bool {
    let context = context::current();
    let principal = match guard {
        "web" => context.web_user().map(Principal::User),
        "central" => context
            .principal()
            .filter(|principal| matches!(principal, Principal::Central(_))),
        _ => context.principal(),
    };
    let hash = match principal {
        Some(Principal::User(user)) => user.password.clone(),
        Some(Principal::Central(admin)) => admin.password.clone(),
        None => return false,
    };

    laravel::hash::check(value.text(), hash).await
}

/// `NotPwnedVerifier`: only the first five characters of the hash leave the server. When the
/// service doesn't answer, the password passes.
async fn has_leaked(password: &str) -> bool {
    use sha1::{Digest, Sha1};

    if password.is_empty() || password == "0" {
        return true;
    }
    let hash: String = Sha1::digest(password)
        .iter()
        .map(|byte| format!("{byte:02X}"))
        .collect();
    let (prefix, suffix) = hash.split_at(5);
    let answer = laravel::http::client::get(format!("https://api.pwnedpasswords.com/range/{prefix}"))
        .header("Add-Padding", "true")
        .await;
    let answer = match answer {
        Ok(answer) if answer.successful() => answer,
        Ok(_) => return false,
        Err(error) => {
            laravel::report(error);
            return false;
        }
    };
    let is_same = |line: &str| {
        let (known, count) = line.trim().split_once(':')?;
        Some(known == suffix && count.trim().parse::<u64>().ok()? > 0)
    };

    answer.text().lines().any(|line| is_same(line).unwrap_or_default())
}

/// `lang/en/validation.php`.
fn default_message(rule: &str, of: Of) -> &'static str {
    let by_size = |array, file, numeric, string| match of {
        Of::Array => array,
        Of::File => file,
        Of::Numeric => numeric,
        Of::String => string,
    };

    match rule {
        "accepted" => "The :attribute field must be accepted.",
        "after" => "The :attribute field must be a date after :date.",
        "after_or_equal" => "The :attribute field must be a date after or equal to :date.",
        "alpha_dash" => "The :attribute field must only contain letters, numbers, dashes, and underscores.",
        "alpha_num" => "The :attribute field must only contain letters and numbers.",
        "array" => "The :attribute field must be an array.",
        "before" => "The :attribute field must be a date before :date.",
        "before_or_equal" => "The :attribute field must be a date before or equal to :date.",
        "between" => by_size(
            "The :attribute field must have between :min and :max items.",
            "The :attribute field must be between :min and :max kilobytes.",
            "The :attribute field must be between :min and :max.",
            "The :attribute field must be between :min and :max characters.",
        ),
        "boolean" => "The :attribute field must be true or false.",
        "confirmed" => "The :attribute field confirmation does not match.",
        "current_password" => "The password is incorrect.",
        "date" => "The :attribute field must be a valid date.",
        "decimal" => "The :attribute field must have :decimal decimal places.",
        "different" => "The :attribute field and :other must be different.",
        "digits" => "The :attribute field must be :digits digits.",
        "digits_between" => "The :attribute field must be between :min and :max digits.",
        "email" => "The :attribute field must be a valid email address.",
        "extensions" => "The :attribute field must have one of the following extensions: :values.",
        "gt" => by_size(
            "The :attribute field must have more than :value items.",
            "The :attribute field must be greater than :value kilobytes.",
            "The :attribute field must be greater than :value.",
            "The :attribute field must be greater than :value characters.",
        ),
        "gte" => by_size(
            "The :attribute field must have :value items or more.",
            "The :attribute field must be greater than or equal to :value kilobytes.",
            "The :attribute field must be greater than or equal to :value.",
            "The :attribute field must be greater than or equal to :value characters.",
        ),
        "in" | "not_in" => "The selected :attribute is invalid.",
        "integer" => "The :attribute field must be an integer.",
        "lt" => by_size(
            "The :attribute field must have less than :value items.",
            "The :attribute field must be less than :value kilobytes.",
            "The :attribute field must be less than :value.",
            "The :attribute field must be less than :value characters.",
        ),
        "lte" => by_size(
            "The :attribute field must not have more than :value items.",
            "The :attribute field must be less than or equal to :value kilobytes.",
            "The :attribute field must be less than or equal to :value.",
            "The :attribute field must be less than or equal to :value characters.",
        ),
        "max" => by_size(
            "The :attribute field must not have more than :max items.",
            "The :attribute field must not be greater than :max kilobytes.",
            "The :attribute field must not be greater than :max.",
            "The :attribute field must not be greater than :max characters.",
        ),
        "max_digits" => "The :attribute field must not have more than :max digits.",
        "mimetypes" => "The :attribute field must be a file of type: :values.",
        "min" => by_size(
            "The :attribute field must have at least :min items.",
            "The :attribute field must be at least :min kilobytes.",
            "The :attribute field must be at least :min.",
            "The :attribute field must be at least :min characters.",
        ),
        "min_digits" => "The :attribute field must have at least :min digits.",
        "numeric" => "The :attribute field must be a number.",
        "password.letters" => "The :attribute field must contain at least one letter.",
        "password.mixed" => "The :attribute field must contain at least one uppercase and one lowercase letter.",
        "password.numbers" => "The :attribute field must contain at least one number.",
        "password.symbols" => "The :attribute field must contain at least one symbol.",
        "password.uncompromised" => {
            "The given :attribute has appeared in a data leak. Please choose a different :attribute."
        }
        "regex" | "not_regex" => "The :attribute field format is invalid.",
        "required" => "The :attribute field is required.",
        "required_if" => "The :attribute field is required when :other is :value.",
        "required_with" => "The :attribute field is required when :values is present.",
        "required_without" => "The :attribute field is required when :values is not present.",
        "same" => "The :attribute field must match :other.",
        "size" => by_size(
            "The :attribute field must contain :size items.",
            "The :attribute field must be :size kilobytes.",
            "The :attribute field must be :size.",
            "The :attribute field must be :size characters.",
        ),
        "string" => "The :attribute field must be a string.",
        "unique" => "The :attribute has already been taken.",
        "url" => "The :attribute field must be a valid URL.",
        _ => "The :attribute field is invalid.",
    }
}
