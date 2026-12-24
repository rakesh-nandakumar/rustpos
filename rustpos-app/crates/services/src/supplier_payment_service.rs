//! `App\Services\SupplierPaymentService`: payments to suppliers. A paid one lowers what we owe the
//! supplier; none of them moves cash of a till.
//!
//! `data` is what the form sent. A field that wasn't sent keeps its value.

use std::collections::BTreeMap;

use laravel::db;
use laravel::model::{Fill, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime};
use serde_json::{Map, Value, json};

use crate::form_rules::{Rules, form_date, sent};
use crate::models::Branch;
use crate::models::inventory::Grn;
use crate::models::lookups::PaymentMethod;
use crate::models::purchasing::{Supplier, SupplierPayment};
use crate::stock_columns::price;
use crate::storage::tenant_storage::{self, NewFile};
use crate::support::json::{PhpJson, truthy, values};
use crate::support::{clock, digest, exceptions, lazy, mixed, php, shared};
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::tenancy::{Scoped, context};
use crate::{audit_log, document_number_service, supplier_service};

const MAX_AMOUNT: f64 = 9_999_999_999.99;
const MAX_FILE_KILOBYTES: usize = 10_240;

/// The fields that belong to a cheque alone.
const CHEQUE_FIELDS: [&str; 4] = ["cheque_number", "cheque_bank", "cheque_branch", "cheque_date"];

const FIELDS: [&str; 20] = [
    "supplier_id",
    "branch_id",
    "grn_id",
    "payment_method_id",
    "amount",
    "payment_date",
    "status",
    "settled_date",
    "reference",
    "invoice_reference",
    "payee",
    "bank_name",
    "bank_account",
    "cheque_number",
    "cheque_bank",
    "cheque_branch",
    "cheque_date",
    "status_reason",
    "notes",
    "custom_fields",
];

/// A file from the form.
#[derive(Clone, Debug)]
pub struct Upload {
    pub bytes: Vec<u8>,
    /// By what's in it, not by its name.
    pub mime: Option<String>,
}

/// The files of a payment's form.
#[derive(Clone, Debug, Default)]
pub struct Uploads {
    /// The evidence: PHP's `attachment_upload`.
    pub attachment: Option<Upload>,
    /// The files of the method's own fields, by their key: PHP's `custom_uploads`.
    pub custom: BTreeMap<String, Upload>,
}

/// The columns that a form writes.
#[derive(Clone, Debug, Fill)]
#[fills(SupplierPayment)]
struct Columns {
    supplier_id: u64,
    branch_id: u64,
    grn_id: Option<u64>,
    payment_method_id: u64,
    payment_number: String,
    amount: Decimal,
    payment_date: Date,
    status: String,
    settled_date: Option<Date>,
    reference: Option<String>,
    invoice_reference: Option<String>,
    payee: Option<String>,
    bank_name: Option<String>,
    bank_account: Option<String>,
    cheque_number: Option<String>,
    cheque_bank: Option<String>,
    cheque_branch: Option<String>,
    cheque_date: Option<Date>,
    active_cheque_key: Option<String>,
    status_reason: Option<String>,
    notes: Option<String>,
    custom_fields: Option<PhpJson>,
    attachment_path: Option<String>,
}

/// Saves a payment from its form, or a new one when `payment` is `None`.
pub async fn save(
    payment: Option<&SupplierPayment>,
    data: &Value,
    uploads: &Uploads,
) -> laravel::Result<SupplierPayment> {
    authorize(payment, if payment.is_some() { "edit" } else { "create" }).await?;

    persist(payment, data, uploads, None).await
}

