//! `App\Services\Tenancy\DataPurge\PurgeNumbering`: document numbers after a purge. A counter never goes backwards, so numbering
//! goes on after the deleted documents. When the operator asks to start again, the counters of the
//! kinds that lost documents go, and each starts from the highest number that is left.

use laravel::db::{self, col};

use super::purge_config::DOCUMENT_NUMBERS;
use super::purge_plan::PurgePlan;
use crate::support::shared;

/// The kinds of numbers whose documents the plan deletes.
pub fn kinds(plan: &PurgePlan) -> Vec<&'static str> {
    DOCUMENT_NUMBERS
        .iter()
        .filter(|series| !plan.of(series.table).is_empty())
        .map(|series| series.kind)
        .collect()
}

pub async fn restart(tenant_id: u64, kinds: &[&str]) -> laravel::Result<()> {
    if kinds.is_empty() {
        return Ok(());
    }
    // A counter of one year or month is named `{kind}:{period}`.
    let counters = kinds
        .iter()
        .map(|kind| col("sequence_key").eq(*kind) | col("sequence_key").like(format!("{kind}:%")));

    shared::table("document_sequences")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(db::any(counters))
        .delete()
        .await?;

    Ok(())
}
