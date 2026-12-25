//! PHP's arrays and Laravel's collections. A list whose keys are no longer 0, 1, 2 .. becomes a map,
//! as in PHP: the keys matter in `Js::from` and in loops with a key.

use std::cmp::Ordering;

use minijinja::value::{Rest, ValueKind};
use minijinja::{Environment, Error, ErrorKind, State, Value};

use crate::php::{compare, float, is_missing, loosely_equal, number, text, truthy};

type Entries = Vec<(Value, Value)>;

pub fn add(environment: &mut Environment<'_>) {
    environment.add_filter("count", |value: &Value| entries(value).map(|entries| entries.len()));
    environment.add_filter("values", |value: &Value| values(value).map(Value::from));
    environment.add_filter("pairs", |value: &Value| -> Result<Vec<Value>, Error> {
        Ok(entries(value)?
            .into_iter()
            .map(|(key, value)| Value::from(vec![key, value]))
            .collect())
    });
    environment.add_filter("array_keys", |value: &Value| -> Result<Vec<Value>, Error> {
        Ok(entries(value)?.into_iter().map(|(key, _)| key).collect())
    });
    environment.add_filter("array_key_last", |value: &Value| -> Result<Value, Error> {
        Ok(entries(value)?.pop().map_or(Value::from(()), |(key, _)| key))
    });

    environment.add_filter("push", |value: &Value, item: Value| {
        put(value, &[Value::from(())], item)
    });
    environment.add_filter("put", |value: &Value, path: Value, item: Value| match path.kind() {
        ValueKind::Seq => put(value, &path.try_iter()?.collect::<Vec<_>>(), item),
        _ => put(value, &[path], item),
    });

    environment.add_filter("array_filter", |value: &Value| keep(value, |item| Ok(truthy(item))));
    environment.add_filter("where", filter_where);
    environment.add_filter("unique", |value: &Value| {
        let mut seen: Vec<Value> = Vec::new();
        keep(value, |item| {
            let is_new = !seen.iter().any(|known| loosely_equal(known, item));
            seen.push(item.clone());
            Ok(is_new)
        })
    });
    environment.add_filter("take", |value: &Value, count: usize| -> Result<Value, Error> {
        Ok(join(entries(value)?.into_iter().take(count).collect()))
    });
    environment.add_filter("skip", |value: &Value, count: usize| -> Result<Value, Error> {
        Ok(join(entries(value)?.into_iter().skip(count).collect()))
    });
    environment.add_filter("array_slice", array_slice);
    environment.add_filter("array_reverse", |value: &Value| -> Result<Value, Error> {
        let is_list = value.kind() == ValueKind::Seq;
        let reversed = entries(value)?.into_iter().rev();
        Ok(if is_list {
            reversed.map(|(_, item)| item).collect()
        } else {
            join(reversed.collect())
        })
    });
    environment.add_filter("array_flip", |value: &Value| -> Result<Value, Error> {
        Ok(join(
            entries(value)?
                .into_iter()
                .map(|(index, item)| (key(&item), index))
                .collect(),
        ))
    });

    environment.add_filter("first", first);
    environment.add_filter("last", |value: &Value| -> Result<Value, Error> {
        Ok(values(value)?.pop().unwrap_or_else(|| Value::from(())))
    });
    environment.add_filter("search", |value: &Value, wanted: &Value| -> Result<Value, Error> {
        let found = entries(value)?
            .into_iter()
            .find(|(_, item)| loosely_equal(item, wanted));
        Ok(found.map_or(Value::from(false), |(key, _)| key))
    });
    environment.add_filter("pluck", pluck);
    environment.add_filter("key_by", |value: &Value, by: &str| -> Result<Value, Error> {
        Ok(join(
            values(value)?
                .into_iter()
                .map(|item| (key(&dig(&item, by)), item))
                .collect(),
        ))
    });
    environment.add_filter(
        "map",
        |state: &State, value: &Value, filter: &str, args: Rest<Value>| {
            let mapped: Result<Entries, Error> = entries(value)?
                .into_iter()
                .map(|(key, item)| {
                    let args: Vec<Value> = std::iter::once(item).chain(args.iter().cloned()).collect();
                    Ok((key, state.apply_filter(filter, &args)?))
                })
                .collect();
            mapped.map(join)
        },
    );

    environment.add_filter(
        "implode",
        |value: &Value, glue: &str, last: Option<&str>| -> Result<String, Error> {
            let (by, glue) = last.map_or((None, glue), |last| (Some(glue), last));
            let texts: Vec<String> = column(value, by)?.iter().map(text).collect();
            Ok(texts.join(glue))
        },
    );
    environment.add_filter("sum", |value: &Value, by: Option<&str>| -> Result<Value, Error> {
        Ok(sum(&column(value, by)?))
    });
    environment.add_filter("max", |value: &Value, by: Option<&str>| -> Result<Value, Error> {
        Ok(furthest(
            column(value, by)?.into_iter().filter(|item| !is_missing(item)),
            Ordering::Greater,
        ))
    });
    environment.add_filter("min", |value: &Value, by: Option<&str>| -> Result<Value, Error> {
        Ok(furthest(
            column(value, by)?.into_iter().filter(|item| !is_missing(item)),
            Ordering::Less,
        ))
    });
}

