//! `App\Services\Tenancy\DataPurge\TenantStateReconciler`: puts right what deleted records did to rows that stay. A voucher keeps
//! the uses that its deleted redemptions counted, and a customer the points that a deleted invoice
//! earned.
//!
//! Stock is left alone on purpose: a deleted sale doesn't bring the goods back. It changes only
//! when the operator picks "Zero on-hand stock".
//!
//! Every change is returned, so that the backup holds it and a restore can take it back.

use std::collections::{BTreeSet, HashSet};

use laravel::db::{self, Builder, Values, col, values};
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::Number;

use super::purge_plan::{Ids, PurgePlan};
use super::tenant_statuses;
use crate::models::lookups::Status;
use crate::support::{exceptions, php, shared};

const CHUNK: usize = 500;

/// Each table with stock, and its columns.
const STOCK: [(&str, &[&str]); 2] = [
    (
        "stock_batches",
        &["available_quantity", "reserved_quantity", "damaged_quantity"],
    ),
    ("branch_stock", &["quantity"]),
];

/// One change to a row that stays.
#[derive(Clone, Debug, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "lowercase")]
pub enum Change {
    /// A new status. It's taken back only while the row still has it.
    Set {
        table: String,
        id: u64,
        column: String,
        old: u64,
        new: u64,
    },
    /// Taken back by adding it the other way, which keeps what the tenant did since.
    Delta {
        table: String,
        id: u64,
        column: String,
        amount: Number,
    },
}

impl Change {
    fn delta(table: &str, id: u64, column: &str, amount: f64) -> Self {
        Self::Delta {
            table: table.to_owned(),
            id,
            column: column.to_owned(),
            amount: Number::from_f64(amount).expect("a stored amount is finite"),
        }
    }
}

/// What must be read before the rows go.
#[derive(Clone, Debug)]
pub struct Captured {
    vouchers: Vec<u64>,
    loyalty: Vec<Points>,
}

/// The points that deleted entries put on one balance.
#[derive(Clone, Copy, Debug)]
struct Points {
    customer_id: u64,
    program_id: u64,
    points: f64,
    earned: f64,
}

/// A line of the preview.
#[derive(Clone, Debug, Serialize)]
pub struct Repair {
    pub kind: &'static str,
    pub count: usize,
    pub description: String,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Reverted {
    pub reverted: u64,
    pub left_alone: u64,
}

/// The rows with stock on hand.
#[derive(Clone, Debug)]
pub struct StockTargets {
    pub stock_batches: Vec<u64>,
    pub branch_stock: Vec<u64>,
}

impl StockTargets {
    pub fn tables(&self) -> [(&'static str, &[u64]); 2] {
        [
            ("stock_batches", &self.stock_batches),
            ("branch_stock", &self.branch_stock),
        ]
    }
}

/// Reads what the rows to delete refer to. Call it before they go.
pub async fn capture(plan: &PurgePlan) -> laravel::Result<Captured> {
    let mut vouchers = Vec::new();
    let mut seen: HashSet<u64> = plan.of("vouchers").iter().copied().collect();
    for chunk in plan.of("voucher_redemptions").chunks(CHUNK) {
        let ids: Vec<u64> = shared::table("voucher_redemptions")
            .filter(col("id").is_in(chunk))
            .distinct()
            .pluck("voucher_id")
            .await?;
        vouchers.extend(ids.into_iter().filter(|id| seen.insert(*id)));
    }

    let mut loyalty: Vec<Points> = Vec::new();
    for chunk in plan.of("loyalty_point_transactions").chunks(CHUNK) {
        let sums: Vec<(u64, u64, Decimal, Decimal)> = shared::table("loyalty_point_transactions")
            .filter(col("id").is_in(chunk))
            // A reversed entry already took its points back.
            .filter(col("is_reversed").eq(false))
            .select((
                "customer_id",
                "program_id",
                db::raw!("SUM(points)"),
                db::raw!("SUM(CASE WHEN points > 0 THEN points ELSE 0 END)"),
            ))
            .group_by(["customer_id", "program_id"])
            .get()
            .await?;
        for (customer_id, program_id, points, earned) in sums {
            let (points, earned) = (php::float(points), php::float(earned));
            let known = loyalty
                .iter_mut()
                .find(|entry| entry.customer_id == customer_id && entry.program_id == program_id);
            match known {
                Some(entry) => {
                    entry.points += points;
                    entry.earned += earned;
                }
                None => loyalty.push(Points {
                    customer_id,
                    program_id,
                    points,
                    earned,
                }),
            }
        }
    }

    Ok(Captured { vouchers, loyalty })
}

/// What a purge would put right, for the preview. It only reads.
pub async fn preview(plan: &PurgePlan) -> laravel::Result<Vec<Repair>> {
    let captured = capture(plan).await?;
    let mut repairs = Vec::new();

    let vouchers = captured.vouchers.len();
    if vouchers > 0 {
        repairs.push(Repair {
            kind: "Vouchers",
            count: vouchers,
            description: format!(
                "{vouchers} voucher(s) that are kept will have their usage count and remaining balance recalculated \
                 from the redemptions left."
            ),
        });
    }

    let balances = existing_balances(plan.tenant_id, &captured.loyalty, plan.of("customer_loyalty_balances"))
        .await?
        .len();
    if balances > 0 {
        repairs.push(Repair {
            kind: "Loyalty points",
            count: balances,
            description: format!(
                "{balances} customer loyalty balance(s) will lose the points earned on the deleted records."
            ),
        });
    }

    if let Some(stock) = &plan.zero_stock {
        let place = if stock.branches.is_none() {
            "across every branch"
        } else {
            "in the selected branch(es)"
        };
        repairs.push(Repair {
            kind: "Stock",
            count: stock.rows,
            description: format!(
                "{} stock lot(s) and branch stock figure(s) {place} will be set to zero on hand.",
                php::number_format(stock.rows as f64, 0)
            ),
        });
    }

    Ok(repairs)
}

/// Makes the changes. Call it after the rows are gone.
pub async fn apply(plan: &PurgePlan, captured: &Captured) -> laravel::Result<Vec<Change>> {
    let mut changes = reconcile_vouchers(plan.tenant_id, &captured.vouchers).await?;
    changes.extend(reconcile_loyalty(plan.tenant_id, &captured.loyalty).await?);
    if let Some(stock) = &plan.zero_stock {
        changes.extend(zero_stock(plan.tenant_id, &stock.targets).await?);
    }

    Ok(changes)
}

/// Takes the changes back, for a restore.
pub async fn revert(tenant_id: u64, changes: &[Change]) -> laravel::Result<Reverted> {
    let row = |table: &str, id: u64| {
        shared::table(table)
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("id").eq(id))
    };