/// Records a payment that was made when a GRN was confirmed. It takes the right to confirm GRNs, not
/// the right to record payments.
pub async fn create_from_grn(grn: &Grn, data: &Value) -> laravel::Result<SupplierPayment> {
    let is_allowed = may("isms_grn.access").await? && may("isms_grn.confirm").await?;
    laravel::abort_unless(is_allowed, 403)?;
    let is_match = grn.is_confirmed()
        && grn.supplier_id.is_some()
        && Some(grn.tenant_id) == context::current().tenant_id()
        && mixed::id(&data["supplier_id"]) == grn.supplier_id
        && mixed::id(&data["branch_id"]) == grn.branch_id;
    if !is_match {
        return Err(exceptions::invalid(
            "supplier_id",
            "The GRN payment does not match its confirmed supplier and branch.",
        ));
    }
    assert_branch(grn.branch_id.unwrap_or_default()).await?;

    persist(None, data, &Uploads::default(), Some(grn)).await
}

async fn persist(
    payment: Option<&SupplierPayment>,
    data: &Value,
    uploads: &Uploads,
    source_grn: Option<&Grn>,
) -> laravel::Result<SupplierPayment> {
    let saved = shared::transaction(async |_| {
        let payment = match payment {
            Some(payment) => {
                let locked = locked(payment.id).await?;
                authorize(Some(&locked), "edit").await?;

                Some(locked)
            }
            None => None,
        };

        write(payment, data, uploads, source_grn).await
    })
    .await;

    // Two payments that are saved at the same moment can both pass the check for the same cheque.
    match saved {
        Err(error) if db::is_unique_violation(&error) && format!("{error:?}").contains("active_cheque_key") => Err(
            exceptions::invalid("cheque_number", "This cheque is already registered."),
        ),
        saved => saved,
    }
}

async fn write(
    payment: Option<SupplierPayment>,
    data: &Value,
    uploads: &Uploads,
    source_grn: Option<&Grn>,
) -> laravel::Result<SupplierPayment> {
    let before = payment.as_ref().map(attributes_of);
    // PHP reads a form without any field as an empty list.
    let mut data = Value::from(data.as_object().cloned().unwrap_or_default());
    let grn_id = source_grn
        .map(|grn| grn.id)
        .or(payment.as_ref().and_then(|payment| payment.grn_id));
    data["grn_id"] = grn_id.into();
    check(&data)?;

    let mut fields = sent(&data, &FIELDS);
    assert_branch(id(&fields, "branch_id")).await?;
    let supplier = supplier_of(&fields, payment.as_ref()).await?;
    let method = method_of(&fields, payment.as_ref()).await?;
    if method.requires_reference && is_blank(&fields, "reference") {
        return Err(exceptions::invalid(
            "reference",
            "A transaction reference is required for this payment method.",
        ));
    }
    settle_fields(&mut fields, &method, &supplier)?;
    if let (None, Some(before)) = (source_grn, &before)
        && !before["grn_id"].is_null()
    {
        assert_allocation_unchanged(before, &fields)?;
    }
    if let Some(key) = fields["active_cheque_key"].as_str() {
        assert_cheque_unknown(key, payment.as_ref()).await?;
    }

    let custom = custom_fields(&method, payment.as_ref(), &data, uploads).await?;
    fields.insert("custom_fields".to_owned(), custom);
    match upload(
        &data["attachment_upload"],
        uploads.attachment.as_ref(),
        "attachment_upload",
    )
    .await?
    {
        Some(path) => {
            fields.insert("attachment_path".to_owned(), path.into());
        }
        None if truthy(&data["remove_attachment"]) => {
            fields.insert("attachment_path".to_owned(), Value::Null);
        }
        None => {}
    }
    if payment.is_none() {
        let number = document_number_service::next("supplier_payment").await?;
        fields.insert("payment_number".to_owned(), number.into());
    }

    let columns = columns(&fields, payment.as_ref())?;
    let saved = match payment {
        Some(mut payment) => {
            update!(payment { ..columns }).await?;

            payment
        }
        None => create!(SupplierPayment { ..columns }).await?,
    };
    let verb = if before.is_some() { "Updated" } else { "Recorded" };
    let action = if before.is_some() {
        "supplier_payment.updated"
    } else {
        "supplier_payment.created"
    };
    audit_log::record_with(
        action,
        &saved,
        json!({ "before": before, "after": attributes_after(before.as_ref(), &fields, &saved) }),
        None,
        Some(&format!("{verb} supplier payment {}.", saved.payment_number)),
    )
    .await?;
    post_to_ledger(before.as_ref(), &saved, &supplier).await?;

    SupplierPayment::scoped().await?.find_or_fail(saved.id).await
}

