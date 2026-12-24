//! `App\Services\SupplierInvoiceService`: a supplier's invoice that comes without a GRN. It adds to
//! what we owe them.

use laravel::db::col;
use laravel::model::create;
use serde_json::{Value, json};

use crate::form_rules::{Rules, form_date};
use crate::models::purchasing::{Supplier, SupplierInvoice};
use crate::stock_columns::price;
use crate::support::{mixed, php, shared};
use crate::tenancy::context;
use crate::{audit_log, supplier_service};

const MAX_TOTAL: f64 = 999_999_999_999.99;

/// Records an invoice from its form: `invoice_date`, `invoice_number` and `total_value`.
pub async fn record(supplier: &Supplier, data: &Value) -> laravel::Result<SupplierInvoice> {
    // PHP reads a form without any field as an empty list.
    let mut data = Value::from(data.as_object().cloned().unwrap_or_default());
    let number = php::trim(&mixed::text(&data["invoice_number"])).to_owned();
    data["invoice_number"] = number.clone().into();

    let mut rules = Rules::new(&data);
    rules.field("invoice_date").required().date().until_today();
    rules.field("invoice_number").required().text().max(200.0);
    // Laravel only looks a value up that passes the other rules.
    if !rules.has("invoice_number") && is_taken(supplier, &number).await? {
        rules.add("invoice_number", "The invoice number has already been taken.");
    }
    rules
        .field("total_value")
        .required()
        .numeric()
        .above_zero()
        .max(MAX_TOTAL)
        .decimals(2);
    rules.finish()?;
    let date = data["invoice_date"]
        .as_str()
        .and_then(form_date)
        .expect("the rules accept only a date");

    shared::transaction(async |_| {
        let invoice = create!(SupplierInvoice {
            supplier_id: supplier.id,
            invoice_date: date,
            invoice_number: number.clone(),
            total_value: price(mixed::float(&data["total_value"]))?,
            created_by: context::current().user_id(),
        })
        .await?;

        let total = php::float(invoice.total_value.clone());
        let note = format!("Supplier invoice {number}, dated {date}");
        supplier_service::debit(supplier, total, &invoice, Some(&note)).await?;

        audit_log::record(
            "supplier.invoice_recorded",
            &invoice,
            json!({
                "supplier_id": supplier.id,
                "invoice_number": number,
                "invoice_date": date.to_string(),
                "total_value": php::number_format_with(total, 2, ".", ""),
            }),
        )
        .await?;

        Ok(invoice)
    })
    .await
}

async fn is_taken(supplier: &Supplier, number: &str) -> laravel::Result<bool> {
    shared::table("supplier_invoices")
        .filter(col("invoice_number").eq(number))
        .filter(col("supplier_id").eq(supplier.id))
        .exists()
        .await
}
