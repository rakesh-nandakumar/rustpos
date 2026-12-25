//! What `is ...` asks, with PHP's answers.

use std::cmp::Ordering;

use minijinja::value::ValueKind;
use minijinja::{Environment, Error, Value};

use crate::filters::texts::pattern;
use crate::php::{self, compare, is_blank, is_missing, loosely_equal, text, truthy};

pub fn add(environment: &mut Environment<'_>) {
    environment.add_test("truthy", |value: &Value| truthy(value));
    environment.add_test("empty", |value: &Value| !truthy(value));
    environment.add_test("set", |value: &Value| !is_missing(value));
    environment.add_test("null", |value: &Value| is_missing(value));
    environment.add_test("filled", |value: &Value| !is_blank(value));
    environment.add_test("blank", |value: &Value| is_blank(value));
    environment.add_test("array", |value: &Value| {
        matches!(value.kind(), ValueKind::Seq | ValueKind::Map)
    });
    environment.add_test("numeric", |value: &Value| php::is_numeric(value));

    environment.add_test("containing", |value: &Value, part: &Value| {
        text(value).contains(&text(part))
    });
    environment.add_test("starting_with", |value: &Value, part: &Value| {
        text(value).starts_with(&text(part))
    });
    environment.add_test("ending_with", |value: &Value, part: &Value| {
        text(value).ends_with(&text(part))
    });
    environment.add_test("matching", |value: &Value, regex: &str| -> Result<bool, Error> {
        Ok(pattern(regex)?.is_match(&text(value)))
    });
    environment.add_test("loosely_in", |value: &Value, list: &Value| -> Result<bool, Error> {
        Ok(list.values()?.any(|item| loosely_equal(value, &item)))
    });

    environment.add_test("eq", |a: &Value, b: &Value| loosely_equal(a, b));
    environment.add_test("ne", |a: &Value, b: &Value| !loosely_equal(a, b));
    environment.add_test("lt", |a: &Value, b: &Value| compare(a, b) == Some(Ordering::Less));
    environment.add_test("gt", |a: &Value, b: &Value| compare(a, b) == Some(Ordering::Greater));
    environment.add_test("le", |a: &Value, b: &Value| compare(a, b).is_some_and(Ordering::is_le));
    environment.add_test("ge", |a: &Value, b: &Value| compare(a, b).is_some_and(Ordering::is_ge));
}

/// `array_values($list)`, one by one.
pub trait Values {
    fn values(&self) -> Result<impl Iterator<Item = Value>, Error>;
}

impl Values for Value {
    fn values(&self) -> Result<impl Iterator<Item = Value>, Error> {
        let is_map = self.kind() == ValueKind::Map;

        Ok(self.try_iter()?.map(move |item| {
            if is_map {
                self.get_item(&item).unwrap_or_default()
            } else {
                item
            }
        }))
    }
}
