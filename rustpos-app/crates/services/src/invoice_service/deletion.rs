//! Undoes a whole invoice.

use laravel::model::Relation;
use serde_json::json;

use super::{refuse, status_id};
use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::customers::{Customer, CustomerCreditLedger};
use crate::models::inventory::{ProductSerial, StockBatch};
use crate::models::lookups::{MovementType, Status};
use crate::models::returns::CreditNote;
use crate::models::sales::{Invoice, InvoiceItem, Transaction, TransactionClaim};
use crate::models::vouchers::VoucherRedemption;
use crate::support::{exceptions, lazy, php, shared};
use crate::tenancy::Scoped;
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::{
    audit_log, batch_service, cash_movement_service, customer_credit_service, loyalty_service, serial_service,
    stock_movement_service, unit_conversion_service, voucher_service,
};

/// Puts the invoice's stock back, deletes its payments, returns the credit, vouchers and points that
/// it used, and marks it as deleted. It refuses when a credit note was spent on the invoice, or when
/// one of its payments also pays other invoices.
pub async fn delete(invoice: &mut Invoice) -> laravel::Result<()> {
    if invoice.deleted_at.is_some() {
        return Err(exceptions::invalid_argument("Invoice is already deleted."));
    }

    shared::transaction(async |_| {
        let has_claimed_note = CreditNote::scoped()
            .await?
            .filter(CreditNote::claimed_invoice_id.eq(invoice.id))
            .filter(CreditNote::status_id.eq(status_id(Status::CTX_CREDIT_NOTE, Status::CLAIMED).await?))
            .exists()
            .await?;
        if has_claimed_note {
            return refuse(
                "Cannot delete invoice: a claimed credit note is linked to it. Reverse the credit note claim first.",
            );
        }

        let claims = TransactionClaim::scoped()
            .await?
            .filter(TransactionClaim::invoice_id.eq(invoice.id))
            .get()
            .await?;
        let payments = payments_of(invoice, &claims).await?;

        restore_stock(invoice).await?;
        for mut payment in payments {
            if payment.deleted_at.is_none() {
                Box::pin(payment.trash()).await?;
            }
        }
        cash_movement_service::remove_reversed_invoice_cash(invoice).await?;

        let customer: Option<Customer> = lazy::one_with_trashed(None, invoice.customer_id).await?;
        if let Some(customer) = &customer {
            return_credit(invoice, customer).await?;
        }
        Box::pin(voucher_service::unissue_gifts_of(invoice)).await?;
        let redemptions = VoucherRedemption::scoped()
            .await?
            .filter(VoucherRedemption::invoice_id.eq(invoice.id))
            .filter(VoucherRedemption::is_reversed.eq(false))
            .get()
            .await?;
        for mut redemption in redemptions {
            let reason = format!("Invoice {} deleted.", invoice.invoice_number);
            Box::pin(voucher_service::reverse(&mut redemption, &reason)).await?;
        }
        Box::pin(loyalty_service::reverse(invoice)).await?;

        audit_log::record(
            "invoice.deleted",
            &*invoice,
            json!({
                "invoice_number": invoice.invoice_number,
                "customer": customer.map(|customer| customer.business_name),
                "net_total": invoice.net_total.round(2).to_string(),
                "claims_reversed": claims.len(),
            }),
        )
        .await?;

        invoice.trash().await
    })
    .await
}

/// The payments of the invoice, as long as none of them also pays another one. Claims on deleted
/// invoices don't count.
async fn payments_of(invoice: &Invoice, claims: &[TransactionClaim]) -> laravel::Result<Vec<Transaction>> {
    let mut payments = Vec::with_capacity(claims.len());
    for claim in claims {
        let payment: Option<Transaction> = lazy::one_with_trashed(None, claim.transaction_id).await?;
        let Some(payment) = payment else {
            continue;
        };
        let is_shared = TransactionClaim::scoped()
            .await?
            .filter(TransactionClaim::transaction_id.eq(payment.id))
            .filter(TransactionClaim::invoice_id.ne(invoice.id))
            .filter(TransactionClaim::invoice.exists_where(Invoice::visible().await?))
            .exists()
            .await?;
        if is_shared {
            return refuse(format!(
                "Cannot delete invoice: transaction {} also settles other invoices. Unallocate it manually first.",
                payment.transaction_number
            ));
        }
        payments.push(payment);
    }

    Ok(payments)
}

async fn restore_stock(invoice: &Invoice) -> laravel::Result<()> {
    let branch_id = invoice.branch_id.unwrap_or_default();
    let branch: Option<Branch> = lazy::one_with_trashed(None, invoice.branch_id).await?;
    let items = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await?;

    for item in items {
        let Some(product_id) = item.product_id else {
            continue;
        };
        let product: Option<Product> = lazy::one_with_trashed(None, product_id).await?;
        let quantity = php::float(item.quantity.clone());
        let base_quantity = match (&product, item.unit_id) {
            (Some(product), Some(unit_id)) => {
                // PHP reads the product without its base unit here, so even that one is looked up
                // among the product's units.
                let product = Product {
                    base_unit_id: None,
                    ..product.clone()
                };

                unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?
            }
            _ => quantity,
        };
        let cost = item
            .cogs_total
            .clone()
            .map(|cost| php::float(cost) / base_quantity.max(0.000001));

        stock_movement_service::record(
            branch_id,
            product_id,
            MovementType::INVOICE_REVERSAL,
            base_quantity,
            cost,
            Some(Invoice::PHP_CLASS),
            Some(invoice.id),
            Some(&invoice.invoice_number),
            Some(&format!("Invoice deletion reversal of {}", invoice.invoice_number)),
            Some(&product.map_or_else(|| format!("Product#{product_id}"), |product| product.name)),
            branch.as_ref().map(|branch| branch.name.as_str()),
            item.stock_batch_id,
            false,
        )
        .await?;

        let lot: Option<StockBatch> = lazy::one(None, item.stock_batch_id).await?;
        if let Some(mut lot) = lot {
            batch_service::restock(&mut lot, base_quantity, cost).await?;
        }
        let serial: Option<ProductSerial> = lazy::one(None, item.product_serial_id).await?;
        if let Some(mut serial) = serial {
            serial_service::reverse_sale(&mut serial, branch_id).await?;
        }
    }

    Ok(())
}

/// Gives back the customer's credit that paid for the invoice.
async fn return_credit(invoice: &Invoice, customer: &Customer) -> laravel::Result<()> {
    let spent = CustomerCreditLedger::scoped()
        .await?
        .filter(CustomerCreditLedger::customer_id.eq(customer.id))
        .filter(CustomerCreditLedger::r#type.eq("credit_out"))
        .filter(CustomerCreditLedger::reference_type.eq(Invoice::PHP_CLASS))
        .filter(CustomerCreditLedger::reference_id.eq(invoice.id))
        .get()
        .await?;
    let note = format!("Credit reversal for deleted invoice {}", invoice.invoice_number);
    for entry in spent {
        let amount = php::float(entry.amount);
        if amount > 0.001 {
            customer_credit_service::credit(customer, amount, invoice, Some(&note)).await?;
        }
    }

    Ok(())
}
