//! What the lists of a business share: whose list it is, and the business's own audit trail, which
//! records the operator's address because the operator isn't one of its users.

use std::sync::Arc;

use admin::prelude::*;
use serde_json::Map;

use crate::models::Branch;
use crate::models::central::Tenant;
use crate::services::audit_log;
use crate::services::tenants::administration::operator_email;
use crate::tenancy::context;
use crate::tenancy::scope::Without;

/// Marks what the business's audit trail says was done from here, for its roles and users.
pub(super) const VIA: &str = "master_control";

pub(super) fn succeeded(cx: &Cx, title: impl Into<String>) {
    Notification::make().title(title.into()).success().send(cx);
}

/// `$this->getOwnerRecord()->getKey()`. A row's closures have the row as their record, which is of
/// this business, or the list wouldn't have it.
pub(super) fn owner_id(cx: &Cx) -> u64 {
    if let Some(tenant) = cx.find_record::<Tenant>() {
        return tenant.id;
    }
    let id = cx.any_record().map_or(0, |record| record.get("tenant_id").int());

    id.try_into().unwrap_or_default()
}

/// `Tenant::query()->find($record->tenant_id)`: `None` for a business that is gone.
pub(super) async fn tenant_of(tenant_id: u64) -> laravel::Result<Option<Arc<Tenant>>> {
    Ok(Tenant::scoped().await?.find(tenant_id).await?.map(Arc::new))
}

/// Writes what the operator did to a row into its business's audit trail. A business that is gone
/// gets nothing.
pub(super) async fn audit<M: Scoped>(tenant_id: u64, action: &str, row: &M, details: Value) -> laravel::Result<()> {
    let Some(tenant) = tenant_of(tenant_id).await? else {
        return Ok(());
    };
    let mut context_of = match details {
        Value::Object(details) => details,
        _ => Map::new(),
    };
    context_of.insert("central_admin".to_owned(), operator_email().into());
    context::current()
        .run_for_tenant(tenant, audit_log::record(action, row, context_of.into()))
        .await?;

    Ok(())
}

/// The branches of the list's business that take new tills and machines, by name. Never another
/// business's.
pub(super) async fn active_branches(tenant_id: u64) -> laravel::Result<Value> {
    let branches = Branch::scoped()
        .await?
        .filter(Branch::tenant_id.eq(tenant_id))
        .filter(Branch::is_active.eq(true))
        .order_by(Branch::name.asc())
        .get()
        .await?;

    Ok(pairs(branches.iter().map(|branch| (branch.id, branch.name.clone()))))
}

/// `$record->branch?->name`: the relation includes deleted branches.
pub(super) async fn branch_name(branch_id: Option<u64>) -> laravel::Result<Option<String>> {
    let Some(branch_id) = branch_id else {
        return Ok(None);
    };
    let without = Without {
        soft_deletes: true,
        ..Without::default()
    };

    Ok(Branch::scoped_without(without)
        .await?
        .find(branch_id)
        .await?
        .map(|branch| branch.name))
}
