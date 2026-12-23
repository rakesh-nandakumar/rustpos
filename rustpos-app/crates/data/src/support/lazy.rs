//! Eloquent's lazy loading: `$model->relation` for a function that doesn't know what its caller
//! loaded.

use laravel::model::Model;

use crate::tenancy::Scoped;

/// What the query loaded (`model.relation.try_loaded()`), or else the row with this id, under the
/// related model's own scopes.
pub async fn one<T: Scoped + Model<Key = u64>>(
    loaded: Option<&Option<T>>,
    id: impl Into<Option<u64>>,
) -> laravel::Result<Option<T>> {
    match (loaded, id.into()) {
        (Some(loaded), _) => Ok(loaded.clone()),
        (None, Some(id)) => T::scoped().await?.find(id).await,
        (None, None) => Ok(None),
    }
}

/// [`one`], for a relation that PHP declares `->withTrashed()`.
pub async fn one_with_trashed<T: Scoped + Model<Key = u64>>(
    loaded: Option<&Option<T>>,
    id: impl Into<Option<u64>>,
) -> laravel::Result<Option<T>> {
    match (loaded, id.into()) {
        (Some(loaded), _) => Ok(loaded.clone()),
        (None, Some(id)) => T::with_trashed().await?.find(id).await,
        (None, None) => Ok(None),
    }
}