/// The keys and values of an array, in order.
pub fn entries(value: &Value) -> Result<Entries, Error> {
    match value.kind() {
        ValueKind::Seq | ValueKind::Iterable => Ok(value
            .try_iter()?
            .enumerate()
            .map(|(index, item)| (Value::from(index), item))
            .collect()),
        ValueKind::Map => Ok(value
            .try_iter()?
            .map(|name| {
                let item = value.get_item(&name).unwrap_or_default();
                (key(&name), item)
            })
            .collect()),
        kind => Err(Error::new(
            ErrorKind::InvalidOperation,
            format!("a list is needed here, not {kind}"),
        )),
    }
}

pub fn values(value: &Value) -> Result<Vec<Value>, Error> {
    Ok(entries(value)?.into_iter().map(|(_, item)| item).collect())
}

/// The array of these keys and values: a list if the keys are 0, 1, 2 .., else a map.
pub fn join(entries: Entries) -> Value {
    let is_list = entries
        .iter()
        .enumerate()
        .all(|(index, (key, _))| key.is_integer() && key.as_usize() == Some(index));
    if is_list {
        entries.into_iter().map(|(_, item)| item).collect()
    } else {
        entries.into_iter().collect()
    }
}

/// A PHP array key: `"5"`, `5.7` and `5` are the same one.
fn key(value: &Value) -> Value {
    match value.kind() {
        ValueKind::String => {
            let text = value.as_str().unwrap_or_default();
            match text.parse::<i64>() {
                Ok(whole) if whole.to_string() == text => Value::from(whole),
                _ => Value::from(text),
            }
        }
        ValueKind::Number | ValueKind::Bool => Value::from(crate::php::int(value)),
        _ => Value::from(text(value)),
    }
}

/// `$value[$name]`, or undefined.
pub fn item(value: &Value, name: &Value) -> Value {
    let name = key(name);
    let found = match (value.kind(), name.as_usize()) {
        // A negative index would count from the end.
        (ValueKind::Seq, Some(index)) => value.get_item_by_index(index).unwrap_or_default(),
        (ValueKind::Map, _) => {
            let found = value.get_item(&name).unwrap_or_default();
            if found.is_undefined() && name.is_integer() {
                value.get_attr(&text(&name)).unwrap_or_default()
            } else {
                found
            }
        }
        _ => Value::UNDEFINED,
    };
    // The framework's `errors` has an empty list for every field without errors.
    if found.kind() == ValueKind::Seq && found.len() == Some(0) && value.kind() == ValueKind::Map {
        let is_there = value.try_iter().into_iter().flatten().any(|known| key(&known) == name);
        return if is_there { found } else { Value::UNDEFINED };
    }

    found
}

fn dig(value: &Value, path: &str) -> Value {
    path.split('.')
        .fold(value.clone(), |value, name| item(&value, &Value::from(name)))
}

fn column(value: &Value, by: Option<&str>) -> Result<Vec<Value>, Error> {
    let values = values(value)?;

    Ok(match by {
        Some(by) => values.iter().map(|item| dig(item, by)).collect(),
        None => values,
    })
}

/// `$value[$path] = $item`, where a null in the path stands for `[]`.
fn put(value: &Value, path: &[Value], new: Value) -> Result<Value, Error> {
    let Some((name, rest)) = path.split_first() else {
        return Ok(new);
    };
    let mut all = if is_missing(value) { Vec::new() } else { entries(value)? };
    let name = if name.is_none() { next_key(&all) } else { key(name) };
    match all.iter_mut().find(|(key, _)| *key == name) {
        Some((_, old)) => *old = put(old, rest, new)?,
        None => all.push((name, put(&Value::UNDEFINED, rest, new)?)),
    }

    Ok(join(all))
}

