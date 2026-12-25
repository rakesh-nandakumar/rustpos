//! The columns that PHP's model traits fill in: `BelongsToTenant`, `BranchScoped`, `Auditable`,
//! `HasUserstamps` and Eloquent's timestamps. The generated `Hooks` of each model call these.
//!
//! Hooks run for writes of one model. A write through a query fills nothing in, as in Eloquent,
//! except that Eloquent's bulk `update` sets `updated_at`: use [`touch`] there.
//!
//! Also ports `App\Models\Concerns\Auditable`, `App\Models\Concerns\BelongsToTenant` and
//! `App\Models\Concerns\BranchScoped`.

use laravel::db::{IntoExpr, Values};
use laravel::model::{Changes, Column, Draft};
use laravel::time::civil::DateTime;

use super::context;
use crate::support::clock;

/// An id column, nullable or not.
pub trait IdColumn: IntoExpr + Clone + Send + Sync + 'static {
    fn of(id: u64) -> Self;

    /// The id, unless it's null or 0, which PHP treats alike in `if ($model->tenant_id)`.
    fn id(&self) -> Option<u64>;

    /// The id, unless it's null: PHP's `filled($id)`.
    fn given(&self) -> Option<u64>;
}

impl IdColumn for u64 {
    fn of(id: u64) -> Self {
        id
    }

    fn id(&self) -> Option<u64> {
        Some(*self).filter(|id| *id != 0)
    }

    fn given(&self) -> Option<u64> {
        Some(*self)
    }
}

impl IdColumn for Option<u64> {
    fn of(id: u64) -> Self {
        Some(id)
    }

    fn id(&self) -> Option<u64> {
        self.filter(|id| *id != 0)
    }

    fn given(&self) -> Option<u64> {
        *self
    }
}

/// `BelongsToTenant::creating`: the current tenant, unless the row names one.
pub fn tenant<M, T: IdColumn>(draft: &mut Draft<M>, column: Column<M, T>) {
    if draft.get(column).and_then(T::id).is_none()
        && let Some(tenant_id) = context::current().tenant_id()
    {
        draft.set(column, T::of(tenant_id));
    }
}

/// `BranchScoped::creating`: the signed-in account's current branch, unless the row names one.
pub async fn branch<M, T: IdColumn>(draft: &mut Draft<M>, column: Column<M, T>) -> laravel::Result<()> {
    let context = context::current();
    if context.check()
        && draft.get(column).and_then(T::id).is_none()
        && let Some(branch_id) = context.branch_id().await?
    {
        draft.set(column, T::of(branch_id));
    }

    Ok(())
}

/// `Auditable::auditActorId()`: the `web` user, when they belong to the row's tenant.
pub fn audit_actor(tenant_id: Option<u64>) -> Option<u64> {
    let context = context::current();
    let tenant_id = tenant_id.or_else(|| context.tenant_id())?;

    context
        .web_user()
        .filter(|user| user.tenant_id == tenant_id)
        .map(|user| user.id)
}

/// `Auditable::creating`.
pub fn audited<M>(
    draft: &mut Draft<M>,
    tenant_id: Option<u64>,
    created_by: Column<M, Option<u64>>,
    updated_by: Column<M, Option<u64>>,
) {
    if let Some(actor) = audit_actor(tenant_id) {
        for column in [created_by, updated_by] {
            if draft.get(column).copied().flatten().is_none() {
                draft.set(column, Some(actor));
            }
        }
    }
}

/// `HasUserstamps::creating`, which overwrites `updated_by` and checks no tenant.
pub fn userstamped<M>(draft: &mut Draft<M>, created_by: Column<M, Option<u64>>, updated_by: Column<M, Option<u64>>) {
    if let Some(user) = context::current().web_user() {
        if draft.get(created_by).copied().flatten().is_none() {
            draft.set(created_by, Some(user.id));
        }
        draft.set(updated_by, Some(user.id));
    }
}

/// Eloquent's `updateTimestamps()` on a new row, for one timestamp column.
pub fn created_time<M, T: TimeColumn>(draft: &mut Draft<M>, column: Column<M, T>) {
    if draft.get(column).is_none_or(T::is_blank) {
        draft.set(column, T::at(clock::now()));
    }
}

/// A timestamp column, nullable or not.
pub trait TimeColumn: IntoExpr + Clone + Send + Sync + 'static {
    fn at(time: DateTime) -> Self;

    fn is_blank(&self) -> bool;
}

impl TimeColumn for DateTime {
    fn at(time: DateTime) -> Self {
        time
    }

    fn is_blank(&self) -> bool {
        false
    }
}

impl TimeColumn for Option<DateTime> {
    fn at(time: DateTime) -> Self {
        Some(time)
    }

    fn is_blank(&self) -> bool {
        self.is_none()
    }
}

/// Eloquent's `updated_at` on a changed row, unless the update sets it.
pub fn updated_time<M>(field: &mut Option<DateTime>, changes: &Changes<M>, column: Column<M, Option<DateTime>>) {
    if !changes.has(column) {
        *field = Some(clock::now());
    }
}

/// Adds `updated_at` to a bulk update's values, as Eloquent's query builder does.
pub fn touch(values: Values) -> Values {
    values.set("updated_at", clock::now())
}
