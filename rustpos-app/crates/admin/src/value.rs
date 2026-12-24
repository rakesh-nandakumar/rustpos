//! Component state: JSON, read the way PHP reads arrays.

use data::support::php;
use laravel::db;
use serde_json::{Map, Value};

/// Reads JSON as PHP would.
pub trait State {
    /// Laravel's `data_get($value, 'customer.name')`: null when a part is missing.
    fn at(&self, path: &str) -> &Value;
    /// `(bool) $value`.
    fn truthy(&self) -> bool;
    /// Laravel's `blank($value)`: null, whitespace or an empty array. `0` and `false` aren't blank.
    fn blank(&self) -> bool;
    /// `(string) $value`.
    fn text(&self) -> String;
    /// `(float) $value`.
    fn float(&self) -> f64;
    /// `(int) $value`.
    fn int(&self) -> i64;
    /// The value as a row's id, or `None` when it's blank or zero.
    fn id(&self) -> Option<u64>;

    /// Laravel's `filled($value)`.
    fn filled(&self) -> bool {
        !self.blank()
    }

    /// The text, or `None` when it's blank: `$value ?: null` for texts.
    fn filled_text(&self) -> Option<String> {
        self.filled().then(|| self.text())
    }
}

impl State for Value {
    fn at(&self, path: &str) -> &Value {
        if path.is_empty() {
            return self;
        }

        path.split('.')
            .try_fold(self, |value, part| match value {
                Value::Object(map) => map.get(part),
                Value::Array(items) => part.parse::<usize>().ok().and_then(|index| items.get(index)),
                _ => None,
            })
            .unwrap_or(&Value::Null)
    }

    fn truthy(&self) -> bool {
        match self {
            Value::Null => false,
            Value::Bool(value) => *value,
            Value::Number(number) => number.as_f64() != Some(0.0),
            Value::String(text) => !text.is_empty() && text != "0",
            Value::Array(items) => !items.is_empty(),
            Value::Object(map) => !map.is_empty(),
        }
    }

    fn blank(&self) -> bool {
        match self {
            Value::Null => true,
            Value::String(text) => text.trim().is_empty(),
            Value::Array(items) => items.is_empty(),
            Value::Object(map) => map.is_empty(),
            Value::Bool(_) | Value::Number(_) => false,
        }
    }

    fn text(&self) -> String {
        match self {
            Value::Null | Value::Bool(false) => String::new(),
            Value::Bool(true) => "1".to_owned(),
            Value::Number(number) => match number.as_i64() {
                Some(integer) => integer.to_string(),
                None => php::float_to_string(number.as_f64().unwrap_or_default()),
            },
            Value::String(text) => text.clone(),
            Value::Array(_) | Value::Object(_) => "Array".to_owned(),
        }
    }

    fn float(&self) -> f64 {
        match self {
            Value::Number(number) => number.as_f64().unwrap_or_default(),
            Value::String(text) => php::float_from_str(text),
            value => f64::from(u8::from(value.truthy())),
        }
    }

    fn int(&self) -> i64 {
        match self {
            Value::Number(number) => number
                .as_i64()
                .unwrap_or_else(|| number.as_f64().unwrap_or_default() as i64),
            Value::String(text) => php::int(text),
            value => i64::from(value.truthy()),
        }
    }

    fn id(&self) -> Option<u64> {
        u64::try_from(self.int()).ok().filter(|id| *id > 0)
    }
}

/// Laravel's `data_set($target, 'items.0.name', $value)`.
pub fn set(target: &mut Value, path: &str, value: Value) {
    let Some((part, rest)) = path
        .split_once('.')
        .map(|(part, rest)| (part, Some(rest)))
        .or(Some((path, None)))
    else {
        return;
    };
    if let (Value::Array(items), Ok(index)) = (&mut *target, part.parse::<usize>()) {
        while items.len() <= index {
            items.push(Value::Null);
        }
        match rest {
            Some(rest) => set(&mut items[index], rest, value),
            None => items[index] = value,
        }
        return;
    }
    if !target.is_object() {
        *target = Value::Object(Map::new());
    }
    let Value::Object(map) = target else { return };
    match rest {
        Some(rest) => set(map.entry(part).or_insert(Value::Null), rest, value),
        None => {
            map.insert(part.to_owned(), value);
        }
    }
}

