//! Values for JavaScript.

use minijinja::{Environment, Value};

use crate::json::{self, EmptyObject};
use crate::php::truthy;

pub fn add(environment: &mut Environment<'_>) {
    environment.add_filter("js", |value: &Value| Value::from_safe_string(json::script(value)));
    environment.add_filter(
        "json_encode",
        |value: &Value, flags: Option<i64>, _depth: Option<i64>| json::encode(value, flags.unwrap_or(0)),
    );
    environment.add_filter("object", |value: Value| {
        if truthy(&value) {
            value
        } else {
            Value::from_object(EmptyObject)
        }
    });
}
