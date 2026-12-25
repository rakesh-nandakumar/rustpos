//! The global scopes of `app/Models/Scopes`: which rows of a model the current context may see.
//!
//! `Model::query()` sees every tenant. Ported code calls [`Scoped::scoped`] instead, which is
//! PHP's `Model::query()`; `tests/scoping.rs` fails on a bare `query()` of a shared model.
//!
//! Also ports `App\Models\Concerns\DualBranchScoped`,
//! `App\Models\Concerns\HasAccessibleBranchScope` and `App\Models\Concerns\NullableBranchScoped`.

use laravel::db::{self, Builder, Condition, col};
use laravel::model::Model;

use super::context::{self, CurrentContext};
use crate::support::exceptions;

/// Which branch scope a model has.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum BranchRule {
    /// The model has no branch scope.
    None,
    /// `BranchScoped`: rows of the current branch.
    Own,
    /// `NullableBranchScoped`: rows of the current branch, and rows that belong to no branch.
    Nullable,
    /// `DualBranchScoped`: rows that come from or go to the current branch.
    Dual { from: &'static str, to: &'static str },
    /// `HasAccessibleBranchScope`: the branches the user can access. Only `Branch` has it.
    Accessible,
}

/// A model's global scopes.
#[derive(Clone, Copy, Debug)]
pub struct Scopes {
    /// `BelongsToTenant`.
    pub tenant: bool,
    pub branch: BranchRule,
    /// `SoftDeletes`.
    pub soft_deletes: bool,
}

/// Scopes to leave out of a query: PHP's `withoutGlobalScope(..)` and `withTrashed()`.
#[derive(Clone, Copy, Debug, Default)]
pub struct Without {
    pub tenant: bool,
    pub branch: bool,
    pub soft_deletes: bool,
}

/// A model of the shared database, with the global scopes of its PHP class.
pub trait Scoped: Model {
    /// The PHP class, which polymorphic columns and audit logs store.
    const PHP_CLASS: &'static str;
    const SCOPES: Scopes;

    /// PHP's `Model::withoutGlobalScopes()`: every tenant's rows, deleted ones included.
    fn unscoped() -> Builder<Self>;

    /// PHP's `Model::query()`: the rows the current context may see.
    fn scoped() -> impl Future<Output = laravel::Result<Builder<Self>>> + Send {
        Self::scoped_without(Without::default())
    }

    /// PHP's `Model::withTrashed()`.
    fn with_trashed() -> impl Future<Output = laravel::Result<Builder<Self>>> + Send {
        Self::scoped_without(Without {
            soft_deletes: true,
            ..Without::default()
        })
    }

    /// PHP's `Model::onlyTrashed()`.
    fn only_trashed() -> impl Future<Output = laravel::Result<Builder<Self>>> + Send {
        async {
            Ok(Self::with_trashed()
                .await?
                .filter(col(qualified::<Self>("deleted_at")).is_not_null()))
        }
    }

    /// PHP's `Model::withoutGlobalScope(..)`.
    fn scoped_without(without: Without) -> impl Future<Output = laravel::Result<Builder<Self>>> + Send {
        async move {
            Ok(conditions::<Self>(without)
                .await?
                .into_iter()
                .fold(Self::unscoped(), Builder::filter))
        }
    }

    /// The scopes as one condition, for an eager load, a join or a subquery on this model. PHP
    /// applies a related model's scopes there by itself.
    fn visible() -> impl Future<Output = laravel::Result<Condition>> + Send {
        Self::visible_without(Without::default())
    }

    /// The same condition without some of the scopes: `whereHas(.., fn ($q) => $q->withoutGlobalScope(..))`.
    fn visible_without(without: Without) -> impl Future<Output = laravel::Result<Condition>> + Send {
        async move {
            Ok(conditions::<Self>(without)
                .await?
                .into_iter()
                .reduce(|all, condition| all & condition)
                .unwrap_or_else(|| db::raw!("1 = 1").into()))
        }
    }
}

/// A condition that no row matches: PHP's `whereRaw('1 = 0')`.
pub fn never() -> Condition {
    db::raw!("1 = 0").into()
}

fn qualified<M: Model>(column: &str) -> String {
    format!("{}.{column}", M::META.table)
}

