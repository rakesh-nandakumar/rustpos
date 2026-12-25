//! Null, missing values and casts.

use minijinja::value::ValueKind;
use minijinja::{Environment, Error, ErrorKind, Value};

use super::lists::{item, join};
use crate::php::{self, escape, is_missing, truthy};

pub fn add(environment: &mut Environment<'_>) {
    environment.add_filter(
        "coalesce",
        |value: Value, other: Value| if is_missing(&value) { other } else { value },
    );
    environment.add_filter(
        "or_else",
        |value: Value, other: Value| if truthy(&value) { value } else { other },
    );
    environment.add_filter(
        "opt",
        |value: Value| if value.is_undefined() { Value::from(()) } else { value },
    );
    environment.add_filter("at", |value: &Value, key: &Value| item(value, key));
    environment.add_filter("dig", dig);

    environment.add_filter("string", |value: &Value| php::text(value));
    environment.add_filter("num", |value: &Value| php::number(value));
    environment.add_filter("int", |value: &Value| php::int(value));
    environment.add_filter("float", |value: &Value| php::float(value));
    environment.add_filter("array", |value: Value| match value.kind() {
        ValueKind::Undefined | ValueKind::None => join(Vec::new()),
        ValueKind::Seq | ValueKind::Map => value,
        _ => Value::from(vec![value]),
    });

    environment.add_filter("e", escaped);
    environment.add_filter("escape", escaped);
    environment.add_filter("safe", |value: &Value| Value::from_safe_string(php::text(value)));
}

/// `data_get($value, 'a.b')`.
fn dig(value: Value, path: &str) -> Value {
    path.split('.')
        .fold(value, |value, key| item(&value, &Value::from(key)))
}

/// `e($value)`: a value that is HTML already stays as it is.
fn escaped(value: Value) -> Result<Value, Error> {
    if value.is_undefined() {
        return Err(Error::from(ErrorKind::UndefinedError));
    }
    if value.is_safe() {
        return Ok(value);
    }

    Ok(Value::from_safe_string(escape(&php::text(&value))))
}
