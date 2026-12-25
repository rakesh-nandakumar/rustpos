//! What the sales, the returns and the tills of the businesses say.

use std::collections::HashMap;

use laravel::db::{self, Builder, Condition};
use laravel::model::Relation;
use laravel::numeric::Decimal;
use laravel::time::Unit;
use laravel::time::civil::Date;

use super::{ANY_BRANCH, Period};
use crate::models::lookups::Status;
use crate::models::returns::{RefundMethod, ReturnDoc, ReturnItem};
use crate::models::sales::{Invoice, PosSession};
use crate::support::{clock, php};
use crate::tenancy::Scoped;

#[derive(Clone, Copy, Default)]
pub(super) struct Invoiced {
    pub(super) count: i64,
    pub(super) amount: f64,
}

#[derive(Clone, Copy, Default)]
pub(super) struct Refunds {
    pub(super) count: i64,
    pub(super) total: f64,
    pub(super) cash: f64,
}

#[derive(Clone, Copy, Default)]
pub(super) struct Shortage {
    pub(super) count: i64,
    pub(super) amount: f64,
}

/// What the sales, returns and tills say, by business.
pub(super) struct Facts {
    pub(super) invoices: HashMap<u64, Invoiced>,
    pub(super) refunds: HashMap<u64, Refunds>,
    /// What customers owe now. It isn't called overdue: an invoice has no due date.
    pub(super) outstanding: HashMap<u64, f64>,
    pub(super) aging: [f64; 4],
    pub(super) shortages: HashMap<u64, Shortage>,
    /// How many invoices a business made on a day.
    pub(super) activity: Vec<(u64, Date, i64)>,
}

impl Facts {
    pub(super) async fn of(ids: &[u64], period: Period) -> laravel::Result<Self> {
        let invoices: Vec<(u64, i64, Option<Decimal>)> = invoices(ids)
            .await?
            .filter(period.holds("invoices.created_at"))
            .select_column(Invoice::tenant_id)
            .add_select([db::raw!("COUNT(*)"), db::raw!("SUM(net_total)")])
            .group_by(["tenant_id"])
            .get()
            .await?;
        let refunds: Vec<(u64, i64, Option<Decimal>, Option<Decimal>)> = returns(ids)
            .await?
            .filter(period.holds("returns.created_at"))
            .select_column(ReturnDoc::tenant_id)
            .add_select([
                db::raw!("COUNT(*)"),
                db::raw!("SUM(refund_amount)"),
                cash_refunds().await?,
            ])
            .group_by(["tenant_id"])
            .get()
            .await?;
        let owed = Self::owed(ids).await?;
        let outstanding: Vec<(u64, Option<Decimal>)> = owed
            .clone()
            .select_column(Invoice::tenant_id)
            .add_select([db::raw!("SUM(balance)")])
            .group_by(["tenant_id"])
            .get()
            .await?;
        let by_day: Vec<(Date, Option<Decimal>)> = owed
            .select_column(db::raw!("DATE(created_at)"))
            .add_select([db::raw!("SUM(balance)")])
            .group_by([db::raw!("DATE(created_at)")])
            .get()
            .await?;
        let mut aging = [0.0; 4];
        for (day, amount) in by_day {
            let age = match days_between(day, period.until)? {
                ..=7 => 0,
                8..=30 => 1,
                31..=60 => 2,
                _ => 3,
            };
            aging[age] += float(amount);
        }
        let shortages: Vec<(u64, i64, Option<Decimal>)> = PosSession::scoped_without(ANY_BRANCH)
            .await?
            .filter(PosSession::tenant_id.is_in(ids.iter().copied()))
            .filter(period.holds("pos_sessions.closed_at"))
            .filter(PosSession::variance.lt(Decimal::from(0)))
            .select_column(PosSession::tenant_id)
            .add_select([db::raw!("COUNT(*)"), db::raw!("SUM(variance)")])
            .group_by(["tenant_id"])
            .get()
            .await?;
        let activity: Vec<(u64, Date, i64)> = self::invoices(ids)
            .await?
            .filter(period.holds("invoices.created_at"))
            .select_column(Invoice::tenant_id)
            .add_select([db::raw!("DATE(created_at)"), db::raw!("COUNT(*)")])
            .group_by([db::raw!("tenant_id"), db::raw!("DATE(created_at)")])
            .get()
            .await?;

        Ok(Self {
            invoices: invoices
                .into_iter()
                .map(|(id, count, amount)| {
                    (
                        id,
                        Invoiced {
                            count,
                            amount: float(amount),
                        },
                    )
                })
                .collect(),
            refunds: refunds
                .into_iter()
                .map(|(id, count, total, cash)| {
                    let refunds = Refunds {
                        count,
                        total: float(total),
                        cash: float(cash),
                    };

                    (id, refunds)
                })
                .collect(),
            outstanding: outstanding
                .into_iter()
                .map(|(id, amount)| (id, float(amount)))
                .collect(),
            aging,
            shortages: shortages
                .into_iter()
                .map(|(id, count, amount)| {
                    (
                        id,
                        Shortage {
                            count,
                            amount: float(amount),
                        },
                    )
                })
                .collect(),
            activity,
        })
    }

