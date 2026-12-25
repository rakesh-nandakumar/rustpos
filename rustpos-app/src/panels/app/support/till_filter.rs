//! `TillFilter`: the "Till" filter of the sales lists. Each list says how its rows belong to a till.

use admin::prelude::*;
use laravel::db::{self, col};

use crate::models::Branch;
use crate::models::returns::ReturnItem;
use crate::models::sales::{Invoice, PosSession, Till};
use crate::support::lazy;
use crate::tenancy::context;
use crate::tenancy::scope::Without;

/// The scopes of PHP's `withoutGlobalScope(BranchScope::class)`.
const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};
const ANY_BRANCH_WITH_DELETED: Without = Without {
    soft_deletes: true,
    ..ANY_BRANCH
};

/// `TillFilter::make($apply)`: `apply` narrows the list to one till.
pub fn make<M, F, Fut>(apply: F) -> Filter
where
    M: Scoped + Clone + Sync,
    F: Fn(Builder<M>, u64) -> Fut + Clone + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Builder<M>>> + Send + 'static,
{
    SelectFilter::make("till_id")
        .label("Till")
        .options(|_: Cx| options())
        .searchable()
        .query(move |cx: Cx, query: Builder<M>| {
            let apply = apply.clone();
            async move {
                match cx.data().at("value").filled() {
                    true => apply(query, cx.data().at("value").id().unwrap_or_default()).await,
                    false => Ok(query),
                }
            }
        })
}

/// The tills the user may pick, in every branch they can access.
pub async fn options() -> laravel::Result<Value> {
    let context = context::current();
    let branches = context.branches().await?.into_iter().map(|branch| branch.id);
    let tills = Till::scoped_without(ANY_BRANCH)
        .await?
        .filter(Till::branch_id.is_in(branches.collect::<Vec<_>>()))
        .order_by(Till::name.asc());
    let tills = context.restrict_to_accessible_tills(tills, "tills.id").await?;

    let mut options = Vec::new();
    for till in tills.get().await? {
        let branch: Option<Branch> = lazy::one(None, till.branch_id).await?;
        let branch = branch.map(|branch| branch.name).filter(|name| !name.is_empty());
        let label = match branch {
            Some(branch) => format!("{} — {branch}", till.name),
            None => till.name,
        };
        options.push((till.id, label));
    }

    Ok(pairs(options))
}

/// The till's sales, deleted ones too: the list's own query decides which rows show.
pub async fn invoice_ids(till: u64) -> laravel::Result<db::Builder> {
    let sales = Invoice::scoped_without(ANY_BRANCH_WITH_DELETED).await?;

    Ok(sales.filter(Invoice::till_id.eq(till)).select_column(Invoice::id))
}

/// Returns that took back something sold at the till.
pub async fn return_ids(till: u64) -> laravel::Result<db::Builder> {
    let items = ReturnItem::scoped().await?;
    let of_till = ReturnItem::invoice_id.is_in(invoice_ids(till).await?);

    Ok(items.filter(of_till).select_column(ReturnItem::return_id))
}

/// Payments taken in the till's shifts, and those with no shift that pay one of its sales. PHP asks
/// for a claim of the payment; `claims` is the table of those.
pub async fn payments<M: Scoped>(query: Builder<M>, till: u64) -> laravel::Result<Builder<M>> {
    let session = col(format!("{}.pos_session_id", M::META.table));
    let shifts = PosSession::scoped_without(ANY_BRANCH_WITH_DELETED)
        .await?
        .filter(PosSession::till_id.eq(till))
        .select_column(PosSession::id);
    let paid = crate::support::shared::table("transaction_claims")
        .filter(col("transaction_claims.transaction_id").eq(col(format!("{}.id", M::META.table))))
        .filter(col("transaction_claims.invoice_id").is_in(invoice_ids(till).await?));
    let unshifted = session.clone().is_null() & db::exists(paid);

    Ok(query.filter(session.is_in(shifts) | unshifted))
}
