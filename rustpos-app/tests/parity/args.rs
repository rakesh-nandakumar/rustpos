//! A step's arguments, with the scenario's special forms (`$ref`, `$model`, `$query`…) resolved.

use app::support::{php, shared};
use app::tenancy::Scoped;
use laravel::db::{self, col};
use laravel::time::civil::DateTime;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

/// What earlier steps returned, for `$ref`, and the scenario's session values.
pub struct Results {
    setup: Value,
    steps: Vec<Value>,
    session: Value,
}

impl Results {
    pub fn new(setup: &Value, session: &Value) -> Self {
        let results = setup.as_array().into_iter().flatten();

        Self {
            setup: results
                .map(|step| json!({ "result": from_golden(&step["result"]) }))
                .collect(),
            steps: Vec::new(),
            session: session.clone(),
        }
    }

    pub fn push(&mut self, result: &Value) {
        self.steps.push(json!({ "result": result }));
    }
}

/// Turns PHP's recorded models into what [`model`] returns, with their loaded relations.
fn from_golden(value: &Value) -> Value {
    match value {
        Value::Array(items) => items.iter().map(from_golden).collect(),
        Value::Object(map) if map.contains_key("$object") => from_golden(&map["props"]),
        Value::Object(map) if map.contains_key("$model") => json!({
            "$model": map["$model"],
            "key": map["attributes"]["id"],
            "relations": from_golden(&value["relations"]),
        }),
        Value::Object(map) => map
            .iter()
            .map(|(key, value)| (key.clone(), from_golden(value)))
            .collect(),
        value => value.clone(),
    }
}

/// Read an argument by its position and its PHP parameter name, since a scenario may use either.
pub struct Args {
    values: Value,
    session: Value,
}

impl From<Value> for Args {
    /// Arguments that are resolved already.
    fn from(values: Value) -> Self {
        Self {
            values,
            session: Value::Null,
        }
    }
}

impl Args {
    pub async fn resolve(args: &Value, results: &Results) -> laravel::Result<Self> {
        Ok(Self {
            values: Box::pin(resolve(args, results)).await?,
            session: results.session.clone(),
        })
    }

    /// A value of the scenario's PHP session, for a Rust function that takes it as a parameter.
    pub fn session(&self, name: &str) -> &Value {
        &self.session[name]
    }

    /// The argument, or null when the scenario leaves it out.
    pub fn get(&self, index: usize, name: &str) -> &Value {
        match &self.values {
            Value::Array(items) => items.get(index),
            Value::Object(map) => map.get(name),
            _ => None,
        }
        .unwrap_or(&Value::Null)
    }

    /// The argument as the type that the Rust function takes.
    pub fn to<T: DeserializeOwned>(&self, index: usize, name: &str) -> T {
        let value = self.get(index, name);

        serde_json::from_value(value.clone())
            .unwrap_or_else(|error| panic!("argument {index} `{name}` = {value}: {error}"))
    }

    pub fn text(&self, index: usize, name: &str) -> String {
        self.to(index, name)
    }

    pub fn float(&self, index: usize, name: &str) -> f64 {
        self.optional_float(index, name).unwrap_or_default()
    }

    pub fn optional_float(&self, index: usize, name: &str) -> Option<f64> {
        match self.get(index, name) {
            Value::Null => None,
            Value::String(text) => Some(php::float_from_str(text)),
            value => value.as_f64(),
        }
    }

    pub fn time(&self, index: usize, name: &str) -> DateTime {
        self.text(index, name).parse().expect("the argument is a date and time")
    }

    /// The model that a `$model` or `$ref` argument names, read again from the database.
    pub async fn model<M: Scoped>(&self, index: usize, name: &str) -> laravel::Result<M>
    where
        M::Key: DeserializeOwned,
    {
        if let Some(model) = self.optional_model(index, name).await? {
            return Ok(model);
        }

        // PHP still holds a model whose row is gone. The function under test looks the row up again
        // and finds nothing, as here.
        let value = self.get(index, name);
        assert!(!value.is_null(), "argument {index} `{name}` is null");
        M::unscoped()
            .find_or_fail(serde_json::from_value::<M::Key>(value["key"].clone())?)
            .await
    }

    pub async fn optional_model<M: Scoped>(&self, index: usize, name: &str) -> laravel::Result<Option<M>>
    where
        M::Key: DeserializeOwned,
    {
        let value = self.get(index, name);
        if value.is_null() {
            return Ok(None);
        }
        assert_eq!(value["$model"], M::PHP_CLASS, "argument {index} `{name}`");
        let key: M::Key = serde_json::from_value(value["key"].clone())?;

        M::unscoped().filter(M::META.key.eq(key)).first().await
    }
}

