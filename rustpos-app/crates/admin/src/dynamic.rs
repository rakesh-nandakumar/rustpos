//! Values that a screen gives either directly or as a closure, like Filament's
//! `->label('Name')` and `->label(fn (Get $get) => ..)`.

use std::fmt;
use std::sync::Arc;

use futures_util::future::BoxFuture;
use serde_json::Value;

use crate::cx::Cx;
use crate::value::State;

pub(crate) type Boxed<T> = BoxFuture<'static, laravel::Result<T>>;
pub(crate) type Hook<T> = Arc<dyn Fn(Cx) -> Boxed<T> + Send + Sync>;

/// A property of a component, column or action.
#[derive(Clone)]
pub enum Dynamic {
    Fixed(Value),
    Closure(Hook<Value>),
}

impl Dynamic {
    pub async fn get(&self, cx: &Cx) -> laravel::Result<Value> {
        match self {
            Self::Fixed(value) => Ok(value.clone()),
            Self::Closure(closure) => closure(cx.clone()).await,
        }
    }

    /// The opposite condition.
    #[must_use]
    pub(crate) fn negated(self) -> Self {
        match self {
            Self::Fixed(value) => Self::Fixed((!value.truthy()).into()),
            Self::Closure(closure) => Self::Closure(hook(move |cx| {
                let value = closure(cx);
                async move { Ok(Value::Bool(!value.await?.truthy())) }
            })),
        }
    }
}

impl fmt::Debug for Dynamic {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Fixed(value) => value.fmt(formatter),
            Self::Closure(_) => formatter.write_str("closure"),
        }
    }
}

/// What a property accepts: a plain value, `|cx: Cx| value`, or
/// `|cx: Cx| async move { Ok(value) }`. The marker only tells the three apart.
pub trait IntoDynamic<Marker> {
    fn into_dynamic(self) -> Dynamic;
}

/// A property that another one repeats.
impl IntoDynamic<Dynamic> for Dynamic {
    fn into_dynamic(self) -> Dynamic {
        self
    }
}

pub struct FixedValue;
pub struct PlainClosure<R>(R);
pub struct AsyncClosure<R>(R);

impl<V: Into<Value>> IntoDynamic<FixedValue> for V {
    fn into_dynamic(self) -> Dynamic {
        Dynamic::Fixed(self.into())
    }
}

impl<F, R> IntoDynamic<PlainClosure<R>> for F
where
    F: Fn(Cx) -> R + Send + Sync + 'static,
    R: Into<Value>,
{
    fn into_dynamic(self) -> Dynamic {
        Dynamic::Closure(Arc::new(move |cx| {
            let value = self(cx).into();
            Box::pin(async move { Ok(value) })
        }))
    }
}

impl<F, Fut, R> IntoDynamic<AsyncClosure<R>> for F
where
    F: Fn(Cx) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    R: Into<Value>,
{
    fn into_dynamic(self) -> Dynamic {
        Dynamic::Closure(Arc::new(move |cx| {
            let value = self(cx);
            Box::pin(async move { Ok(value.await?.into()) })
        }))
    }
}

/// Boxes an async closure that returns `T`.
pub(crate) fn hook<T, F, Fut>(closure: F) -> Hook<T>
where
    F: Fn(Cx) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
{
    Arc::new(move |cx| Box::pin(closure(cx)))
}
