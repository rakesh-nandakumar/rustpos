//! PHP's and Laravel's functions, and what stands in for Blade's.

use std::cmp::Ordering;
use std::fmt;
use std::sync::Arc;

use data::support::clock;
use laravel::time::civil::DateTime;
use minijinja::value::{Object, ObjectRepr, Rest, ValueKind};
use minijinja::{Environment, Error, ErrorKind, Value};

use crate::filters::lists::{entries, furthest, join, values};
use crate::php::{text, truthy};

pub fn add(environment: &mut Environment<'_>) {
    environment.add_function("now", || Value::from_object(Now(clock::now())));
    environment.add_function("max", |args: Rest<Value>| extreme(&args, Ordering::Greater));
    environment.add_function("min", |args: Rest<Value>| extreme(&args, Ordering::Less));
    environment.add_function("merge", merge);
    environment.add_function("css_classes", |entries: Rest<Value>| conditional(&entries, ""));
    environment.add_function("css_styles", |entries: Rest<Value>| conditional(&entries, ";"));
    environment.add_function("asset", |path: &str| {
        laravel::url::to(&format!("/{}", path.trim_start_matches('/')))
    });
    environment.add_function("resource", resource);
}

/// `now()`: prints as PHP stores a time, and answers `now().hour` and the other parts.
#[derive(Debug)]
struct Now(DateTime);

impl Object for Now {
    fn repr(self: &Arc<Self>) -> ObjectRepr {
        ObjectRepr::Plain
    }

    fn get_value(self: &Arc<Self>, key: &Value) -> Option<Value> {
        let part = match key.as_str()? {
            "year" => i64::from(self.0.year()),
            "month" => i64::from(self.0.month()),
            "day" => i64::from(self.0.day()),
            "hour" => i64::from(self.0.hour()),
            "minute" => i64::from(self.0.minute()),
            "second" => i64::from(self.0.second()),
            _ => return None,
        };

        Some(Value::from(part))
    }

    fn render(self: &Arc<Self>, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&clock::format(self.0))
    }
}

fn extreme(args: &[Value], direction: Ordering) -> Result<Value, Error> {
    match args {
        [list] if list.kind() == ValueKind::Seq => Ok(furthest(values(list)?.into_iter(), direction)),
        _ => Ok(furthest(args.iter().cloned(), direction)),
    }
}

/// `array_merge(..)`: the integer keys are numbered again, and a later text key wins.
fn merge(lists: Rest<Value>) -> Result<Value, Error> {
    let mut merged: Vec<(Value, Value)> = Vec::new();
    let mut index = 0;
    for list in lists.iter() {
        for (key, item) in entries(list)? {
            if key.is_integer() {
                merged.push((Value::from(index), item));
                index += 1;
            } else if let Some((_, old)) = merged.iter_mut().find(|(known, _)| *known == key) {
                *old = item;
            } else {
                merged.push((key, item));
            }
        }
    }

    Ok(join(merged))
}

/// `Arr::toCssClasses(['a', 'b' => $on])` as `css_classes("a", {"b": on})`.
fn conditional(list: &[Value], ending: &str) -> Result<Value, Error> {
    let mut kept: Vec<String> = Vec::new();
    for entry in list {
        if entry.kind() != ValueKind::Map {
            kept.push(text(entry));
            continue;
        }
        kept.extend(
            entries(entry)?
                .iter()
                .filter(|(_, on)| truthy(on))
                .map(|(name, _)| text(name)),
        );
    }
    for style in &mut kept {
        *style = format!("{}{ending}", style.strip_suffix(ending).unwrap_or(style));
    }

    Ok(Value::from_safe_string(kept.join(" ")))
}

/// `file_get_contents(resource_path($path))`, for the scripts that views carry in themselves.
fn resource(path: &str) -> Result<String, Error> {
    std::fs::read_to_string(laravel::config().app.resource_path(path))
        .map_err(|error| Error::new(ErrorKind::InvalidOperation, format!("resources/{path}: {error}")))
}
