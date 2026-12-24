//! Writing a row from JSON: each value becomes its column's Rust type the way Eloquent's casts and
//! MySQL would store it, and the write goes through the model's own hooks.

use std::marker::PhantomData;

use data::support::exceptions;
use data::support::json::PhpJson;
use data::support::php;
use data::tenancy::Scoped;
use data::tenancy::soft_deletes::SoftDeletes;
use laravel::hash::{self, PasswordHash};
use laravel::model::{Assignments, Column, Fill, Model, UpdateBuilder};
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime, Time};
use serde_json::{Map, Value};

use crate::dynamic::Boxed;
use crate::format;
use crate::record::Record;
use crate::value::State;

/// The columns of a model by name. The generator implements it for every model.
pub trait Fields: 'static {
    type Model: Scoped + Clone + Sync;

    const FILLABLE: &'static [&'static str];
    /// Columns with PHP's `hashed` cast.
    const HASHED: &'static [&'static str];

    /// Sets the column called `name`; a name that isn't a column is an error.
    fn set(columns: &mut Assignments<Self::Model>, name: &str, value: &Value) -> laravel::Result<()>;
}

/// A column's Rust type, made from JSON.
pub trait FromJson: Sized {
    fn from_json(value: &Value) -> Result<Self, String>;
}

fn refused(kind: &str, value: &Value) -> String {
    format!("Incorrect {kind} value: '{}'", value.text())
}

/// Sets one column.
pub fn set<M, T>(columns: &mut Assignments<M>, column: Column<M, T>, value: &Value) -> laravel::Result<()>
where
    M: Model,
    T: FromJson + laravel::db::IntoExpr + Clone + Send + Sync + 'static,
{
    let name = column.name();
    if value.is_null() && !T::from_json(value).is_ok() {
        return Err(exceptions::runtime(format!("Column '{name}' cannot be null")));
    }
    let value = T::from_json(value).map_err(|why| exceptions::runtime(format!("{why} for column '{name}'")))?;
    columns.__set(column, value);

    Ok(())
}

/// Sets a decimal column, rounded to its scale as MySQL rounds what it stores.
pub fn set_decimal<M, T>(
    columns: &mut Assignments<M>,
    column: Column<M, T>,
    scale: i64,
    value: &Value,
) -> laravel::Result<()>
where
    M: Model,
    T: FromJson + laravel::db::IntoExpr + Clone + Send + Sync + 'static,
{
    if value.is_null() {
        return set(columns, column, value);
    }
    let rounded = Decimal::from_json(value).map(|decimal| decimal.round(scale).to_string());

    set(columns, column, &rounded.map_or_else(|_| value.clone(), Value::from))
}

impl<T: FromJson> FromJson for Option<T> {
    fn from_json(value: &Value) -> Result<Self, String> {
        if value.is_null() {
            Ok(None)
        } else {
            T::from_json(value).map(Some)
        }
    }
}

/// An integer column. MySQL rounds a fraction and refuses other text.
macro_rules! integers {
    ($($type:ty),+) => {$(
        impl FromJson for $type {
            fn from_json(value: &Value) -> Result<Self, String> {
                whole(value)
                    .and_then(|whole| <$type>::try_from(whole).ok())
                    .ok_or_else(|| refused("integer", value))
            }
        }
    )+};
}

integers!(i16, i32, i64, u16, u32, u64);

fn whole(value: &Value) -> Option<i128> {
    match value {
        Value::Bool(value) => Some(i128::from(*value)),
        Value::Number(_) | Value::String(_) => {
            let text = value.text();
            let text = text.trim();
            text.parse()
                .ok()
                .or_else(|| format::is_numeric(value).then(|| php::round(value.float(), 0) as i128))
        }
        _ => None,
    }
}

impl FromJson for bool {
    fn from_json(value: &Value) -> Result<Self, String> {
        match value {
            Value::Bool(value) => Ok(*value),
            value => whole(value)
                .map(|whole| whole != 0)
                .ok_or_else(|| refused("integer", value)),
        }
    }
}

impl FromJson for f64 {
    fn from_json(value: &Value) -> Result<Self, String> {
        match value {
            Value::Bool(value) => Ok(f64::from(u8::from(*value))),
            value if format::is_numeric(value) => Ok(value.float()),
            value => Err(refused("double", value)),
        }
    }
}

impl FromJson for Decimal {
    fn from_json(value: &Value) -> Result<Self, String> {
        let text = f64::from_json(value)
            .map(|_| value.text())
            .map_err(|_| refused("decimal", value))?;

        text.trim()
            .parse()
            .or_else(|_| php::decimal(value.float()))
            .map_err(|_| refused("decimal", value))
    }
}

impl FromJson for String {
    fn from_json(value: &Value) -> Result<Self, String> {
        match value {
            Value::Null | Value::Array(_) | Value::Object(_) => Err(refused("string", value)),
            value => Ok(value.text()),
        }
    }
}

impl FromJson for PasswordHash {
    fn from_json(value: &Value) -> Result<Self, String> {
        String::from_json(value).map(Self::from)
    }
}

impl FromJson for PhpJson {
    fn from_json(value: &Value) -> Result<Self, String> {
        Ok(Self(value.clone()))
    }
}

