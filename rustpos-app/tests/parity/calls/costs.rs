//! The services that work out what stock and sales cost.

use app::models::catalog::Product;
use app::models::inventory::{GrnItem, StockBatch};
use app::models::sales::{Invoice, InvoiceItem};
use app::services::{cost_breakdown, invoice_cost_service, missing_cost_service};
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn breakdown(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run_breakdown(method, args).await)
}

async fn run_breakdown(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "recentFor" => {
            let product = args.model::<Product>(0, "product").await?;
            let limit = args.to::<Option<u64>>(1, "limit").unwrap_or(5);

            value!(cost_breakdown::recent_for(&product, limit).await?)
        }
        "forItem" => value!(cost_breakdown::for_item(&args.model::<GrnItem>(0, "item").await?).await?),
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

pub async fn invoice(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run_invoice(method, args).await)
}

async fn run_invoice(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        "unitCost" => value!(invoice_cost_service::unit_cost(&args.model::<StockBatch>(0, "batch").await?).await?),
        "netSales" => value!(invoice_cost_service::net_sales(&args.model::<Invoice>(0, "invoice").await?).await?),
        "captureNetSales" => {
            let mut invoice = args.model::<Invoice>(0, "invoice").await?;

            value!(invoice_cost_service::capture_net_sales(&mut invoice).await?)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

pub async fn missing(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run_missing(method, args).await)
}

async fn run_missing(method: &str, args: &Args) -> laravel::Result<Value> {
    Ok(match method {
        // All that PHP's query object shows. Its rows are compared in [`rows`].
        "query" => {
            let _query = missing_cost_service::query(args.to(0, "branchId")).await?;

            value!({ "pendingAttributes": [] })
        }
        "canCorrect" => value!(missing_cost_service::can_correct().await?),
        "amounts" => {
            value!(missing_cost_service::amounts(&args.model::<InvoiceItem>(0, "item").await?).await?)
        }
        "correct" => {
            let item = missing_cost_service::correct(args.to(0, "itemId"), args.get(1, "unitCost")).await?;

            args::model(&item)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

/// The rows of `MissingCostService@query`. PHP returns a query, whose rows a scenario reads with
/// `CurrentContext@runForTenant($tenant, [$query, 'get'], $branchId)`: PHP ignores the third
/// argument, and this runs the query again with it.
pub async fn rows(args: &Args) -> Option<laravel::Result<Value>> {
    let rows = match missing_cost_service::query(args.to(2, "branchId")).await {
        Ok(query) => query.get().await,
        Err(error) => Err(error),
    };

    json(rows.map(|rows| {
        rows.iter()
            .map(|row| {
                // The report reads these relations.
                let invoice = row.invoice.as_ref().expect("the query filters on the invoice");
                assert!(!invoice.items.is_empty() && invoice.branch.is_loaded() && row.unit.is_loaded());

                args::model(row)
            })
            .collect::<Value>()
    }))
}