async fn conditions<M: Scoped>(without: Without) -> laravel::Result<Vec<Condition>> {
    let context = context::current();
    let mut conditions = Vec::new();
    if M::SCOPES.tenant && !without.tenant {
        conditions.extend(tenant_condition::<M>(&context)?);
    }
    if !without.branch {
        conditions.extend(branch_condition::<M>(&context).await?);
    }
    if M::SCOPES.soft_deletes && !without.soft_deletes {
        conditions.push(col(qualified::<M>("deleted_at")).is_null());
    }

    Ok(conditions)
}

/// `TenantScope`.
fn tenant_condition<M: Scoped>(context: &CurrentContext) -> laravel::Result<Option<Condition>> {
    if let Some(tenant_id) = context.tenant_id() {
        return Ok(Some(col(qualified::<M>("tenant_id")).eq(tenant_id)));
    }
    if context.is_central() {
        return Ok(None);
    }
    if context.running_in_console() {
        return Err(exceptions::runtime(format!(
            "Ambiguous tenant context: a query against tenant-scoped model [{}] ran in a console/queue/test process \
             with no tenant bound and no explicit CurrentContext::runWithoutTenant() opt-in. Bind a tenant \
             (CurrentContext::setTenant()/runForTenant()) or explicitly opt into an unscoped sweep \
             (CurrentContext::runWithoutTenant()).",
            M::PHP_CLASS
        )));
    }

    Ok(Some(never()))
}

/// The branches a branch-scoped query is limited to.
enum Branches {
    Any,
    /// "All branches" mode, for a user limited to these.
    In(Vec<u64>),
    One(u64),
    /// No branch can be resolved.
    Unknown,
}

/// The decision that the branch scopes share.
async fn branches(context: &CurrentContext) -> laravel::Result<Branches> {
    if !context.check() {
        return Ok(Branches::Any);
    }
    if context.is_all_branches() {
        return Ok(context
            .accessible_branch_ids()
            .await?
            .map_or(Branches::Any, Branches::In));
    }
    if context.has_unrestricted_branch_access().await? && !context.has_explicit_branch() {
        return Ok(Branches::Any);
    }

    Ok(context.branch_id().await?.map_or(Branches::Unknown, Branches::One))
}

async fn branch_condition<M: Scoped>(context: &CurrentContext) -> laravel::Result<Option<Condition>> {
    // Resolving a branch queries `Branch`, so each await is boxed to end the recursive type.
    // `Accessible`, the scope of `Branch`, never resolves one.
    Ok(match M::SCOPES.branch {
        BranchRule::None => None,
        BranchRule::Own => own_branch(context, &qualified::<M>("branch_id")).await?,
        // Unlike `BranchScope`, the next two PHP scopes also apply in the central panel.
        BranchRule::Nullable => {
            let column = qualified::<M>("branch_id");
            let column = column.as_str();
            match Box::pin(branches(context)).await? {
                Branches::Any => None,
                Branches::In(ids) => Some(col(column).is_null() | col(column).is_in(ids)),
                Branches::One(id) => Some(col(column).is_null() | col(column).eq(id)),
                Branches::Unknown => Some(col(column).is_null()),
            }
        }
        BranchRule::Dual { from, to } => {
            let (from, to) = (qualified::<M>(from), qualified::<M>(to));
            match Box::pin(branches(context)).await? {
                Branches::Any => None,
                Branches::In(ids) => Some(col(from).is_in(ids.clone()) | col(to).is_in(ids)),
                Branches::One(id) => Some(col(from).eq(id) | col(to).eq(id)),
                Branches::Unknown => Some(never()),
            }
        }
        BranchRule::Accessible => {
            if !context.check() || context.is_central() {
                None
            } else {
                context
                    .accessible_branch_ids()
                    .await?
                    .map(|ids| col(qualified::<M>("id")).is_in(ids))
            }
        }
    })
}

/// `CurrentContext::restrictToAccessibleBranches()`, which `BranchScope` uses.
async fn own_branch(context: &CurrentContext, column: &str) -> laravel::Result<Option<Condition>> {
    if context.is_central() {
        return Ok(None);
    }

    Ok(match Box::pin(branches(context)).await? {
        Branches::Any => None,
        Branches::In(ids) => Some(col(column).is_in(ids)),
        Branches::One(id) => Some(col(column).eq(id)),
        Branches::Unknown => Some(never()),
    })
}

/// `restrictToAccessibleBranches($query, $column)`, for a query that can't use a model's scope.
pub async fn restrict_to_accessible_branches<M>(query: Builder<M>, column: &str) -> laravel::Result<Builder<M>> {
    Ok(match own_branch(&context::current(), column).await? {
        Some(condition) => query.filter(condition),
        None => query,
    })
}
