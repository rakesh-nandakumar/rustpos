//! A query on a model whose type isn't known: what a table, a relationship or an export runs.

use std::any::Any;
use std::sync::Arc;

use data::support::php;
use data::tenancy::Scoped;
use laravel::db::{Builder, Condition, Order, col};
use laravel::model::Model;
use laravel::numeric::Decimal;
use serde_json::Value;

use crate::cx::Cx;
use crate::dynamic::Boxed;
use crate::record::Record;
use crate::value;

pub type QueryHook = Arc<dyn Fn(Cx, Query) -> Boxed<Query> + Send + Sync>;

pub trait AnyQuery: Send + Sync {
    fn class(&self) -> &'static str;
    fn table(&self) -> &'static str;
    fn key(&self) -> &'static str;
    fn columns(&self) -> Vec<&'static str>;
    fn copy(&self) -> Box<dyn AnyQuery>;
    fn filter(self: Box<Self>, condition: Condition) -> Box<dyn AnyQuery>;
    fn order_by(self: Box<Self>, order: Order) -> Box<dyn AnyQuery>;
    fn unordered(self: Box<Self>) -> Box<dyn AnyQuery>;
    /// Whether the query finds a row, as a condition of another query.
    fn exists(self: Box<Self>) -> Condition;
    /// Whether a row of the same table is among the query's, as a condition of another query.
    fn contains(self: Box<Self>) -> Condition;
    /// The rows from `offset`, at most `limit`.
    fn rows(&self, offset: u64, limit: Option<u64>) -> Boxed<Vec<Record>>;
    fn count(&self) -> Boxed<u64>;
    fn sum(&self, column: &str) -> Boxed<f64>;
    fn pluck(&self, column: &str) -> Boxed<Vec<Value>>;
    fn into_any(self: Box<Self>) -> Box<dyn Any>;
}

/// See the module's documentation. `Query::from(Invoice::scoped().await?)` makes one.
pub struct Query(pub(crate) Box<dyn AnyQuery>);

impl Clone for Query {
    fn clone(&self) -> Self {
        Self(self.0.copy())
    }
}

impl<M: Scoped + Clone + Sync> From<Builder<M>> for Query {
    fn from(builder: Builder<M>) -> Self {
        Self(Box::new(Typed(builder)))
    }
}

impl Query {
    /// The PHP class of its rows.
    pub fn class(&self) -> &'static str {
        self.0.class()
    }

    pub fn table(&self) -> &'static str {
        self.0.table()
    }

    pub fn key(&self) -> &'static str {
        self.0.key()
    }

    pub fn has_column(&self, name: &str) -> bool {
        self.0.columns().contains(&name)
    }

    #[must_use]
    pub fn filter(self, condition: impl Into<Condition>) -> Self {
        Self(self.0.filter(condition.into()))
    }

    #[must_use]
    pub fn order_by(self, order: impl Into<Order>) -> Self {
        Self(self.0.order_by(order.into()))
    }

    #[must_use]
    pub fn unordered(self) -> Self {
        Self(self.0.unordered())
    }

    /// `whereExists(..)`, when the query's own conditions join it to the outer one.
    #[must_use]
    pub fn exists(self) -> Condition {
        self.0.exists()
    }

    /// `whereIn('id', $query->select('id'))`: the rows of another query that this one finds too.
    #[must_use]
    pub fn contains(self) -> Condition {
        self.0.contains()
    }

    pub async fn rows(&self, offset: u64, limit: Option<u64>) -> laravel::Result<Vec<Record>> {
        self.0.rows(offset, limit).await
    }

    pub async fn all(&self) -> laravel::Result<Vec<Record>> {
        self.rows(0, None).await
    }

    pub async fn count(&self) -> laravel::Result<u64> {
        self.0.count().await
    }

    pub async fn sum(&self, column: &str) -> laravel::Result<f64> {
        self.0.sum(column).await
    }

    pub async fn pluck(&self, column: &str) -> laravel::Result<Vec<Value>> {
        self.0.pluck(column).await
    }

    /// The model's own query.
    ///
    /// # Panics
    ///
    /// When the rows aren't `M`s.
    pub fn typed<M: Model>(self) -> Builder<M> {
        let class = self.class();
        let query = self.0.into_any().downcast::<Typed<M>>();

        query
            .unwrap_or_else(|_| panic!("a query on {class} isn't on {}", std::any::type_name::<M>()))
            .0
    }
}

