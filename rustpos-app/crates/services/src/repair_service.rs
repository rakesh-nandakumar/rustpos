//! `App\Services\RepairService`: sold goods that a customer brings back to be repaired.

use data::models::lookups::Status;
use data::models::sales::{Invoice, InvoiceItem, Repair};
use data::services::{audit_log, document_number_service};
use data::support::{clock, exceptions, php, shared};
use data::tenancy::Scoped;
use laravel::model::{Relation, create, update};
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::returns::invoice_search_range;

const NOT_SEEDED_FOR_NOTES: &str =
    "Repair statuses are not seeded. Run the lookup seeder before creating repair notes.";
const NOT_SEEDED_FOR_COMPLETION: &str =
    "Repair statuses are not seeded. Run the lookup seeder before completing repairs.";

/// What the invoice was searched by. The chosen one must still match it.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct InvoiceSearch {
    pub customer_id: Option<u64>,
    /// With a product, the sale's date counts too.
    pub product_id: Option<u64>,
    pub invoice_from: Option<String>,
    pub invoice_until: Option<String>,
}

pub async fn create_from_invoice(
    invoice_id: u64,
    invoice_item_id: u64,
    note: Option<&str>,
    search: &InvoiceSearch,
) -> laravel::Result<Repair> {
    shared::transaction(async |_| {
        let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;
        let invoice = Invoice::scoped()
            .await?
            .filter(!Invoice::order_status.exists_where(cancelled))
            .lock_for_update()
            .find(invoice_id)
            .await?
            .ok_or_else(|| exceptions::invalid("invoice_id", "Select a valid sales invoice."))?;
        let item = InvoiceItem::scoped()
            .await?
            .filter(InvoiceItem::invoice_id.eq(invoice.id))
            .find(invoice_item_id)
            .await?
            .ok_or_else(|| exceptions::invalid("invoice_item_id", "Select a product from the chosen invoice."))?;

        if let Some(customer_id) = search.customer_id
            && invoice.customer_id.unwrap_or(0) != customer_id
        {
            return Err(exceptions::invalid(
                "invoice_id",
                "Choose an invoice belonging to the selected customer.",
            ));
        }
        if let Some(product_id) = search.product_id
            && (item.product_id.unwrap_or(0) != product_id || !is_in_range(&invoice, search)?)
        {
            return Err(exceptions::invalid(
                "invoice_id",
                "Choose an invoice matching the product and date range.",
            ));
        }

        let status_id = Status::id_of(Status::CTX_REPAIR, Status::REPAIR_PENDING)
            .await?
            .ok_or_else(|| exceptions::runtime(NOT_SEEDED_FOR_NOTES))?;
        let repair = create!(Repair {
            repair_number: document_number_service::next("repair").await?,
            invoice_id: invoice.id,
            invoice_item_id: item.id,
            invoice_number: invoice.invoice_number.clone(),
            product_name: item.product_name.clone(),
            product_sku: item.product_sku.clone(),
            customer_id: invoice.customer_id,
            branch_id: invoice.branch_id,
            status_id,
            repair_note: note
                .filter(|note| php::filled(Some(note)))
                .map(|note| php::trim(note).to_owned()),
            received_at: clock::now(),
        })
        .await?;

        audit_log::record(
            "repair.created",
            &repair,
            json!({
                "repair_number": repair.repair_number,
                "invoice_number": repair.invoice_number,
                "product_name": repair.product_name,
            }),
        )
        .await?;

        Ok(repair)
    })
    .await
}

fn is_in_range(invoice: &Invoice, search: &InvoiceSearch) -> laravel::Result<bool> {
    let Some(sold_at) = invoice.created_at else {
        return Ok(false);
    };

    invoice_search_range::contains(sold_at, search.invoice_from.as_deref(), search.invoice_until.as_deref())
}

pub async fn complete(repair_id: u64) -> laravel::Result<Repair> {
    shared::transaction(async |_| {
        let mut repair = Repair::scoped()
            .await?
            .lock_for_update()
            .find_or_fail(repair_id)
            .await?;
        let status = async |code| {
            Status::id_of(Status::CTX_REPAIR, code)
                .await?
                .ok_or_else(|| exceptions::runtime(NOT_SEEDED_FOR_COMPLETION))
        };
        let completed = status(Status::REPAIR_COMPLETED).await?;
        let pending = status(Status::REPAIR_PENDING).await?;
        if repair.status_id != pending {
            return Err(exceptions::invalid(
                "repair",
                "Only pending repairs can be marked completed.",
            ));
        }

        update!(repair {
            status_id: completed,
            completed_at: clock::now(),
        })
        .await?;
        audit_log::record(
            "repair.completed",
            &repair,
            json!({ "repair_number": repair.repair_number }),
        )
        .await?;

        Repair::scoped().await?.find_or_fail(repair_id).await
    })
    .await
}