fn check(data: &Value) -> laravel::Result<()> {
    let statuses: Vec<&str> = SupplierPayment::STATUSES.iter().map(|(status, _)| *status).collect();
    let mut rules = Rules::new(data);
    rules.field("supplier_id").required().integer();
    rules.field("branch_id").required().integer();
    rules.field("grn_id").nullable().integer();
    rules.field("payment_method_id").required().integer();
    rules
        .field("amount")
        .required()
        .numeric()
        .above_zero()
        .max(MAX_AMOUNT)
        .decimals(2);
    rules.field("payment_date").required().date().until_today();
    rules.field("status").required().one_of(&statuses);
    rules
        .field("settled_date")
        .nullable()
        .required_if("status", &["paid"])
        .date()
        .since("payment_date")
        .until_today();
    for (field, max) in [
        ("reference", 200.0),
        ("invoice_reference", 200.0),
        ("payee", 150.0),
        ("bank_name", 100.0),
        ("bank_account", 100.0),
        ("cheque_number", 50.0),
        ("cheque_bank", 100.0),
        ("cheque_branch", 100.0),
    ] {
        rules.field(field).nullable().text().max(max);
    }
    rules.field("cheque_date").nullable().date();
    rules
        .field("status_reason")
        .nullable()
        .required_if("status", &["bounced", "cancelled"])
        .text()
        .max(2000.0);
    rules.field("notes").nullable().text().max(5000.0);
    rules.field("custom_fields").nullable().array();

    rules.finish()
}

/// A deleted supplier can only keep the payments it has.
async fn supplier_of(fields: &Map<String, Value>, payment: Option<&SupplierPayment>) -> laravel::Result<Supplier> {
    let supplier: Option<Supplier> = lazy::one_with_trashed(None, id(fields, "supplier_id")).await?;

    supplier
        .filter(|supplier| {
            supplier.deleted_at.is_none() || payment.is_some_and(|payment| payment.supplier_id == supplier.id)
        })
        .ok_or_else(|| exceptions::invalid("supplier_id", "Choose a supplier from this workspace."))
}

/// A method that was switched off can only keep the payments it has.
async fn method_of(fields: &Map<String, Value>, payment: Option<&SupplierPayment>) -> laravel::Result<PaymentMethod> {
    let method: Option<PaymentMethod> = lazy::one(None, id(fields, "payment_method_id")).await?;

    method
        .filter(|method| {
            let is_kept = payment.is_some_and(|payment| payment.payment_method_id == method.id);

            !PaymentMethod::SYSTEM.contains(&method.code.as_str()) && (method.is_active || is_kept)
        })
        .ok_or_else(|| {
            exceptions::invalid(
                "payment_method_id",
                "Choose an enabled payment method from this workspace.",
            )
        })
}

