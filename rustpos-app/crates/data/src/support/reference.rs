//! The row that a polymorphic `*_type` and `*_id` pair of columns points to.

use laravel::model::Model;

use crate::tenancy::Scoped;

/// PHP's `?Model $reference`. Pass `&model`, `Some(&model)` or [`Reference::NONE`].
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Reference {
    /// `$reference::class`.
    pub class: Option<&'static str>,
    /// `$reference?->getKey()`.
    pub id: Option<u64>,
}

impl Reference {
    /// No row: PHP's `null`.
    pub const NONE: Self = Self { class: None, id: None };

    fn of<M: Scoped + Model<Key = u64>>(model: &M) -> Self {
        let key = M::META.key.name();
        let field = M::META.columns.iter().find(|field| field.name == key);
        let id = field.and_then(|field| match (field.value)(model) {
            laravel::db::Value::UnsignedInteger(id) => id,
            _ => None,
        });

        Self {
            class: Some(M::PHP_CLASS),
            id,
        }
    }
}

impl<M: Scoped + Model<Key = u64>> From<&M> for Reference {
    fn from(model: &M) -> Self {
        Self::of(model)
    }
}

impl<M: Scoped + Model<Key = u64>> From<Option<&M>> for Reference {
    fn from(model: Option<&M>) -> Self {
        model.map_or(Self::NONE, Self::of)
    }
}