    let mut result = Reverted {
        reverted: 0,
        left_alone: 0,
    };
    for change in changes {
        let changed = match change {
            Change::Set {
                table,
                id,
                column,
                old,
                new,
            } => {
                row(table, *id)
                    .filter(col(column.clone()).eq(*new))
                    .update(Values::new().set(column, *old))
                    .await?
            }
            Change::Delta {
                table,
                id,
                column,
                amount,
            } => {
                let amount = amount
                    .as_f64()
                    .ok_or_else(|| exceptions::runtime("The backup holds an amount that isn't a number."))?;

                row(table, *id).increment(column, php::decimal(-amount)?).await?
            }
        };
        if changed > 0 {
            result.reverted += 1;
        } else {
            result.left_alone += 1;
        }
    }

    Ok(result)
}

fn has_stock() -> db::Condition {
    db::any(STOCK[0].1.iter().map(|column| col(*column).ne(0)))
}

/// How many lots and branch stock rows hold stock.
pub async fn stock_on_hand_count(tenant_id: u64) -> laravel::Result<u64> {
    let lots = shared::table("stock_batches")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(has_stock())
        .count()
        .await?;
    let stock = shared::table("branch_stock")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("quantity").ne(0))
        .count()
        .await?;

    Ok(lots + stock)
}

/// The rows with stock in these branches (`None` is every branch), without the ones in `deleted`.
pub async fn zero_stock_targets(
    tenant_id: u64,
    branches: Option<&[u64]>,
    deleted: &Ids,
) -> laravel::Result<StockTargets> {
    let find = async |table: &str, has_stock: db::Condition| -> laravel::Result<Vec<u64>> {
        let mut query: Builder = shared::table(table)
            .filter(col("tenant_id").eq(tenant_id))
            .filter(has_stock);
        if let Some(branches) = branches {
            query = query.filter(col("branch_id").is_in(branches));
        }
        let ids: Vec<u64> = query.order_by("id").pluck("id").await?;
        let deleted: BTreeSet<_> = deleted.get(table).into_iter().flatten().collect();

        Ok(ids.into_iter().filter(|id| !deleted.contains(id)).collect())
    };

    Ok(StockTargets {
        stock_batches: find("stock_batches", has_stock()).await?,
        branch_stock: find("branch_stock", col("quantity").ne(0)).await?,
    })
}