/// Clears the fields that the method or the status doesn't have, and gives a cheque its key.
fn settle_fields(fields: &mut Map<String, Value>, method: &PaymentMethod, supplier: &Supplier) -> laravel::Result<()> {
    let mut cheque_key = Value::Null;
    if method.code == PaymentMethod::CHEQUE || method.requires_cheque_fields {
        if is_blank(fields, "cheque_date") {
            let paid_on = fields["payment_date"].as_str().and_then(form_date);
            let matures_on = supplier.cheque_maturity_date_for(paid_on);
            fields.insert("cheque_date".to_owned(), json!(matures_on.map(|date| date.to_string())));
        }
        let cheque = Value::from(fields.clone());
        let mut rules = Rules::new(&cheque);
        for field in ["cheque_number", "cheque_bank", "cheque_date"] {
            rules.field(field).required();
        }
        rules.field("settled_date").nullable().since("cheque_date");
        rules.finish()?;

        let parts = ["cheque_bank", "bank_account", "cheque_number"]
            .map(|field| php::trim(&mixed::text(&cheque[field])).to_lowercase());
        cheque_key = digest::sha256(&parts.join("|")).into();
    } else {
        if fields["status"] == "bounced" {
            return Err(exceptions::invalid("status", "Only a cheque can be marked as bounced."));
        }
        for field in CHEQUE_FIELDS {
            fields.insert(field.to_owned(), Value::Null);
        }
    }

    fields.insert("active_cheque_key".to_owned(), cheque_key);
    if fields["status"] != "paid" {
        fields.insert("settled_date".to_owned(), Value::Null);
    }
    if fields["status"] != "bounced" && fields["status"] != "cancelled" {
        fields.insert("status_reason".to_owned(), Value::Null);
    }

    Ok(())
}

/// A payment that a confirmed GRN made keeps what it was allocated to.
///
/// PHP compares the stored dates, written with their time, with the dates of the form. They never
/// match, so it refuses every change of such a payment.
fn assert_allocation_unchanged(before: &Map<String, Value>, fields: &Map<String, Value>) -> laravel::Result<()> {
    for field in [
        "supplier_id",
        "branch_id",
        "payment_method_id",
        "amount",
        "payment_date",
        "reference",
        "invoice_reference",
        "cheque_number",
        "cheque_bank",
        "cheque_branch",
        "cheque_date",
    ] {
        let (old, new) = (&before[field], fields.get(field).unwrap_or(&Value::Null));
        let is_unchanged = if field == "amount" {
            cents(mixed::float(old)) == cents(mixed::float(new))
        } else {
            mixed::text(old) == mixed::text(new)
        };
        if !is_unchanged {
            return Err(exceptions::invalid(
                field,
                "The payment allocation is linked to a confirmed GRN and cannot be changed.",
            ));
        }
    }

    Ok(())
}

/// The same cheque can't be registered twice, not even for another supplier or branch.
async fn assert_cheque_unknown(key: &str, payment: Option<&SupplierPayment>) -> laravel::Result<()> {
    let mut payments = SupplierPayment::everywhere()
        .await?
        .filter(SupplierPayment::active_cheque_key.eq(key));
    if let Some(payment) = payment {
        payments = payments.filter(SupplierPayment::id.ne(payment.id));
    }
    if payments.exists().await? {
        return Err(exceptions::invalid(
            "cheque_number",
            "This bank, paying account and cheque number are already registered.",
        ));
    }

    Ok(())
}

/// The fields that the workspace added to the method, checked one by one.
async fn custom_fields(
    method: &PaymentMethod,
    payment: Option<&SupplierPayment>,
    data: &Value,
    uploads: &Uploads,
) -> laravel::Result<Value> {
    let is_custom = !PaymentMethod::BUILT_IN.contains(&method.code.as_str());
    let definitions = method.fields.as_ref().filter(|_| is_custom);
    let mut result = Map::new();
    for field in definitions.and_then(|fields| values(&fields.0)).unwrap_or_default() {
        let key = mixed::text(&field["key"]);
        let kind = field["type"].as_str().unwrap_or("text");
        let value = if kind == "file" {
            let path = format!("custom_uploads.{key}");
            let stored = upload(&data["custom_uploads"][&key], uploads.custom.get(&key), &path).await?;
            let old = payment
                .filter(|payment| payment.payment_method_id == method.id)
                .and_then(|payment| payment.custom_fields.as_ref()?.0.get(&key).cloned());

            stored.map(Value::from).or(old).unwrap_or_default()
        } else {
            data["custom_fields"][&key].clone()
        };

        let path = format!("custom_fields.{key}");
        let checked = json!({ "custom_fields": { key.clone(): value.clone() } });
        let options: Vec<String> = values(&field["options"])
            .unwrap_or_default()
            .into_iter()
            .map(mixed::text)
            .collect();
        let options: Vec<&str> = options.iter().map(String::as_str).collect();
        let mut rules = Rules::new(&checked);
        let rule = rules.field(&path).label(&mixed::text(&field["label"])).nullable();
        let rule = match kind {
            "number" => rule.numeric(),
            "dropdown" => rule.text().one_of(&options),
            "file" => rule.text(),
            _ => rule.text().max(2000.0),
        };
        if truthy(&field["required"]) {
            rule.required();
        }
        rules.finish()?;
        result.insert(key, value);
    }

    Ok(result.into())
}