fn next_key(entries: &Entries) -> Value {
    let last = entries
        .iter()
        .filter(|(key, _)| key.is_integer())
        .filter_map(|(key, _)| key.as_i64())
        .max();

    Value::from(last.map_or(0, |last| last + 1))
}

fn keep(value: &Value, mut wanted: impl FnMut(&Value) -> Result<bool, Error>) -> Result<Value, Error> {
    let mut kept = Vec::new();
    for (key, item) in entries(value)? {
        if wanted(&item)? {
            kept.push((key, item));
        }
    }

    Ok(join(kept))
}

/// `->where($field, $value)` and `->where($field, $operator, $value)`.
fn filter_where(value: &Value, field: &str, operator: Value, wanted: Option<Value>) -> Result<Value, Error> {
    let (operator, wanted) = wanted.map_or(("=".to_owned(), operator.clone()), |wanted| (text(&operator), wanted));

    keep(value, |item| {
        let found = dig(item, field);
        let ordering = compare(&found, &wanted);
        Ok(match operator.as_str() {
            "=" | "==" => ordering == Some(Ordering::Equal),
            "!=" | "<>" => ordering != Some(Ordering::Equal),
            ">" => ordering == Some(Ordering::Greater),
            "<" => ordering == Some(Ordering::Less),
            ">=" => ordering.is_some_and(Ordering::is_ge),
            "<=" => ordering.is_some_and(Ordering::is_le),
            other => {
                return Err(Error::new(
                    ErrorKind::InvalidOperation,
                    format!("`where` doesn't know {other}"),
                ));
            }
        })
    })
}

fn array_slice(value: &Value, from: usize, length: Option<usize>) -> Result<Value, Error> {
    let kept = entries(value)?
        .into_iter()
        .skip(from)
        .take(length.unwrap_or(usize::MAX));
    let mut index = 0;
    // `array_slice` numbers the integer keys again.
    let renumbered = kept.map(|(key, item)| {
        if !key.is_integer() {
            return (key, item);
        }
        index += 1;
        (Value::from(index - 1), item)
    });

    Ok(join(renumbered.collect()))
}

/// `->first()`, and `$errors->first($field)`, where the field may end in `.*`.
fn first(value: &Value, field: Option<&str>) -> Result<Value, Error> {
    let Some(field) = field else {
        return Ok(values(value)?.into_iter().next().unwrap_or_else(|| Value::from(())));
    };
    let is_wanted = |name: &str| match field.strip_suffix('*') {
        Some(start) => name.starts_with(start),
        None => name == field,
    };
    for (name, messages) in entries(value)? {
        if is_wanted(&text(&name)) && messages.kind() == ValueKind::Seq {
            return Ok(values(&messages)?.into_iter().next().unwrap_or_else(|| Value::from("")));
        }
    }

    Ok(Value::from(""))
}

fn pluck(value: &Value, field: &str, by: Option<&str>) -> Result<Value, Error> {
    let plucked = values(value)?.into_iter().enumerate().map(|(index, item)| {
        let found = dig(&item, field);
        let name = by.map_or_else(|| Value::from(index), |by| key(&dig(&item, by)));
        (name, if found.is_undefined() { Value::from(()) } else { found })
    });
    let mut unique: Entries = Vec::new();
    for (name, item) in plucked {
        match unique.iter_mut().find(|(known, _)| by.is_some() && *known == name) {
            Some((_, old)) => *old = item,
            None => unique.push((name, item)),
        }
    }

    Ok(join(unique))
}

/// `array_sum()`: whole numbers give a whole number.
fn sum(values: &[Value]) -> Value {
    let numbers: Vec<Value> = values.iter().map(number).collect();
    if numbers.iter().all(Value::is_integer) {
        return Value::from(numbers.iter().filter_map(Value::as_i64).sum::<i64>());
    }

    Value::from(numbers.iter().map(float).fold(0.0, |total, number| total + number))
}

/// `max()` or `min()`: of equal values, the first one.
pub fn furthest(values: impl Iterator<Item = Value>, direction: Ordering) -> Value {
    values
        .reduce(|best, item| {
            if compare(&item, &best) == Some(direction) {
                item
            } else {
                best
            }
        })
        .unwrap_or_else(|| Value::from(()))
}