struct Typed<M: Model>(Builder<M>);

impl<M: Scoped + Clone + Sync> AnyQuery for Typed<M> {
    fn class(&self) -> &'static str {
        M::PHP_CLASS
    }

    fn table(&self) -> &'static str {
        M::META.table
    }

    fn key(&self) -> &'static str {
        M::META.key.name()
    }

    fn columns(&self) -> Vec<&'static str> {
        M::META.columns.iter().map(|field| field.name).collect()
    }

    fn copy(&self) -> Box<dyn AnyQuery> {
        Box::new(Self(self.0.clone()))
    }

    fn filter(self: Box<Self>, condition: Condition) -> Box<dyn AnyQuery> {
        Box::new(Self(self.0.filter(condition)))
    }

    fn order_by(self: Box<Self>, order: Order) -> Box<dyn AnyQuery> {
        Box::new(Self(self.0.order_by(order)))
    }

    fn unordered(self: Box<Self>) -> Box<dyn AnyQuery> {
        Box::new(Self(self.0.unordered()))
    }

    fn exists(self: Box<Self>) -> Condition {
        laravel::db::exists(self.0)
    }

    fn contains(self: Box<Self>) -> Condition {
        let key = col(format!("{}.{}", self.table(), self.key()));

        key.clone().is_in(self.0.unordered().select_column(key))
    }

    fn rows(&self, offset: u64, limit: Option<u64>) -> Boxed<Vec<Record>> {
        let query = self.0.clone();
        let query = match limit {
            Some(limit) => query.limit(limit).offset(offset),
            None => query,
        };

        Box::pin(async move { Ok(query.get().await?.into_iter().map(Record::new).collect()) })
    }

    fn count(&self) -> Boxed<u64> {
        let query = self.0.clone().unordered();

        Box::pin(async move { query.count().await })
    }

    fn sum(&self, column: &str) -> Boxed<f64> {
        let sum = self.0.clone().unordered().sum::<Decimal>(column);

        Box::pin(async move { Ok(sum.await?.map(php::float).unwrap_or_default()) })
    }

    fn pluck(&self, column: &str) -> Boxed<Vec<Value>> {
        let (query, column) = (self.0.clone(), column.to_owned());

        Box::pin(async move {
            let field = M::META.columns.iter().find(|field| field.name == column);
            let rows = query.get().await?;

            Ok(rows
                .iter()
                .map(|row| field.map_or(Value::Null, |field| value::from_db(&(field.value)(row))))
                .collect())
        })
    }

    fn into_any(self: Box<Self>) -> Box<dyn Any> {
        self
    }
}

/// What a query property accepts: `|cx: Cx, query: Builder<Invoice>| query.filter(..)`, or the
/// same with `async move { Ok(query.filter(..)) }`.
pub trait IntoQueryHook<M, Marker> {
    fn into_query_hook(self) -> QueryHook;
}

pub struct PlainQuery;
pub struct AsyncQuery;

impl<M: Scoped + Clone + Sync, F> IntoQueryHook<M, PlainQuery> for F
where
    F: Fn(Cx, Builder<M>) -> Builder<M> + Send + Sync + 'static,
{
    fn into_query_hook(self) -> QueryHook {
        Arc::new(move |cx, query| {
            let query = self(cx, query.typed::<M>()).into();
            Box::pin(async move { Ok(query) })
        })
    }
}

impl<M: Scoped + Clone + Sync, F, Fut> IntoQueryHook<M, AsyncQuery> for F
where
    F: Fn(Cx, Builder<M>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<M>>> + Send + 'static,
{
    fn into_query_hook(self) -> QueryHook {
        Arc::new(move |cx, query| {
            let query = self(cx, query.typed::<M>());
            Box::pin(async move { Ok(query.await?.into()) })
        })
    }
}
