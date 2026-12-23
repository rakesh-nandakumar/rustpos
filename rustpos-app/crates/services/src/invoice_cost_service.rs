//! `App\Services\InvoiceCostService`: what sold stock cost, and which part of an invoice's total
//! each line brings in. Quantities and costs are in the product's base unit.

use std::collections::BTreeMap;

use data::models::catalog::Product;
use data::models::inventory::StockBatch;
use data::models::returns::ReturnItem;
use data::models::sales::{Invoice, InvoiceItem};
use data::support::php;
use data::tenancy::Scoped;
use laravel::model::update;
use laravel::numeric::Decimal;

use crate::stock_columns::cost as money;

/// The cost of one unit of a lot, or `None` when it isn't known. The lots of a product without
/// batch tracking are one pool, so theirs is the pool's average; this locks them.
pub async fn unit_cost(batch: &StockBatch) -> laravel::Result<Option<f64>> {
    let product = Product::with_trashed().await?.find(batch.product_id).await?;
    if let Some(product) = product
        && product.tracks_batches().await?
    {
        return Ok(batch.batch_cost.clone().map(php::float).filter(|cost| *cost >= 0.0));
    }

    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(batch.branch_id))
        .filter(StockBatch::product_id.eq(batch.product_id))
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .lock_for_update()
        .get()
        .await?;
    let quantity: f64 = lots.iter().map(|lot| php::float(lot.available_quantity.clone())).sum();
    let mut value = 0.0;
    for lot in &lots {
        match lot.batch_cost.clone().map(php::float) {
            Some(cost) if cost >= 0.0 => value += php::float(lot.available_quantity.clone()) * cost,
            _ => return Ok(None),
        }
    }

    Ok((quantity > 0.0).then(|| value / quantity))
}

/// Each line's share of what the invoice comes to without VAT, by line id. The last line that
/// costs anything takes what rounding leaves.
pub async fn net_sales(invoice: &Invoice) -> laravel::Result<BTreeMap<u64, f64>> {
    Ok(match invoice.items.try_loaded() {
        Some(items) => shares(invoice, items),
        None => shares(invoice, &items_of(invoice).await?),
    })
}

fn shares(invoice: &Invoice, items: &[InvoiceItem]) -> BTreeMap<u64, f64> {
    let total = |item: &InvoiceItem| php::float(item.line_total.clone());
    let base: f64 = items.iter().map(|item| total(item).max(0.0)).sum();
    let payable = php::float(invoice.net_total.clone()) - php::float(invoice.vat_total.clone());
    let target = php::round(payable.max(0.0), 2);
    let last_id = items.iter().rfind(|item| total(item) > 0.0).map(|item| item.id);

    let mut remaining = target;
    let mut shares = BTreeMap::new();
    for item in items {
        let share = if Some(item.id) == last_id {
            remaining
        } else if base > 0.0 {
            php::round(target * total(item).max(0.0) / base, 2).min(remaining)
        } else {
            remaining.min(0.0)
        };
        shares.insert(item.id, share);
        remaining = php::round(remaining - share, 2);
    }

    shares
}

/// Saves each line's share of the invoice as it was sold, and works its returns out again from it.
/// The cost that a return took back stays as it is.
pub async fn capture_net_sales(invoice: &mut Invoice) -> laravel::Result<()> {
    invoice.load(Invoice::items).await?;
    let shares = net_sales(invoice).await?;

    for item in invoice.items.iter_mut() {
        let amount = shares.get(&item.id).copied().unwrap_or(0.0);
        update!(item {
            original_net_sales: money(amount)?
        })
        .await?;

        let returns = ReturnItem::scoped()
            .await?
            .filter(ReturnItem::from_active_return().await?)
            .filter(ReturnItem::invoice_item_id.eq(item.id))
            .get()
            .await?;
        for mut returned in returns {
            let revenue =
                amount * php::float(returned.quantity.clone()) / php::float(item.quantity.clone()).max(0.000001);
            let assumed = if returned.verified_cogs_reversal.is_none() && returned.is_add_back_to_stock {
                revenue
            } else {
                0.0
            };
            update!(returned {
                net_sales_reversal: money(revenue)?,
                assumed_cogs_reversal: money(assumed)?,
            })
            .await?;
        }
    }

    Ok(())
}

/// `$invoice->items` of an invoice that was read without them.
async fn items_of(invoice: &Invoice) -> laravel::Result<Vec<InvoiceItem>> {
    InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await
}