/// Stores a file of the form and returns its path. `sent` is what the form's data has in its place,
/// which can't be a file.
async fn upload(sent: &Value, upload: Option<&Upload>, field: &str) -> laravel::Result<Option<String>> {
    let sent = values(sent).map_or(sent, |files| files.first().copied().unwrap_or(&Value::Null));
    let Some(upload) = upload else {
        return if sent.is_null() || sent == false || sent == "" {
            Ok(None)
        } else {
            Err(exceptions::invalid(field, "The upload field must be a file."))
        };
    };
    let mime = upload.mime.as_deref();
    if !matches!(
        mime,
        Some("application/pdf" | "image/jpeg" | "image/png" | "image/webp")
    ) {
        return Err(exceptions::invalid(
            field,
            "The upload field must be a file of type: pdf, jpg, jpeg, png, webp.",
        ));
    }
    if upload.bytes.len() > MAX_FILE_KILOBYTES * 1024 {
        return Err(exceptions::invalid(
            field,
            format!("The upload field must not be greater than {MAX_FILE_KILOBYTES} kilobytes."),
        ));
    }

    let file = NewFile {
        bytes: &upload.bytes,
        mime,
    };
    match tenant_storage::put_file("supplier-payments", file).await {
        Ok(path) => Ok(Some(path)),
        Err(error) => {
            laravel::report(error);

            Err(exceptions::invalid(
                field,
                "Payment evidence could not be stored. Check the file storage configuration and available capacity.",
            ))
        }
    }
}

/// The row to write: what the form sent, and the payment's own values for the rest.
fn columns(fields: &Map<String, Value>, payment: Option<&SupplierPayment>) -> laravel::Result<Columns> {
    let text = |field: &str, old: fn(&SupplierPayment) -> &Option<String>| match fields.get(field) {
        Some(value) => (!value.is_null()).then(|| mixed::text(value)),
        None => payment.and_then(|payment| old(payment).clone()),
    };
    let date = |field: &str, old: fn(&SupplierPayment) -> Option<Date>| match fields.get(field) {
        Some(value) => value.as_str().and_then(form_date),
        None => payment.and_then(old),
    };
    let payment_number = match payment {
        Some(payment) => payment.payment_number.clone(),
        None => mixed::text(&fields["payment_number"]),
    };

    Ok(Columns {
        supplier_id: id(fields, "supplier_id"),
        branch_id: id(fields, "branch_id"),
        grn_id: mixed::id(&fields["grn_id"]),
        payment_method_id: id(fields, "payment_method_id"),
        payment_number,
        amount: price(mixed::float(&fields["amount"]))?,
        payment_date: fields["payment_date"]
            .as_str()
            .and_then(form_date)
            .expect("the rules accept only a date"),
        status: mixed::text(&fields["status"]),
        settled_date: date("settled_date", |payment| payment.settled_date),
        reference: text("reference", |payment| &payment.reference),
        invoice_reference: text("invoice_reference", |payment| &payment.invoice_reference),
        payee: text("payee", |payment| &payment.payee),
        bank_name: text("bank_name", |payment| &payment.bank_name),
        bank_account: text("bank_account", |payment| &payment.bank_account),
        cheque_number: text("cheque_number", |payment| &payment.cheque_number),
        cheque_bank: text("cheque_bank", |payment| &payment.cheque_bank),
        cheque_branch: text("cheque_branch", |payment| &payment.cheque_branch),
        cheque_date: date("cheque_date", |payment| payment.cheque_date),
        active_cheque_key: text("active_cheque_key", |payment| &payment.active_cheque_key),
        status_reason: text("status_reason", |payment| &payment.status_reason),
        notes: text("notes", |payment| &payment.notes),
        custom_fields: Some(PhpJson(fields["custom_fields"].clone())),
        attachment_path: text("attachment_path", |payment| &payment.attachment_path),
    })
}

