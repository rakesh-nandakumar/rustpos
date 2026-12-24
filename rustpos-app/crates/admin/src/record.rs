//! The row that a table line, a form or an action works on, whatever its model.

use std::any::Any;
use std::collections::BTreeMap;
use std::sync::Arc;

use data::tenancy::Scoped;
use serde_json::Value;

use crate::registry;
use crate::value::{self, State};

/// A model, seen without its type.
pub trait AnyRecord: Send + Sync + 'static {
    /// The PHP class, or an empty text for a row that isn't a model.
    fn class(&self) -> &'static str;
    fn key(&self) -> Value;
    /// A column's value, or `None` when the model has no such column.
    fn attribute(&self, name: &str) -> Option<Value>;
    /// Every column but the `$hidden` ones.
    fn attributes(&self) -> Value;
    fn into_any(self: Arc<Self>) -> Arc<dyn Any + Send + Sync>;
}

impl<M: Scoped + Send + Sync + 'static> AnyRecord for M {
    fn class(&self) -> &'static str {
        M::PHP_CLASS
    }

    fn key(&self) -> Value {
        self.attribute(M::META.key.name()).unwrap_or(Value::Null)
    }

    fn attribute(&self, name: &str) -> Option<Value> {
        let field = M::META.columns.iter().find(|field| field.name == name)?;

        Some(registry::cast(M::PHP_CLASS, name, value::from_db(&(field.value)(self))))
    }

    fn attributes(&self) -> Value {
        M::META
            .columns
            .iter()
            .filter(|field| !registry::is_hidden(M::PHP_CLASS, field.name))
            .map(|field| {
                let value = value::from_db(&(field.value)(self));
                (field.name.to_owned(), registry::cast(M::PHP_CLASS, field.name, value))
            })
            .collect()
    }

    fn into_any(self: Arc<Self>) -> Arc<dyn Any + Send + Sync> {
        self
    }
}

/// A row of a table that has no model: Filament's array records.
pub struct ArrayRecord {
    pub key: Value,
    pub values: Value,
}

impl AnyRecord for ArrayRecord {
    fn class(&self) -> &'static str {
        ""
    }

    fn key(&self) -> Value {
        self.key.clone()
    }

    fn attribute(&self, name: &str) -> Option<Value> {
        self.values.get(name).cloned()
    }

    fn attributes(&self) -> Value {
        self.values.clone()
    }

    fn into_any(self: Arc<Self>) -> Arc<dyn Any + Send + Sync> {
        self
    }
}

/// What was loaded next to a record, by its PHP name: `customer`, `items`, `items_count`.
#[derive(Clone)]
pub enum Related {
    One(Option<Record>),
    Many(Vec<Record>),
    Value(Value),
}

/// A record with what a table or an infolist loaded next to it.
#[derive(Clone)]
pub struct Record {
    model: Arc<dyn AnyRecord>,
    related: Arc<BTreeMap<String, Related>>,
}

impl Record {
    pub fn new(model: impl AnyRecord) -> Self {
        Self::shared(Arc::new(model))
    }

    pub fn shared(model: Arc<dyn AnyRecord>) -> Self {
        Self {
            model,
            related: Arc::default(),
        }
    }

    pub fn class(&self) -> &'static str {
        self.model.class()
    }

    pub fn key(&self) -> Value {
        self.model.key()
    }

    pub fn attributes(&self) -> Value {
        self.model.attributes()
    }

    /// Laravel's `data_get($record, 'customer.name')`, for the relations that were loaded. A path
    /// through a relation with several rows gives the list of their values.
    pub fn get(&self, path: &str) -> Value {
        if let Some(value) = self.model.attribute(path) {
            return value;
        }
        let (name, rest) = path.split_once('.').unwrap_or((path, ""));

        match self.related.get(name) {
            Some(Related::Value(value)) => value.at(rest).clone(),
            Some(Related::One(None)) => Value::Null,
            Some(Related::One(Some(record))) if rest.is_empty() => record.attributes(),
            Some(Related::One(Some(record))) => record.get(rest),
            Some(Related::Many(records)) if rest.is_empty() => records.iter().map(Self::attributes).collect(),
            Some(Related::Many(records)) => records.iter().map(|record| record.get(rest)).collect(),
            // Past the column's name, the path reads inside a JSON column.
            None => self
                .model
                .attribute(name)
                .map_or(Value::Null, |value| value.at(rest).clone()),
        }
    }

    /// The attributes with what was loaded next to them, for a view.
    pub fn to_json(&self) -> Value {
        let mut json = self.attributes();
        if let Value::Object(map) = &mut json {
            for (name, related) in &*self.related {
                let value = match related {
                    Related::Value(value) => value.clone(),
                    Related::One(record) => record.as_ref().map_or(Value::Null, Self::to_json),
                    Related::Many(records) => records.iter().map(Self::to_json).collect(),
                };
                map.insert(name.clone(), value);
            }
        }

        json
    }

    pub fn related(&self, name: &str) -> Option<&Related> {
        self.related.get(name)
    }

    /// The model, when it's an `M`.
    pub fn model<M: Send + Sync + 'static>(&self) -> Option<Arc<M>> {
        self.model.clone().into_any().downcast().ok()
    }

    /// The row as it's now, with what was loaded next to it.
    #[must_use]
    pub(crate) fn replaced(self, model: impl AnyRecord) -> Self {
        Self {
            model: Arc::new(model),
            ..self
        }
    }

    /// The same record, with more loaded next to it.
    #[must_use]
    pub fn with_related(mut self, name: impl Into<String>, related: Related) -> Self {
        Arc::make_mut(&mut self.related).insert(name.into(), related);
        self
    }
}