/// Laravel's `Arr::forget($target, 'data.name')`.
pub fn forget(target: &mut Value, path: &str) {
    let (parent, name) = path.rsplit_once('.').unwrap_or(("", path));
    let parent = parent
        .split('.')
        .filter(|part| !part.is_empty())
        .try_fold(target, |value, part| match value {
            Value::Object(map) => map.get_mut(part),
            Value::Array(items) => part.parse::<usize>().ok().and_then(|index| items.get_mut(index)),
            _ => None,
        });
    match parent {
        Some(Value::Object(map)) => {
            map.shift_remove(name);
        }
        Some(Value::Array(items)) => {
            if let Ok(index) = name.parse::<usize>()
                && index < items.len()
            {
                items.remove(index);
            }
        }
        _ => {}
    }
}

/// Whether `Arr::has($target, $path)`.
pub fn has(target: &Value, path: &str) -> bool {
    path.split('.')
        .try_fold(target, |value, part| match value {
            Value::Object(map) => map.get(part),
            Value::Array(items) => part.parse::<usize>().ok().and_then(|index| items.get(index)),
            _ => None,
        })
        .is_some()
}

/// A repeater's or list's entries, whether PHP would hold them by position or by key.
pub fn entries(value: &Value) -> Vec<(String, Value)> {
    match value {
        Value::Array(items) => items
            .iter()
            .enumerate()
            .map(|(index, item)| (index.to_string(), item.clone()))
            .collect(),
        Value::Object(map) => map.iter().map(|(key, item)| (key.clone(), item.clone())).collect(),
        _ => Vec::new(),
    }
}

/// A database value, as an Eloquent attribute reads: decimals and dates are text.
pub fn from_db(value: &db::Value<'_>) -> Value {
    use db::Value as Db;

    match value {
        Db::Boolean(value) => Value::from(*value),
        Db::SmallInteger(value) => Value::from(*value),
        Db::Integer(value) => Value::from(*value),
        Db::BigInteger(value) => Value::from(*value),
        Db::UnsignedInteger(value) => Value::from(*value),
        Db::Real(value) => Value::from(*value),
        Db::Double(value) => Value::from(*value),
        Db::Text(value) => value
            .as_ref()
            .map_or(Value::Null, |text| Value::String(text.to_string())),
        Db::Decimal(value) => value
            .as_ref()
            .map_or(Value::Null, |decimal| Value::String(decimal.to_string())),
        Db::Date(value) => value.map_or(Value::Null, |date| Value::String(date.to_string())),
        Db::Time(value) => value.map_or(Value::Null, |time| Value::String(time.strftime("%H:%M:%S").to_string())),
        Db::DateTime(value) => value.map_or(Value::Null, |time| {
            Value::String(time.strftime("%Y-%m-%d %H:%M:%S").to_string())
        }),
        Db::Uuid(value) => value.map_or(Value::Null, |id| Value::String(id.to_string())),
        Db::Ulid(value) => value.map_or(Value::Null, |id| Value::String(id.to_string())),
        Db::Json(value) => value
            .as_ref()
            .and_then(|json| serde_json::to_value(json).ok())
            .unwrap_or(Value::Null),
        _ => Value::Null,
    }
}

/// JSON as a value to bind to a query.
pub fn to_db(value: &Value) -> db::Value<'static> {
    match value {
        Value::Null => db::Value::Text(None),
        Value::Bool(value) => (*value).into(),
        Value::Number(number) => match number.as_i64() {
            Some(integer) => integer.into(),
            None => number.as_f64().unwrap_or_default().into(),
        },
        Value::String(text) => text.clone().into(),
        value => value.to_string().into(),
    }
}

/// Options, in order, as `[value, label]` pairs: `pairs([("cash", "Cash"), ("card", "Card")])`.
pub fn pairs<K: Into<Value>, L: Into<Value>>(options: impl IntoIterator<Item = (K, L)>) -> Value {
    options
        .into_iter()
        .map(|(value, label)| Value::Array(vec![value.into(), label.into()]))
        .collect()
}

/// HTML that a closure returns in place of a text: PHP's `new HtmlString($html)`.
pub fn html(text: impl Into<String>) -> Value {
    serde_json::json!({ "html": text.into() })
}

/// The HTML of [`html`], or `None` for any other value.
pub fn html_text(value: &Value) -> Option<&str> {
    match value {
        Value::Object(map) if map.len() == 1 => map.get("html")?.as_str(),
        _ => None,
    }
}