fn moment(kind: &str, value: &Value) -> Result<DateTime, String> {
    let text = value.as_str().filter(|text| !text.trim().is_empty());

    text.and_then(|text| format::parse_date(text).ok())
        .map(|at| at.datetime())
        .ok_or_else(|| refused(kind, value))
}

fn whole_second(at: DateTime) -> DateTime {
    at.with().subsec_nanosecond(0).build().unwrap_or(at)
}

impl FromJson for DateTime {
    fn from_json(value: &Value) -> Result<Self, String> {
        moment("datetime", value).map(whole_second)
    }
}

impl FromJson for Date {
    fn from_json(value: &Value) -> Result<Self, String> {
        moment("date", value).map(|at| at.date())
    }
}

impl FromJson for Time {
    fn from_json(value: &Value) -> Result<Self, String> {
        moment("time", value).map(|at| whole_second(at).time())
    }
}

/// Values that fill a model. The first one that its column refuses is kept in `refused`.
struct Filling<'a, F> {
    fields: PhantomData<fn() -> F>,
    values: &'a Map<String, Value>,
    refused: &'a mut Option<laravel::Error>,
}

impl<F: Fields> Fill<F::Model> for Filling<'_, F> {
    fn __fill(self, columns: &mut Assignments<F::Model>) {
        for (name, value) in self.values {
            if let Err(error) = F::set(columns, name, value) {
                self.refused.get_or_insert(error);
            }
        }
    }
}

/// The values as the columns store them: `hashed` ones hashed.
async fn prepared<F: Fields>(values: Value) -> laravel::Result<Map<String, Value>> {
    let Value::Object(mut values) = values else {
        return Ok(Map::new());
    };
    for name in F::HASHED {
        if let Some(Value::String(password)) = values.get_mut(*name)
            && !is_hash(password)
        {
            *password = hash::make(&*password).await?.into_string();
        }
    }

    Ok(values)
}

/// `Hash::isHashed($value)`: such a text is stored as it is.
fn is_hash(text: &str) -> bool {
    (text.starts_with("$2y$") && text.len() == 60) || text.starts_with("$argon2")
}

pub(super) fn fillable<F: Fields>(values: Value) -> Value {
    match values {
        Value::Object(mut values) => {
            values.retain(|name, _| F::FILLABLE.contains(&name.as_str()));
            values.into()
        }
        values => values,
    }
}

/// `Model::create($values)`.
pub fn create<F: Fields>(values: Value) -> Boxed<Record> {
    force_create::<F>(fillable::<F>(values))
}

/// `Model::forceCreate($values)`: columns that aren't fillable are set too.
pub fn force_create<F: Fields>(values: Value) -> Boxed<Record> {
    Box::pin(async move {
        let values = prepared::<F>(values).await?;
        let mut refused = None;
        let create = laravel::model::CreateBuilder::<F::Model>::new().fill(Filling::<F> {
            fields: PhantomData,
            values: &values,
            refused: &mut refused,
        });
        if let Some(error) = refused {
            return Err(error);
        }
        let created = create.await?;

        // The database's defaults and generated columns, which the insert didn't name.
        Ok(Record::new(laravel::model::__fresh(&created).await?.unwrap_or(created)))
    })
}

/// `$record->update($values)`.
pub fn update<F: Fields>(record: Record, values: Value) -> Boxed<Record> {
    force_update::<F>(record, fillable::<F>(values))
}

/// `$record->forceFill($values)->save()`.
pub fn force_update<F: Fields>(record: Record, values: Value) -> Boxed<Record> {
    Box::pin(async move {
        let values = prepared::<F>(values).await?;
        let mut model = own::<F>(&record)?;
        let mut refused = None;
        let update = UpdateBuilder::new(&mut model).fill(Filling::<F> {
            fields: PhantomData,
            values: &values,
            refused: &mut refused,
        });
        if let Some(error) = refused {
            return Err(error);
        }
        update.await?;

        Ok(record.replaced(model))
    })
}

/// `$record->delete()` of a model that keeps its deleted rows.
pub fn trash<F: Fields<Model: SoftDeletes>>(record: Record) -> Boxed<()> {
    Box::pin(async move { own::<F>(&record)?.trash().await })
}

pub fn restore<F: Fields<Model: SoftDeletes>>(record: Record) -> Boxed<()> {
    Box::pin(async move { own::<F>(&record)?.restore().await })
}

/// Restoring a model whose rows can't be trashed.
pub fn no_restore(record: Record) -> Boxed<()> {
    let class = record.class();
    Box::pin(async move {
        Err(exceptions::logic(format!(
            "Call to undefined method {class}::restore()"
        )))
    })
}

/// Removes the row: `$record->forceDelete()`.
pub fn remove<F: Fields>(record: Record) -> Boxed<()> {
    Box::pin(async move { laravel::model::__delete(own::<F>(&record)?).await })
}

fn own<F: Fields>(record: &Record) -> laravel::Result<F::Model> {
    let model = record.model::<F::Model>().ok_or_else(|| {
        exceptions::logic(format!(
            "a [{}] record isn't a [{}]",
            record.class(),
            F::Model::PHP_CLASS
        ))
    })?;

    Ok(F::Model::clone(&model))
}

/// The error for a name that isn't a column, which MySQL would refuse.
pub fn unknown_column<F: Fields>(name: &str) -> laravel::Error {
    exceptions::runtime(format!(
        "Column not found: Unknown column '{name}' in '{}'",
        F::Model::META.table
    ))
}
