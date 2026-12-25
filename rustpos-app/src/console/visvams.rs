//! `App\Console\Commands\ImportVisvamsInventory`: VISVAM TRADERS' own data loads, run by hand.
//!
//! Also ports `App\Console\Commands\ReviewVisvamsInventory`: the source rows flagged for review.
//!
//! `visvams:refresh` has no PHP command: point-filament starts the fresh start of 2026-12-15 from
//! a tenant data migration, which Rust never runs.

use laravel::console::{Console, command};
use laravel::db::col;
use serde_json::{Value, json};

use crate::services::visvams::{Outcome, TENANTS, catalogue_refresh, inventory_import};
use crate::support::json::encode_unicode;
use crate::support::raw_row::{self, TextRow};
use crate::support::{php, shared};

/// Replace the VISVAM tenants' catalogue, suppliers and stock with the data set in
/// database/data/visvam-traders (a tenant already loaded is skipped)
#[command("visvams:import")]
async fn import_visvams_inventory(
    /// Only 13 (main) and 14 (test) are permitted; default is test first, then main
    #[arg(long)]
    tenant: Vec<String>,
    /// Reload even a tenant with sales, receipts or payments of its own; they are cleared too (a
    /// restorable backup is kept)
    #[arg(long)]
    force: bool,
    console: &mut Console,
) -> laravel::Result<u8> {
    let Some(tenants) = chosen(&tenant) else {
        console.error("Only tenant 13 or 14 is permitted.");

        return Ok(1);
    };
    let results = match Box::pin(inventory_import::run(&tenants, force)).await {
        Ok(results) => results,
        Err(error) => {
            console.error(error.to_string());

            return Ok(1);
        }
    };

    let mut failed = false;
    for (tenant, result) in results {
        console.line(format!("Tenant {tenant}: {}", result.code()));
        if result == Outcome::KeptTradingRecords {
            console.warn(format!(
                "Tenant {tenant} has sales, receipts or payments of its own and was left untouched. Add --force to replace them too."
            ));
        }
        failed |= matches!(
            result,
            Outcome::TenantMissing | Outcome::NotVisvams | Outcome::KeptTradingRecords
        );
    }

    Ok(u8::from(failed))
}

/// Start the VISVAM tenants afresh on the item sheet of 2026-12-15: products, stock and every
/// transaction are cleared first (a tenant already refreshed is skipped)
#[command("visvams:refresh")]
async fn refresh_visvams_catalogue(
    /// Only 13 (main) and 14 (test) are permitted; default is test first, then main
    #[arg(long)]
    tenant: Vec<String>,
    console: &mut Console,
) -> laravel::Result<u8> {
    let Some(tenants) = chosen(&tenant) else {
        console.error("Only tenant 13 or 14 is permitted.");

        return Ok(1);
    };
    // One at a time, so that a problem shows on the test workspace before the main one.
    for tenant in tenants {
        match Box::pin(catalogue_refresh::run(&[tenant])).await {
            Ok(results) => {
                for (tenant, result) in results {
                    console.line(format!("VISVAM catalogue refresh, tenant {tenant}: {}", result.code()));
                }
            }
            Err(error) => {
                console.error(error.to_string());

                return Ok(1);
            }
        }
    }

    Ok(0)
}

/// Export original VISVAM source rows flagged for review, explicitly scoped to one destination
/// tenant
#[command("visvams:review")]
async fn review_visvams_inventory(
    /// 13 (main) or 14 (test)
    tenant: String,
    /// Maximum source rows; 0 exports all flagged rows as JSON lines
    #[arg(long, default_value = "100")]
    limit: String,
    console: &mut Console,
) -> laravel::Result<u8> {
    let digits = !limit.is_empty() && limit.bytes().all(|byte| byte.is_ascii_digit());
    let Some(&[tenant_id]) = chosen(std::slice::from_ref(&tenant)).as_deref().filter(|_| digits) else {
        console.error("Choose tenant 13 or 14 and a non-negative row limit.");

        return Ok(1);
    };

    let mut left = match php::int(&limit).unsigned_abs() {
        0 => u64::MAX,
        limit => limit,
    };
    let mut after = 0_u64;
    while left > 0 {
        let columns = [
            "id",
            "product_id",
            "source_file",
            "source_row",
            "review_flags",
            "original_data",
        ];
        let texts = columns
            .iter()
            .map(|column| raw_row::text(column))
            .collect::<laravel::Result<Vec<_>>>()?;
        let rows: Vec<TextRow> = shared::table("visvams_import_rows")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("needs_review").eq(true))
            .filter(col("id").gt(after))
            .order_by(col("id").asc())
            .limit(left.min(500))
            .select(texts)
            .get()
            .await?;
        if rows.is_empty() {
            break;
        }
        left -= rows.len() as u64;

        for row in rows {
            let [id, product_id, source_file, source_row, flags, original] = row.0.try_into().map_err(|_| {
                laravel::Error::msg("A VISVAM source row does not have the columns that were asked for.")
            })?;
            let number = |value: Option<String>| value.map_or(0, |value| php::int(&value));
            let decoded = |value: Option<String>| -> laravel::Result<Value> {
                Ok(serde_json::from_str(value.as_deref().unwrap_or("null"))?)
            };
            after = number(id).unsigned_abs();
            let line = json!({
                "tenant_id": tenant_id,
                "product_id": number(product_id),
                "source_file": source_file,
                "source_row": number(source_row),
                "flags": decoded(flags)?,
                "original_data": decoded(original)?,
            });
            console.line(encode_unicode(&line, false));
        }
    }

    Ok(0)
}

/// The tenants named by `--tenant`, or `None` when one of them is not permitted.
fn chosen(given: &[String]) -> Option<Vec<u64>> {
    if given.is_empty() {
        return Some(vec![14, 13]);
    }

    given
        .iter()
        .map(|value| TENANTS.into_iter().find(|id| id.to_string() == *value))
        .collect()
}
