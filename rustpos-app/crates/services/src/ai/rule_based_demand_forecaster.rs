//! `App\Services\Ai\RuleBasedDemandForecaster`: demand read from the stock movements. Sales count,
//! and invoice reversals undo them; returns don't.

use std::collections::HashMap;

use data::models::StockMovement;
use data::models::lookups::MovementType;
use data::support::php;
use data::tenancy::Scoped;
use data::tenancy::scope::Without;
use laravel::db;
use laravel::numeric::Decimal;
use laravel::time::ToSpan;
use laravel::time::civil::DateTime;

use super::demand_forecaster::DemandSignal;

type Row = (u64, Decimal, Decimal, Decimal, Option<DateTime>, Option<DateTime>);

/// One signal for each product that had any stock movement at the branch. The branch is the
/// caller's own choice, so the user's branch doesn't limit it.
pub async fn forecast(
    branch_id: u64,
    product_ids: &[u64],
    as_of: DateTime,
) -> laravel::Result<HashMap<u64, DemandSignal>> {
    if product_ids.is_empty() {
        return Ok(HashMap::new());
    }
    let sale = MovementType::id_of(MovementType::SALE).await?;
    let reversal = MovementType::id_of(MovementType::INVOICE_REVERSAL).await?;
    let types: Vec<u64> = sale.into_iter().chain(reversal).collect();
    if types.is_empty() {
        return Ok(HashMap::new());
    }

    // To the second, as PHP writes them into the query.
    let as_of = as_of.with().subsec_nanosecond(0).build()?;
    let sold_since = |days: i64| {
        let from = as_of.saturating_sub(days.days());
        let types = types.clone();

        db::raw!(
            "SUM(CASE WHEN movement_type_id IN ({...types}) AND created_at >= {from} THEN -quantity_change ELSE 0 END)"
        )
    };
    // No movement has the type 0: a tenant without a sale type never sold anything.
    let sale = sale.unwrap_or(0);

    let rows: Vec<Row> = StockMovement::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(StockMovement::branch_id.eq(branch_id))
    .filter(StockMovement::product_id.is_in(product_ids.to_vec()))
    .group_by(["product_id"])
    .select_column(StockMovement::product_id)
    .add_select([
        sold_since(7).alias("sold_7"),
        sold_since(30).alias("sold_30"),
        sold_since(90).alias("sold_90"),
        db::raw!("MAX(CASE WHEN movement_type_id = {sale} THEN created_at ELSE NULL END)").alias("last_sold_at"),
        db::raw!("MIN(created_at)").alias("first_seen_at"),
    ])
    .get()
    .await?;

    let sold = |quantity: Decimal| php::float(quantity).max(0.0);

    Ok(rows
        .into_iter()
        .map(|(product_id, sold_7, sold_30, sold_90, last_sold_at, first_seen_at)| {
            let signal = DemandSignal {
                sold_7: sold(sold_7),
                sold_30: sold(sold_30),
                sold_90: sold(sold_90),
                last_sold_at,
                first_seen_at,
            };

            (product_id, signal)
        })
        .collect())
}
