//! `App\Support\Returns` and `App\Services\Returns`.

pub mod invoice_search_range;
pub mod pos_exchange;
pub mod refund_options;
pub mod returnable_sale;

use laravel::db::Builder;
use laravel::model::Relation;

use crate::models::lookups::Status;
use crate::models::returns::ReturnItem;
use crate::models::sales::{Invoice, InvoiceItem};
use crate::support::php;
use crate::tenancy::Scoped;

/// `ReturnResource::invoiceQuery()`: the sales whose goods can come back.
pub async fn open_invoices() -> laravel::Result<Builder<Invoice>> {
    let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;

    Ok(Invoice::scoped()
        .await?
        .filter(!Invoice::order_status.exists_where(cancelled)))
}

/// How much of an invoice's line earlier returns took back. Old returns name only the product, and
/// count for each of its lines.
pub async fn returned_quantity(line: &InvoiceItem) -> laravel::Result<f64> {
    let by_line = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::from_active_return().await?)
        .filter(ReturnItem::invoice_item_id.eq(line.id))
        .sum(ReturnItem::quantity)
        .await?;
    let by_product = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::from_active_return().await?)
        .filter(ReturnItem::invoice_id.eq(line.invoice_id))
        .filter(match line.product_id {
            Some(product_id) => ReturnItem::product_id.eq(product_id),
            None => ReturnItem::product_id.is_null(),
        })
        .filter(ReturnItem::invoice_item_id.is_null())
        .sum(ReturnItem::quantity)
        .await?;

    Ok(by_line.map_or(0.0, php::float) + by_product.map_or(0.0, php::float))
}
