//! What the kit knows of each model: its table, its relations by their PHP names, and how to read
//! and write a row without knowing its type. `migration/tools/gen-registry.php` makes the entries.

use std::sync::OnceLock;

use data::support::exceptions;
use data::tenancy::scope::Without;
use laravel::db::col;
use serde_json::Value;

use crate::dynamic::Boxed;
use crate::query::Query;
use crate::record::Record;
use crate::value;

/// How two models are related, with the columns that join them.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum RelationKind {
    BelongsTo { foreign_key: &'static str, owner_key: &'static str },
    HasOne { foreign_key: &'static str, local_key: &'static str },
    HasMany { foreign_key: &'static str, local_key: &'static str },
    BelongsToMany { pivot: &'static str, foreign_key: &'static str, related_key: &'static str },
    MorphOne { type_column: &'static str, id_column: &'static str },
    MorphMany { type_column: &'static str, id_column: &'static str },
    MorphTo { type_column: &'static str, id_column: &'static str },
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
}

/// One model.
pub struct ModelEntry {
    /// The PHP class: `App\Models\Department`.
    pub class: &'static str,
    pub table: &'static str,
    pub key: &'static str,
    /// The columns that `create` and `update` may set: `$fillable`.
    pub fillable: &'static [&'static str],
    pub soft_deletes: bool,
    pub relations: &'static [Relation],
    /// The rows that the current context may see, but for the scopes left out.
    pub query: fn(Without) -> Boxed<Query>,
    /// `Model::create($data)`: columns that aren't fillable are left out.
    pub create: fn(Value) -> Boxed<Record>,
    /// `$record->update($data)`, which returns the record as it's now.
    pub update: fn(Record, Value) -> Boxed<Record>,
    pub delete: fn(Record) -> Boxed<()>,
    pub restore: fn(Record) -> Boxed<()>,
    pub force_delete: fn(Record) -> Boxed<()>,
}

static MODELS: OnceLock<&'static [ModelEntry]> = OnceLock::new();

/// Gives the kit its models. The application calls it once, when it starts.
pub fn install(models: &'static [ModelEntry]) {
    // A second application in the same test process installs the same entries.
    let _ = MODELS.set(models);
}

/// The model of a PHP class.
///
/// # Errors
///
/// When there's no entry for it.
pub fn model(class: &str) -> laravel::Result<&'static ModelEntry> {
    MODELS
        .get()
        .and_then(|models| models.iter().find(|model| model.class == class))
        .ok_or_else(|| exceptions::logic(format!("the registry has no model [{class}]")))
}

impl ModelEntry {
    pub fn relation(&self, name: &str) -> laravel::Result<&'static Relation> {
        self.relations.iter().find(|relation| relation.name == name).ok_or_else(|| {
            exceptions::logic(format!("Call to undefined relationship [{name}] on model [{}].", self.class))
        })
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