/// A returned model. Its row is compared with the other changed rows, so only its key is here.
pub fn model<M: Scoped>(model: &M) -> Value {
    let key = M::META.key.name();
    let field = M::META
        .columns
        .iter()
        .find(|field| field.name == key)
        .expect("a model has its key");
    let key = match (field.value)(model) {
        db::Value::UnsignedInteger(key) => json!(key),
        db::Value::Integer(key) => json!(key),
        db::Value::Text(key) => json!(key),
        key => panic!("{}'s key is {key:?}", M::PHP_CLASS),
    };

    json!({ "$model": M::PHP_CLASS, "key": key })
}

pub fn models<M: Scoped>(models: &[M]) -> Value {
    models.iter().map(model).collect()
}

async fn resolve(value: &Value, results: &Results) -> laravel::Result<Value> {
    let map = match value {
        Value::Array(items) => {
            let mut resolved = Vec::with_capacity(items.len());
            for item in items {
                resolved.push(Box::pin(resolve(item, results)).await?);
            }
            return Ok(Value::Array(resolved));
        }
        Value::Object(map) => map,
        value => return Ok(value.clone()),
    };

    if let Some(path) = map.get("$ref").and_then(Value::as_str) {
        return reference(path, results).await;
    }
    if let Some(class) = map.get("$model").and_then(Value::as_str) {
        let mut query = shared::table(table_of(class));
        for (column, value) in map.get("where").and_then(Value::as_object).into_iter().flatten() {
            let value = Box::pin(resolve(value, results)).await?;
            query = if value.is_null() {
                query.filter(col(column.clone()).is_null())
            } else {
                query.filter(col(column.clone()).eq(scalar(&value)))
            };
        }
        let key: u64 = query
            .order_by(col("id"))
            .value("id")
            .await?
            .unwrap_or_else(|| panic!("no {class} matches {}", map["where"]));

        return Ok(json!({ "$model": class, "key": key }));
    }
    if let Some(sql) = map.get("$query").and_then(Value::as_str) {
        let mut query = shared::connection()?.query(db::AssertSqlSafe(format!("SELECT CAST(({sql}) AS CHAR)")));
        for binding in map.get("bindings").and_then(Value::as_array).into_iter().flatten() {
            query = query.bind(scalar(&Box::pin(resolve(binding, results)).await?));
        }
        let text: Option<String> = query.scalar::<Option<String>>().await?.flatten();

        // A number stays a number, as PDO returns it.
        return Ok(text.map_or(Value::Null, |text| {
            text.parse::<i64>()
                .map_or_else(|_| Value::String(text.clone()), Value::from)
        }));
    }
    if let Some(time) = map.get("$carbon") {
        return Ok(time.clone());
    }

    let mut resolved = Map::new();
    for (key, value) in map {
        resolved.insert(key.clone(), Box::pin(resolve(value, results)).await?);
    }

    Ok(Value::Object(resolved))
}

/// `data_get($results, '0.result.customer_id')`, or `'setup.0.result.id'`. Past a model, the path
/// names one of its columns, or a relation that the setup loaded.
async fn reference(path: &str, results: &Results) -> laravel::Result<Value> {
    let mut parts = path.split('.').peekable();
    let steps = match parts.next_if_eq(&"setup") {
        Some(_) => results.setup.as_array().map_or(&[][..], Vec::as_slice),
        None => &results.steps,
    };
    let index: usize = parts
        .next()
        .and_then(|index| index.parse().ok())
        .expect("a $ref names a step");
    let mut value = steps.get(index).cloned().unwrap_or(Value::Null);
    for part in parts {
        if let Some(class) = value.get("$model").and_then(Value::as_str) {
            if matches!(part, "attributes" | "$model" | "key" | "relations") {
                continue;
            }
            if let Some(relation) = value["relations"].get(part) {
                value = relation.clone();
                continue;
            }
            let key = value["key"].as_u64().expect("the model has a number for a key");
            let text: Option<Option<String>> = shared::table(table_of(class))
                .filter(col("id").eq(key))
                .value(db::raw!(db::AssertSqlSafe(format!("CAST(`{part}` AS CHAR)"))))
                .await?;
            value = text.flatten().map_or(Value::Null, |text| {
                text.parse::<i64>()
                    .map_or_else(|_| Value::String(text.clone()), Value::from)
            });
            continue;
        }
        value = match (&value, part.parse::<usize>()) {
            (Value::Array(items), Ok(index)) => items.get(index).cloned(),
            (Value::Object(map), _) => map.get(part).cloned(),
            _ => None,
        }
        .unwrap_or(Value::Null);
    }

    Ok(value)
}

fn table_of(class: &str) -> &'static str {
    app::models::table_of(class).unwrap_or_else(|| panic!("no model is named {class}"))
}

pub fn scalar(value: &Value) -> db::Value<'static> {
    match value {
        Value::Null => db::Value::Text(None),
        Value::Bool(value) => (*value).into(),
        Value::Number(number) if number.is_i64() => number.as_i64().expect("checked").into(),
        Value::Number(number) => number.as_f64().expect("a JSON number is a float").into(),
        Value::String(text) => text.clone().into(),
        value => panic!("{value} can't be bound to a query"),
    }
}
