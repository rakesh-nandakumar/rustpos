//! Eloquent's `SoftDeletes`: `$model->delete()` and `$model->restore()` on a model that keeps its
//! row. The framework's own `delete` removes the row, which is PHP's `forceDelete()`.

use laravel::db::{col, values};
use laravel::model::{Column, Hooks, Model, UpdateBuilder};
use laravel::time::civil::DateTime;

use super::scope::Scoped;
use crate::support::{clock, shared};

/// The columns of a row that a soft delete writes.
#[derive(Debug)]
pub struct Trashed<'a> {
    pub id: u64,
    pub deleted_at: &'a mut Option<DateTime>,
    pub updated_at: Option<&'a mut Option<DateTime>>,
    /// The `Auditable` actor and the column for them.
    pub deleted_by: Option<(u64, &'a mut Option<u64>)>,
}

pub trait SoftDeletes: Scoped + Hooks {
    const DELETED_AT: Column<Self, Option<DateTime>>;

    /// The generated model lends its columns.
    fn trashed_columns(&mut self) -> Trashed<'_>;

    /// `$model->trashed()`.
    fn is_trashed(&mut self) -> bool {
        self.trashed_columns().deleted_at.is_some()
    }

    /// `$model->delete()`: runs the `deleting` hook, then stamps `deleted_at`, `updated_at` and,
    /// for an `Auditable` model, `deleted_by`.
    fn trash(&mut self) -> impl Future<Output = laravel::Result<()>> + Send {
        async {
            self.deleting().await?;

            let now = clock::now();
            let columns = self.trashed_columns();
            let mut values = values! { deleted_at: now };
            if let Some(updated_at) = columns.updated_at {
                values = values.set("updated_at", now);
                *updated_at = Some(now);
            }
            if let Some((actor, deleted_by)) = columns.deleted_by {
                values = values.set("deleted_by", actor);
                *deleted_by = Some(actor);
            }
            *columns.deleted_at = Some(now);

            shared::table(<Self as Model>::META.table)
                .filter(col("id").eq(columns.id))
                .update(values)
                .await?;

            Ok(())
        }
    }

    /// `$model->restore()`: an update, so it runs the `updating` hook, which stamps the row.
    fn restore(&mut self) -> impl Future<Output = laravel::Result<()>> + Send {
        async { UpdateBuilder::new(self).set(Self::DELETED_AT, None::<DateTime>).await }
    }
}
