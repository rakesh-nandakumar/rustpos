use app::models::central::Tenant;
use app::models::sales::{Invoice, InvoiceItem};
use app::services::documents::invoice_business::{self, InvoiceBusiness};
use app::services::documents::invoice_document::{self as document, InvoiceDocument};
use app::services::documents::invoice_document_line::{self as line, InvoiceDocumentLine};
use app::services::documents::{invoice_barcode, invoice_code, provisional_receipt, sample_invoice};
use serde_json::{Value, json as value};

use super::json;
use crate::args::Args;

fn optional(args: &Args, index: usize, name: &str) -> Option<String> {
    args.to(index, name)
}

/// A `$new InvoiceBusiness` argument, or one that an earlier call returned.
fn business(args: &Args, index: usize) -> InvoiceBusiness {
    let given = args.get(index, "business");
    let props = given.get("args").unwrap_or(given);

    serde_json::from_value(props.clone()).expect("an invoice business")
}

pub async fn code(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let code = || optional(args, 0, "code");

    match method {
        "barcode" => json(Ok(invoice_code::barcode(code().as_deref()))),
        "candidates" => json(Ok(invoice_code::candidates(code().as_deref()))),
        "valuesFor" => json(Ok(invoice_code::values_for(code().as_deref(), &args.text(1, "column")))),
        _ => None,
    }
}

pub async fn barcode(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "svg" => json(Ok(invoice_barcode::svg(optional(args, 0, "number").as_deref()))),
        "values" => json(Ok(invoice_barcode::values(&args.text(0, "code")))),
        _ => None,
    }
}

/// An instance method runs on what the setup binds in PHP, so a step names it as an argument.
pub async fn invoice_business(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "fromSettings" => json(Ok(invoice_business::from_settings(args.get(0, "settings")))),
        "forTenant" => json(tenant_business(args).await),
        "displayName" => json(Ok(
            business(args, 1).display_name(optional(args, 0, "fallback").as_deref())
        )),
        "monogram" => json(Ok(business(args, 1).monogram(optional(args, 0, "fallback").as_deref()))),
        "registrationLines" => json(Ok(business(args, 0).registration_lines())),
        "contactLines" => json(Ok(business(args, 0).contact_lines())),
        _ => None,
    }
}

async fn tenant_business(args: &Args) -> laravel::Result<InvoiceBusiness> {
    let tenant = args.optional_model::<Tenant>(0, "tenant").await?;

    invoice_business::for_tenant(tenant.as_ref()).await
}

pub async fn invoice_document(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let document = |index: usize| args.to::<InvoiceDocument>(index, "document");

    match method {
        "fromInvoice" => json(from_invoice(args).await),
        "quantityText" => json(Ok(document::quantity_text(args.float(0, "quantity")))),
        "issuedAt" => json(
            args.model::<Invoice>(0, "invoice")
                .await
                .map(|invoice| document::issued_at(&invoice)),
        ),
        "money" => json(Ok(document(1).money(args.float(0, "amount")))),
        "amountInWords" => json(Ok(document(0).amount_in_words())),
        "groupedLines" => json(Ok(document(0).grouped_lines())),
        "netSubtotal" => json(Ok(document(0).net_subtotal())),
        "totalDiscount" => json(Ok(document(0).total_discount())),
        "discountDetails" => json(Ok(document(0).discount_details())),
        "hasVatBreakdown" => json(Ok(document(0).has_vat_breakdown())),
        "hasPendingTender" => json(Ok(document(0).has_pending_tender())),
        "hasChangeReturned" => json(Ok(document(0).has_change_returned())),
        "isFullyPaid" => json(Ok(document(0).is_fully_paid())),
        "printedBranches" => json(Ok(document(0).printed_branches())),
        "title" => json(Ok(document(0).title())),
        "barcodeSvg" => json(Ok(document(0).barcode_svg())),
        _ => None,
    }
}

async fn from_invoice(args: &Args) -> laravel::Result<InvoiceDocument> {
    let invoice = args.model::<Invoice>(0, "invoice").await?;
    let symbol = optional(args, 2, "currencySymbol").unwrap_or_else(|| "Rs.".into());

    document::from_invoice(&invoice, &business(args, 1), &symbol).await
}

pub async fn document_line(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let line = || -> InvoiceDocumentLine {
        let given = args.get(0, "line");
        let props = given.get("args").unwrap_or(given);

        serde_json::from_value(props.clone()).expect("an invoice line")
    };

    match method {
        "fromItem" => {
            let item = args.model::<InvoiceItem>(0, "item").await;
            json(match item {
                Ok(item) => line::from_item(&item).await,
                Err(error) => Err(error),
            })
        }
        "discountLabel" => json(Ok(line().discount_label())),
        "hasDiscount" => json(Ok(line().has_discount())),
        "quantityLabel" => json(Ok(line().quantity_label())),
        "traceLines" => json(Ok(line().trace_lines())),
        _ => None,
    }
}

pub async fn sample(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "build" => {
            let symbol = optional(args, 1, "currencySymbol").unwrap_or_else(|| "Rs.".into());
            json(Ok(sample_invoice::build(&business(args, 0), &symbol)))
        }
        _ => None,
    }
}

pub async fn receipt(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "letterhead" => json(
            provisional_receipt::letterhead(args.to(0, "branchId"))
                .await
                .map(|head| value!(head)),
        ),
        "css" => json(Ok(provisional_receipt::css())),
        _ => None,
    }
}
