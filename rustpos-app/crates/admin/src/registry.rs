//! What the kit knows of each model: its table, its relations by their PHP names, and how to read
//! and write a row without knowing its type. `migration/tools/gen-registry.php` makes the entries.

use std::collections::HashMap;
use std::sync::OnceLock;

use data::support::exceptions;
use data::tenancy::scope::Without;
use laravel::db::col;
use serde_json::Value;

use crate::dynamic::Boxed;
use crate::query::Query;
use crate::record::Record;
use crate::value::{self, State};

mod write;

pub use write::*;

/// How two models are related, with the columns that join them.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum RelationKind {
    BelongsTo {
        foreign_key: &'static str,
        owner_key: &'static str,
    },
    HasOne {
        foreign_key: &'static str,
        local_key: &'static str,
    },
    HasMany {
        foreign_key: &'static str,
        local_key: &'static str,
    },
    BelongsToMany {
        pivot: &'static str,
        foreign_key: &'static str,
        related_key: &'static str,
    },
    MorphOne {
        type_column: &'static str,
        id_column: &'static str,
    },
    MorphMany {
        type_column: &'static str,
        id_column: &'static str,
    },
    MorphTo {
        type_column: &'static str,
        id_column: &'static str,
    },
}

#[derive(Clone, Copy)]
pub struct Relation {
    /// The PHP method: `mainCategories`.
    pub name: &'static str,
    pub kind: RelationKind,
    /// The related PHP class, or an empty text for a `MorphTo`.
    pub class: &'static str,
    /// The relation's own conditions and order: `hasMany(..)->where(..)->orderBy(..)`.
    pub limit: Option<fn(Query) -> Query>,
    /// The related model's scopes that the relation leaves out: `->withTrashed()`.
    pub without: Without,
}

/// A PHP cast that changes how a column's stored value reads.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Cast {
    /// `decimal:2`: a text with this many decimals.
    Decimal(u32),
    Float,
    Integer,
    /// `array`, whose column holds JSON.
    Array,
}

impl Cast {
    fn read(self, value: Value) -> Value {
        match (self, value) {
            (_, Value::Null) => Value::Null,
            (Self::Decimal(places), value) => {
                let decimal = laravel::numeric::Decimal::from_json(&value);
                decimal.map_or(value, |decimal| {
                    format!("{:.*}", places as usize, decimal.round(places.into())).into()
                })
            }
            (Self::Float, value) => value.float().into(),
            (Self::Integer, value) => value.int().into(),
            (Self::Array, Value::String(text)) => serde_json::from_str(&text).unwrap_or_default(),
            (Self::Array, value) => value,
        }
    }
}

/// One model.
pub struct ModelEntry {
    /// The PHP class: `App\Models\Department`.
    pub class: &'static str,
    pub table: &'static str,
    pub key: &'static str,
    /// The columns that `create` and `update` may set: `$fillable`.
    pub fillable: &'static [&'static str],
    /// The columns that never leave the server: `$hidden`.
    pub hidden: &'static [&'static str],
    pub casts: &'static [(&'static str, Cast)],
    /// Date columns that Eloquent reads as times.
    pub dates: &'static [&'static str],
    pub soft_deletes: bool,
    pub relations: &'static [Relation],
    /// The rows that the current context may see, but for the scopes left out.
    pub query: fn(Without) -> Boxed<Query>,
    /// `Model::create($data)`: columns that aren't fillable are left out.
    pub create: fn(Value) -> Boxed<Record>,
    /// `$record->update($data)`, which returns the record as it's now.
    pub update: fn(Record, Value) -> Boxed<Record>,
    /// [`Self::create`] and [`Self::update`], with columns that aren't fillable too.
    pub force_create: fn(Value) -> Boxed<Record>,
    pub force_update: fn(Record, Value) -> Boxed<Record>,
    pub delete: fn(Record) -> Boxed<()>,
    pub restore: fn(Record) -> Boxed<()>,
    pub force_delete: fn(Record) -> Boxed<()>,
}

static MODELS: OnceLock<HashMap<&'static str, &'static ModelEntry>> = OnceLock::new();

/// Gives the kit its models. The application calls it once, when it starts.
pub fn install(models: &'static [ModelEntry]) {
    // A second application in the same test process installs the same entries.
    MODELS.get_or_init(|| models.iter().map(|model| (model.class, model)).collect());
}

/// The model of a PHP class.
///
/// # Errors
///
/// When there's no entry for it.
pub fn model(class: &str) -> laravel::Result<&'static ModelEntry> {
    known(class).ok_or_else(|| exceptions::logic(format!("the registry has no model [{class}]")))
}

fn known(class: &str) -> Option<&'static ModelEntry> {
    MODELS.get()?.get(class).copied()
}

/// A stored value as the model's cast reads it.
pub(crate) fn cast(class: &str, column: &str, value: Value) -> Value {
    let cast = known(class).and_then(|model| model.casts.iter().find(|(name, _)| *name == column));

    match cast {
        Some((_, cast)) => cast.read(value),
        None => value,
    }
}

pub(crate) fn is_hidden(class: &str, column: &str) -> bool {
    known(class).is_some_and(|model| model.hidden.contains(&column))
}

impl ModelEntry {
    pub fn relation(&self, name: &str) -> laravel::Result<&'static Relation> {
        self.relations
            .iter()
            .find(|relation| relation.name == name)
            .ok_or_else(|| {
                exceptions::logic(format!(
                    "Call to undefined relationship [{name}] on model [{}].",
                    self.class
                ))
            })
    }

    /// `$relation->create($values)`: what isn't fillable is left out of `values`, but not of `own`,
    /// the relation's keys.
    pub async fn create_with(&self, values: Value, own: Value) -> laravel::Result<Record> {
        let mut values = match values {
            Value::Object(values) => values,
            _ => serde_json::Map::new(),
        };
        values.retain(|name, _| self.fillable.contains(&name.as_str()));
        if let Value::Object(own) = own {
            values.extend(own);
        }

        (self.force_create)(values.into()).await
    }

    pub async fn visible(&self) -> laravel::Result<Query> {
        (self.query)(Without::default()).await
    }

    /// `Model::find($id)`.
    pub async fn find(&self, id: &Value) -> laravel::Result<Option<Record>> {
        let query = self.visible().await?;
        let key = col(format!("{}.{}", self.table, self.key)).eq(value::to_db(id));

        Ok(query.filter(key).rows(0, Some(1)).await?.pop())
    }
}