/// Takes the old amount back when a paid payment changed, and credits the new one.
async fn post_to_ledger(
    before: Option<&Map<String, Value>>,
    payment: &SupplierPayment,
    supplier: &Supplier,
) -> laravel::Result<()> {
    let old = |field: &str| before.map_or(&Value::Null, |before| &before[field]);
    let old_supplier_id = mixed::id(old("supplier_id")).unwrap_or_default();
    let old_cents = cents(mixed::float(old("amount")));
    let amount = php::float(payment.amount.clone());
    let was_paid = old("status") == "paid";
    let is_paid = payment.status == "paid";
    let has_changed = old_supplier_id != payment.supplier_id || old_cents != cents(amount);
    let number = &payment.payment_number;

    if was_paid && (!is_paid || has_changed) {
        let old_supplier = Supplier::with_trashed().await?.find_or_fail(old_supplier_id).await?;
        let note = format!("Reversal of payment {number}.");
        supplier_service::debit(&old_supplier, old_cents as f64 / 100.0, payment, Some(&note)).await?;
    }
    if is_paid && (!was_paid || has_changed) {
        let reference = payment
            .reference
            .as_deref()
            .filter(|reference| !php::empty(Some(reference)))
            .map(|reference| format!(" ({reference})"))
            .unwrap_or_default();
        let note = format!("Payment: {number}{reference}");
        supplier_service::credit(supplier, amount, payment, Some(&note)).await?;
    }

    Ok(())
}

/// Deletes a payment. If it was paid, the supplier is owed its amount again, and the cheque's number
/// can be used again.
pub async fn delete(payment: &SupplierPayment) -> laravel::Result<()> {
    authorize(Some(payment), "delete").await?;

    shared::transaction(async |_| {
        let mut payment = locked(payment.id).await?;
        authorize(Some(&payment), "delete").await?;
        let before = attributes_of(&payment);
        let number = payment.payment_number.clone();
        if payment.status == "paid" {
            let supplier = Supplier::with_trashed()
                .await?
                .find_or_fail(payment.supplier_id)
                .await?;
            let note = format!("Reversal of deleted payment {number}.");
            supplier_service::debit(&supplier, php::float(payment.amount.clone()), &payment, Some(&note)).await?;
        }
        update!(payment {
            active_cheque_key: None
        })
        .await?;
        payment.trash().await?;

        audit_log::record_with(
            "supplier_payment.deleted",
            &payment,
            json!({ "before": before }),
            None,
            Some(&format!("Deleted supplier payment {number}.")),
        )
        .await?;

        Ok(())
    })
    .await
}