/// Counts each voucher's uses and its balance again from the redemptions that are left. One that
/// the deleted ones had used up can be used again.
async fn reconcile_vouchers(tenant_id: u64, ids: &[u64]) -> laravel::Result<Vec<Change>> {
    type Voucher = (u64, i64, Option<i64>, Option<Decimal>, Option<Decimal>, Option<u64>);

    let mut changes = Vec::new();
    let exhausted = tenant_statuses::id(tenant_id, Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED).await?;
    let active = tenant_statuses::id(tenant_id, Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE).await?;

    for chunk in ids.chunks(CHUNK) {
        let vouchers: Vec<Voucher> = shared::table("vouchers")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("id").is_in(chunk))
            .select([
                "id",
                "used_count",
                "usage_limit",
                "initial_balance",
                "remaining_balance",
                "status_id",
            ])
            .get()
            .await?;

        for (id, used_count, usage_limit, initial_balance, remaining_balance, status_id) in vouchers {
            let (uses, redeemed): (i64, Decimal) = shared::table("voucher_redemptions")
                .filter(col("voucher_id").eq(id))
                .filter(col("is_reversed").eq(false))
                .select((db::raw!("COUNT(*)"), db::raw!("COALESCE(SUM(redeemed_amount), 0)")))
                .first_or_fail()
                .await?;
            let initial_balance = initial_balance.map(php::float);
            let mut update = Values::new();
            let mut is_changed = false;

            if uses != used_count {
                update = update.set("used_count", uses);
                is_changed = true;
                changes.push(Change::Delta {
                    table: "vouchers".to_owned(),
                    id,
                    column: "used_count".to_owned(),
                    amount: (uses - used_count).into(),
                });
            }

            let mut remaining = remaining_balance.map_or(0.0, php::float);
            if let Some(initial) = initial_balance {
                let before = remaining;
                remaining = php::round(initial - php::float(redeemed), 2).max(0.0);
                let delta = php::round(remaining - before, 2);
                if delta != 0.0 {
                    update = update.set("remaining_balance", php::decimal(remaining)?);
                    is_changed = true;
                    changes.push(Change::delta("vouchers", id, "remaining_balance", delta));
                }
            }

            let still_exhausted =
                usage_limit.is_some_and(|limit| uses >= limit) || (initial_balance.is_some() && remaining <= 0.001);
            if let (Some(exhausted), Some(active)) = (exhausted, active)
                && status_id == Some(exhausted)
                && !still_exhausted
            {
                update = update.set("status_id", active);
                is_changed = true;
                changes.push(Change::Set {
                    table: "vouchers".to_owned(),
                    id,
                    column: "status_id".to_owned(),
                    old: exhausted,
                    new: active,
                });
            }

            if is_changed {
                shared::table("vouchers")
                    .filter(col("id").eq(id))
                    .update(update)
                    .await?;
            }
        }
    }

    Ok(changes)
}

/// Takes the points of the deleted entries off the balances, as `loyalty_service` reverses one.
async fn reconcile_loyalty(tenant_id: u64, deleted: &[Points]) -> laravel::Result<Vec<Change>> {
    let mut changes = Vec::new();
    for (balance, entry) in existing_balances(tenant_id, deleted, &[]).await? {
        let columns = [
            ("points_balance", balance.points, entry.points),
            ("lifetime_points", balance.lifetime, entry.earned),
        ];
        let mut update = Values::new();
        let mut is_changed = false;
        for (column, before, taken) in columns {
            let after = php::round(before - taken, 2).max(0.0);
            let delta = php::round(after - before, 2);
            if delta != 0.0 {
                update = update.set(column, php::decimal(after)?);
                is_changed = true;
                changes.push(Change::delta("customer_loyalty_balances", balance.id, column, delta));
            }
        }
        if is_changed {
            shared::table("customer_loyalty_balances")
                .filter(col("id").eq(balance.id))
                .update(update)
                .await?;
        }
    }

    Ok(changes)
}

struct Balance {
    id: u64,
    points: f64,
    lifetime: f64,
}

/// The balances that the entries were posted to, without the ones that go too.
async fn existing_balances(
    tenant_id: u64,
    deleted: &[Points],
    also_deleted: &[u64],
) -> laravel::Result<Vec<(Balance, Points)>> {
    let mut found = Vec::new();
    for entry in deleted {
        let balance: Option<(u64, Decimal, Decimal)> = shared::table("customer_loyalty_balances")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("customer_id").eq(entry.customer_id))
            .filter(col("program_id").eq(entry.program_id))
            .select(["id", "points_balance", "lifetime_points"])
            .first()
            .await?;
        if let Some((id, points, lifetime)) = balance.filter(|(id, ..)| !also_deleted.contains(id)) {
            let balance = Balance {
                id,
                points: php::float(points),
                lifetime: php::float(lifetime),
            };
            found.push((balance, *entry));
        }
    }

    Ok(found)
}

async fn zero_stock(tenant_id: u64, targets: &StockTargets) -> laravel::Result<Vec<Change>> {
    let mut changes = Vec::new();
    for ((table, ids), (_, columns)) in targets.tables().into_iter().zip(STOCK) {
        for chunk in ids.chunks(CHUNK) {
            let rows = shared::table(table)
                .filter(col("tenant_id").eq(tenant_id))
                .filter(col("id").is_in(chunk));
            let mut amounts: Vec<(u64, usize, f64)> = Vec::new();
            for (position, column) in columns.iter().enumerate() {
                let quantities: Vec<(u64, Decimal)> = rows.clone().select(["id", *column]).get().await?;
                let quantities = quantities
                    .into_iter()
                    .map(|(id, quantity)| (id, position, php::float(quantity)));
                amounts.extend(quantities.filter(|(_, _, quantity)| *quantity != 0.0));
            }
            amounts.sort_by_key(|(id, position, _)| (*id, *position));
            changes.extend(
                amounts
                    .into_iter()
                    .map(|(id, position, quantity)| Change::delta(table, id, columns[position], -quantity)),
            );

            let zero = columns.iter().fold(values! {}, |values, column| values.set(column, 0));
            rows.update(zero).await?;
        }
    }

    Ok(changes)
}