    async fn owed(ids: &[u64]) -> laravel::Result<Builder<Invoice>> {
        Ok(invoices(ids)
            .await?
            .filter(Invoice::balance.gt(Decimal::from(0)))
            .filter(Invoice::created_at.le(clock::now())))
    }
}

pub(super) fn float(sum: Option<Decimal>) -> f64 {
    sum.map_or(0.0, php::float)
}

fn days_between(from: Date, until: Date) -> laravel::Result<i64> {
    Ok(from.until((Unit::Day, until))?.get_days().into())
}

/// The sales that count, of every branch.
pub(super) async fn invoices(ids: &[u64]) -> laravel::Result<Builder<Invoice>> {
    Ok(Invoice::scoped_without(ANY_BRANCH)
        .await?
        .filter(Invoice::tenant_id.is_in(ids.iter().copied()))
        .filter(!Invoice::order_status.exists_where(is_void().await?)))
}

/// The returns that count: not cancelled, and of a sale that counts.
pub(super) async fn returns(ids: &[u64]) -> laravel::Result<Builder<ReturnDoc>> {
    let cancelled = Status::visible().await? & Status::code.eq(Status::RETURN_CANCELLED);
    let invoice = Invoice::visible_without(ANY_BRANCH).await? & !Invoice::order_status.exists_where(is_void().await?);
    let item = ReturnItem::visible().await? & ReturnItem::invoice.exists_where(invoice);

    Ok(ReturnDoc::scoped_without(ANY_BRANCH)
        .await?
        .filter(ReturnDoc::tenant_id.is_in(ids.iter().copied()))
        .filter(!ReturnDoc::status.exists_where(cancelled))
        .filter(ReturnDoc::items.exists_where(item)))
}

async fn is_void() -> laravel::Result<Condition> {
    Ok(Status::visible().await? & Status::code.is_in([Status::CANCELLED, Status::VOID]))
}

/// The sum of what was paid back in cash. PHP looks for one refund method called "cash" among all
/// businesses, so of a business with its own list only the cash back of an exchange counts.
pub(super) async fn cash_refunds() -> laravel::Result<db::Raw> {
    let cash: Option<u16> = RefundMethod::scoped()
        .await?
        .filter(RefundMethod::code.eq("cash"))
        .value(RefundMethod::id)
        .await?;
    let cash = cash.map_or(-1, i64::from);

    Ok(db::raw!(
        "SUM(CASE WHEN refund_method_id = {cash} THEN refund_amount ELSE COALESCE(exchange_cash_back, 0) END)"
    ))
}

pub(super) fn weekly<'a>(activity: impl Iterator<Item = &'a (u64, Date, i64)>, from: Date, days: i64) -> Vec<i64> {
    let mut weeks = vec![0; (days / 7) as usize];
    for (_, day, invoices) in activity {
        let week = days_between(from, *day)
            .ok()
            .and_then(|days| usize::try_from(days / 7).ok())
            .and_then(|week| weeks.get_mut(week));
        if let Some(week) = week {
            *week += invoices;
        }
    }

    weeks
}