/// `$payment->attributesToArray()` of a stored payment.
fn attributes_of(payment: &SupplierPayment) -> Map<String, Value> {
    let day = |date: Option<Date>| date.map(|date| iso(date.at(0, 0, 0, 0)));
    let attributes = json!({
        "id": payment.id,
        "tenant_id": payment.tenant_id,
        "branch_id": payment.branch_id,
        "supplier_id": payment.supplier_id,
        "grn_id": payment.grn_id,
        "payment_method_id": payment.payment_method_id,
        "payment_number": payment.payment_number,
        "amount": php::number_format_with(php::float(payment.amount.clone()), 2, ".", ""),
        "payment_date": day(Some(payment.payment_date)),
        "status": payment.status,
        "settled_date": day(payment.settled_date),
        "reference": payment.reference,
        "invoice_reference": payment.invoice_reference,
        "payee": payment.payee,
        "bank_name": payment.bank_name,
        "bank_account": payment.bank_account,
        "cheque_number": payment.cheque_number,
        "cheque_bank": payment.cheque_bank,
        "cheque_branch": payment.cheque_branch,
        "cheque_date": day(payment.cheque_date),
        "active_cheque_key": payment.active_cheque_key,
        "status_reason": payment.status_reason,
        "notes": payment.notes,
        "custom_fields": payment.custom_fields,
        "attachment_path": payment.attachment_path,
        "created_by": payment.created_by,
        "updated_by": payment.updated_by,
        "deleted_by": payment.deleted_by,
        "created_at": payment.created_at.map(iso),
        "updated_at": payment.updated_at.map(iso),
        "deleted_at": payment.deleted_at.map(iso),
    });

    match attributes {
        Value::Object(attributes) => attributes,
        _ => unreachable!("the attributes are an object"),
    }
}

/// The attributes right after a save. PHP holds the values as the form sent them, and a new payment
/// only has the ones that were set.
fn attributes_after(
    before: Option<&Map<String, Value>>,
    fields: &Map<String, Value>,
    saved: &SupplierPayment,
) -> Map<String, Value> {
    const CAST: [&str; 5] = ["amount", "payment_date", "settled_date", "cheque_date", "custom_fields"];
    const STAMPS: [&str; 6] = [
        "id",
        "tenant_id",
        "created_by",
        "updated_by",
        "created_at",
        "updated_at",
    ];

    let stored = attributes_of(saved);
    let mut after = before.cloned().unwrap_or_default();
    for (field, value) in fields {
        let value = if CAST.contains(&field.as_str()) {
            &stored[field]
        } else {
            value
        };
        after.insert(field.clone(), value.clone());
    }
    for field in STAMPS {
        after.insert(field.to_owned(), stored[field].clone());
    }

    after
}

/// A time as Laravel serializes it: `2026-06-15T10:00:00.000000Z`.
fn iso(at: DateTime) -> String {
    clock::instant(at).strftime("%Y-%m-%dT%H:%M:%S.%6fZ").to_string()
}

async fn locked(payment_id: u64) -> laravel::Result<SupplierPayment> {
    SupplierPayment::scoped()
        .await?
        .lock_for_update()
        .find_or_fail(payment_id)
        .await
}

fn id(fields: &Map<String, Value>, field: &str) -> u64 {
    fields.get(field).and_then(mixed::id).unwrap_or_default()
}

fn is_blank(fields: &Map<String, Value>, field: &str) -> bool {
    fields.get(field).is_none_or(mixed::blank)
}

fn cents(amount: f64) -> i64 {
    php::round(amount * 100.0, 0) as i64
}

async fn may(permission: &str) -> laravel::Result<bool> {
    match context::current().user() {
        Some(user) => user.has_permission_to(permission).await,
        None => Ok(false),
    }
}

async fn authorize(payment: Option<&SupplierPayment>, action: &str) -> laravel::Result<()> {
    let module = SupplierPayment::MODULE;
    let is_allowed = may(&format!("{module}.access")).await? && may(&format!("{module}.{action}")).await?;
    laravel::abort_unless(is_allowed, 403)?;
    let Some(payment) = payment else {
        return Ok(());
    };

    let is_current = Some(payment.tenant_id) == context::current().tenant_id() && payment.deleted_at.is_none();
    laravel::abort_unless(is_current, 403)?;

    assert_branch(payment.branch_id).await
}

async fn assert_branch(branch_id: u64) -> laravel::Result<()> {
    let is_accessible = context::current().can_access_branch(branch_id).await?
        && Branch::scoped()
            .await?
            .filter(Branch::id.eq(branch_id))
            .exists()
            .await?;

    laravel::abort_unless(is_accessible, 403)
}
