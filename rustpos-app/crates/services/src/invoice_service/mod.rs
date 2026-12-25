//! `App\Services\InvoiceService`: sells the lines of an invoice, and undoes it again.
//!
//! [`create`] is the way in for every sale. It works out the prices, deals and totals by itself:
//! what the caller sends for them is only what its screen showed.

mod creation;
mod deletion;
mod legacy;
mod lines;
mod pricing;
mod resync;
mod selling;

pub use creation::{InvoiceHeader, create, create_for_quotation};
pub use deletion::delete;
pub use legacy::create_legacy;
pub use lines::{LineTotals, SaleLine};
pub use pricing::{QuotedLines, quote_lines};
pub use resync::resync_from_sales_order;

use crate::models::lookups::Status;
use crate::models::sales::Invoice;
use crate::support::exceptions;
use crate::tenancy::Scoped;

/// `$invoice->refresh()`.
async fn refresh(invoice: &mut Invoice) -> laravel::Result<()> {
    *invoice = Invoice::unscoped().find_or_fail(invoice.id).await?;

    Ok(())
}

async fn status_id(context: &str, code: &str) -> laravel::Result<u64> {
    Status::id_of(context, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no {context} status \"{code}\".")))
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
