//! How much the people of each business use the system.

use std::collections::HashMap;

use laravel::db;
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;
use serde::{Deserialize, Serialize};

use super::Period;
use super::facts::{cash_refunds, float, invoices, returns};
use crate::models::returns::ReturnDoc;
use crate::models::sales::Invoice;
use crate::models::{AuditLog, User};
use crate::support::clock;
use crate::tenancy::Scoped;

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Person {
    pub id: u64,
    pub tenant_id: u64,
    pub name: String,
    /// `archived` for a deleted user.
    pub status: String,
    pub events: i64,
    pub logins: i64,
    pub invoices: i64,
    pub returns: i64,
    /// Paid back in cash.
    pub refunded: f64,
    pub last_activity: Option<String>,
    pub last_login: Option<String>,
    /// The name of the business.
    pub tenant: String,
}

#[derive(Default)]
pub(super) struct Usage {
    pub(super) people: Vec<Person>,
    pub(super) tenants: HashMap<u64, TenantUsage>,
}

#[derive(Default)]
pub(super) struct TenantUsage {
    pub(super) users: i64,
    pub(super) active_users: i64,
    pub(super) events: i64,
    pub(super) logins: i64,
    pub(super) last_activity: Option<String>,
}

/// What the audit log holds of someone.
#[derive(Clone, Default)]
struct Logged {
    events: i64,
    logins: i64,
    last_activity: Option<String>,
}

/// A business and one of its users.
type Key = (u64, u64);

pub(super) async fn of(ids: &[u64], period: Period) -> laravel::Result<Usage> {
    let by_tenant = logs_by_tenant(ids, period).await?;
    let by_user = logs_by_user(ids, period).await?;
    let sales = sales(ids, period).await?;
    let refunds = refunds(ids, period).await?;

    let mut usage = Usage::default();
    let users: Vec<User> = User::with_trashed()
        .await?
        .filter(User::tenant_id.is_in(ids.iter().copied()))
        .order_by(User::name)
        .get()
        .await?;
    for user in users {
        let key = (user.tenant_id, user.id);
        let logged = by_user.get(&key).cloned().unwrap_or_default();
        let invoices = sales.get(&key).copied().unwrap_or_default();
        let (returns, refunded) = refunds.get(&key).copied().unwrap_or_default();
        let is_deleted = user.deleted_at.is_some();
        let is_active = logged.events > 0 || invoices > 0 || returns > 0;

        let tenant = usage.tenants.entry(user.tenant_id).or_default();
        tenant.users += i64::from(!is_deleted);
        tenant.active_users += i64::from(is_active);
        if is_deleted && !is_active {
            continue;
        }
        usage.people.push(Person {
            id: user.id,
            tenant_id: user.tenant_id,
            status: if is_deleted { "archived".to_owned() } else { user.status },
            name: user.name,
            events: logged.events,
            logins: logged.logins,
            invoices,
            returns,
            refunded,
            last_activity: logged.last_activity,
            last_login: user.last_login_at.map(clock::format),
            tenant: String::new(),
        });
    }
    for (id, logged) in by_tenant {
        let tenant = usage.tenants.entry(id).or_default();
        tenant.events = logged.events;
        tenant.logins = logged.logins;
        tenant.last_activity = logged.last_activity;
    }

    Ok(usage)
}

async fn logs(ids: &[u64], period: Period) -> laravel::Result<db::Builder<AuditLog>> {
    Ok(AuditLog::scoped()
        .await?
        .filter(AuditLog::tenant_id.is_in(ids.iter().copied()))
        .filter(period.holds("audit_logs.created_at")))
}

fn logged() -> [db::Raw; 3] {
    [
        db::raw!("COUNT(*)"),
        db::raw!("CAST(SUM(CASE WHEN action = 'user.login' THEN 1 ELSE 0 END) AS DECIMAL(20, 0))"),
        db::raw!("MAX(created_at)"),
    ]
}

impl Logged {
    fn new(events: i64, logins: Option<Decimal>, last_activity: Option<DateTime>) -> Self {
        Self {
            events,
            logins: float(logins) as i64,
            last_activity: last_activity.map(clock::format),
        }
    }
}

async fn logs_by_tenant(ids: &[u64], period: Period) -> laravel::Result<HashMap<u64, Logged>> {
    let rows: Vec<(u64, i64, Option<Decimal>, Option<DateTime>)> = logs(ids, period)
        .await?
        .select_column(AuditLog::tenant_id)
        .add_select(logged())
        .group_by(["tenant_id"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(id, events, logins, last)| (id, Logged::new(events, logins, last)))
        .collect())
}

async fn logs_by_user(ids: &[u64], period: Period) -> laravel::Result<HashMap<Key, Logged>> {
    let rows: Vec<(u64, u64, i64, Option<Decimal>, Option<DateTime>)> = logs(ids, period)
        .await?
        .filter(AuditLog::actor_id.is_not_null())
        .select_column(AuditLog::tenant_id)
        .add_select([db::raw!("actor_id")])
        .add_select(logged())
        .group_by(["tenant_id", "actor_id"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(tenant, user, events, logins, last)| ((tenant, user), Logged::new(events, logins, last)))
        .collect())
}

async fn sales(ids: &[u64], period: Period) -> laravel::Result<HashMap<Key, i64>> {
    let rows: Vec<(u64, u64, i64)> = invoices(ids)
        .await?
        .filter(period.holds("invoices.created_at"))
        .filter(Invoice::created_by.is_not_null())
        .select_column(Invoice::tenant_id)
        .add_select([db::raw!("created_by"), db::raw!("COUNT(*)")])
        .group_by(["tenant_id", "created_by"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(tenant, user, count)| ((tenant, user), count))
        .collect())
}

async fn refunds(ids: &[u64], period: Period) -> laravel::Result<HashMap<Key, (i64, f64)>> {
    let rows: Vec<(u64, u64, i64, Option<Decimal>)> = returns(ids)
        .await?
        .filter(period.holds("returns.created_at"))
        .filter(ReturnDoc::created_by.is_not_null())
        .select_column(ReturnDoc::tenant_id)
        .add_select([db::raw!("created_by"), db::raw!("COUNT(*)"), cash_refunds().await?])
        .group_by(["tenant_id", "created_by"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(tenant, user, count, refunded)| ((tenant, user), (count, float(refunded))))
        .collect())
}
