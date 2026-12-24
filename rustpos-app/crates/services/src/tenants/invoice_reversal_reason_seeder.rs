//! `Database\Seeders\InvoiceReversalReasonSeeder`: why an invoice may be reversed.

use laravel::model::create;

use crate::models::lookups::InvoiceReversalReason;
use crate::tenancy::Scoped;

const REASONS: [(&str, &str, bool, u32); 7] = [
    ("customer_request", "Customer Request", true, 1),
    ("incorrect_item", "Incorrect Item", false, 2),
    ("pricing_error", "Pricing Error", false, 3),
    ("duplicate_invoice", "Duplicate Invoice", false, 4),
    ("return_exchange", "Return / Exchange", true, 5),
    ("system_error", "System Error", true, 6),
    ("other", "Other", true, 99),
];

/// Adds the current business's missing reasons.
pub async fn run() -> laravel::Result<()> {
    for (code, name, requires_note, sort_order) in REASONS {
        let known = InvoiceReversalReason::scoped()
            .await?
            .filter(InvoiceReversalReason::code.eq(code))
            .exists()
            .await?;
        if !known {
            create!(InvoiceReversalReason {
                code: code,
                name: name,
                requires_note: requires_note,
                sort_order: sort_order,
            })
            .await?;
        }
    }

    Ok(())
}
