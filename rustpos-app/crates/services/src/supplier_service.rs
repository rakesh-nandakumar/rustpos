//! `App\Services\SupplierService`: the only code that changes `suppliers.outstanding_balance`.
//!
//! [`debit`] raises what we owe the supplier (goods received on credit), and [`credit`] lowers it (a
//! payment to them). Each writes a ledger entry with the new balance.

use laravel::db::Value as DbValue;
use laravel::model::{Model, create, update};
use laravel::str;
use serde_json::json;

use crate::audit_log;
use crate::models::lookups::{LedgerEntryType, Status};
use crate::models::purchasing::{Supplier, SupplierLedger};
use crate::support::reference::Reference;
use crate::support::{clock, exceptions, php, shared};
use crate::tenancy::{Scoped, context};

/// The row that a ledger entry is about, and its number. Pass `&grn`, `Some(&grn)` or
/// [`SupplierReference::NONE`].
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct SupplierReference {
    row: Reference,
    number: Option<String>,
}

impl SupplierReference {
    pub const NONE: Self = Self {
        row: Reference::NONE,
        number: None,
    };

    /// The columns that hold a document's number, in PHP's order.
    const NUMBERS: [&'static str; 4] = ["grn_number", "po_number", "return_grn_number", "invoice_number"];
}

impl<M: Scoped + Model<Key = u64>> From<&M> for SupplierReference {
    fn from(model: &M) -> Self {
        let number = Self::NUMBERS.iter().find_map(|number| {
            let field = M::META.columns.iter().find(|field| field.name == *number)?;

            match (field.value)(model) {
                DbValue::Text(text) => text.map(|text| text.to_string()),
                _ => None,
            }
        });

        Self {
            row: model.into(),
            number,
        }
    }
}

impl<M: Scoped + Model<Key = u64>> From<Option<&M>> for SupplierReference {
    fn from(model: Option<&M>) -> Self {
        model.map_or(Self::NONE, Self::from)
    }
}

pub async fn debit(
    supplier: &Supplier,
    amount: f64,
    reference: impl Into<SupplierReference>,
    note: Option<&str>,
) -> laravel::Result<SupplierLedger> {
    let reference = reference.into();
    if amount <= 0.0 {
        return Err(exceptions::runtime("Debit amount must be positive."));
    }

    shared::transaction(async |_| {
        let mut row = locked(supplier).await?;
        let balance = php::float(row.outstanding_balance.clone()) + amount;
        set_balance(&mut row, balance).await?;

        write_ledger(Entry {
            supplier_id: supplier.id,
            kind: LedgerEntryType::DEBIT,
            amount,
            reference: reference.row,
            reference_number: reference.number,
            balance_after: balance,
            note: note.map(str::to_owned),
        })
        .await
    })
    .await
}

pub async fn credit(
    supplier: &Supplier,
    amount: f64,
    reference: impl Into<SupplierReference>,
    note: Option<&str>,
) -> laravel::Result<SupplierLedger> {
    let reference = reference.into();
    if amount <= 0.0 {
        return Err(exceptions::runtime("Credit amount must be positive."));
    }

    shared::transaction(async |_| {
        let mut row = locked(supplier).await?;
        let balance = php::float(row.outstanding_balance.clone()) - amount;
        set_balance(&mut row, balance).await?;

        // PHP leaves the document's number out of a credit.
        write_ledger(Entry {
            supplier_id: supplier.id,
            kind: LedgerEntryType::CREDIT,
            amount,
            reference: reference.row,
            reference_number: None,
            balance_after: balance,
            note: note.map(str::to_owned),
        })
        .await
    })
    .await
}

/// Lowers what we owe for a stated reason (`shortage`, `return`, `damage` or `other`), without
/// changing a GRN.
pub async fn reduce_owing(
    supplier: &Supplier,
    amount: f64,
    reason: &str,
    other_reason: Option<&str>,
) -> laravel::Result<SupplierLedger> {
    if !amount.is_finite() || amount <= 0.0 || (amount - php::round(amount, 2)).abs() > 0.00001 {
        return Err(exceptions::invalid(
            "amount",
            "Enter an amount greater than zero with no more than two decimal places.",
        ));
    }
    let reason = match reason {
        "shortage" => "Shortage",
        "return" => "Return",
        "damage" => "Damage",
        "other" => php::trim(other_reason.unwrap_or_default()),
        _ => {
            return Err(exceptions::invalid(
                "reason",
                "Choose a reason for the supplier adjustment.",
            ));
        }
    };
    if reason.is_empty() {
        return Err(exceptions::invalid("other_reason", "Specify the adjustment reason."));
    }

    let ledger = shared::transaction(async |_| {
        let mut row = lock(supplier).await?.ok_or_else(|| {
            exceptions::exception(
                "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
                "No query results for model [App\\Models\\Purchasing\\Supplier].",
            )
        })?;
        let owed = php::float(row.outstanding_balance.clone());
        if owed <= 0.0 || amount > owed + 0.001 {
            return Err(exceptions::invalid(
                "amount",
                format!(
                    "The adjustment cannot exceed the amount currently owed to this supplier (Rs. {}).",
                    php::number_format(owed.max(0.0), 2)
                ),
            ));
        }
        let balance = php::round(owed - amount, 2);
        set_balance(&mut row, balance).await?;

        write_ledger(Entry {
            supplier_id: row.id,
            kind: LedgerEntryType::CREDIT,
            amount,
            reference: Reference::NONE,
            reference_number: Some("SUPPLIER-ADJ".to_owned()),
            balance_after: balance,
            note: Some(format!("Supplier adjustment — {reason}")),
        })
        .await
    })
    .await?;

    let balance_after = php::float(ledger.balance_after.clone());
    audit_log::record_with(
        "supplier.balance_adjusted",
        supplier,
        json!({
            "amount": amount,
            "reason": reason,
            "balance_after": php::number_format_with(balance_after, 2, ".", ""),
        }),
        None,
        Some(&format!(
            "Reduced the amount owed to {} by Rs. {} ({reason}).",
            supplier.name,
            php::number_format(amount, 2)
        )),
    )
    .await?;

    Ok(ledger)
}

/// Sets the balance that a supplier starts with. With a `credit` they owe us, so it's below zero.
/// `$type` is a `debit` in PHP unless it's given.
pub async fn set_opening_balance(supplier: &Supplier, amount: f64, balance_type: &str) -> laravel::Result<()> {
    let is_credit = balance_type == "credit";
    let balance = if is_credit { -amount } else { amount };

    shared::transaction(async |_| {
        let mut row = locked(supplier).await?;
        set_balance(&mut row, balance).await?;
        if amount > 0.0 {
            write_ledger(Entry {
                supplier_id: supplier.id,
                kind: if is_credit {
                    LedgerEntryType::CREDIT
                } else {
                    LedgerEntryType::DEBIT
                },
                amount,
                reference: Reference::NONE,
                reference_number: Some("OPENING".to_owned()),
                balance_after: balance,
                note: Some(format!(
                    "Opening balance ({})",
                    if is_credit { "credit" } else { "debit" }
                )),
            })
            .await?;
        }

        Ok(())
    })
    .await
}

/// Whether buying for this much more would pass the supplier's credit limit. No limit is 0.
pub fn is_over_limit(supplier: &Supplier, additional_amount: f64) -> bool {
    let limit = php::float(supplier.credit_limit.clone());

    limit > 0.0 && php::float(supplier.outstanding_balance.clone()) + additional_amount > limit
}

pub async fn blacklist(supplier: &mut Supplier, reason: &str) -> laravel::Result<()> {
    let status_id = status(Status::SUPPLIER_BLACKLISTED).await?;
    update!(supplier {
        is_blacklisted: true,
        blacklisted_reason: Some(reason.to_owned()),
        blacklisted_at: Some(clock::now()),
        blacklisted_by: context::current().user_id(),
        status_id,
    })
    .await?;

    audit_log::record("supplier.blacklisted", &*supplier, json!({ "reason": reason })).await?;

    Ok(())
}

pub async fn unblacklist(supplier: &mut Supplier) -> laravel::Result<()> {
    let status_id = status(Status::SUPPLIER_ACTIVE).await?;
    update!(supplier {
        is_blacklisted: false,
        blacklisted_reason: None,
        blacklisted_at: None,
        blacklisted_by: None,
        status_id,
    })
    .await?;

    audit_log::record("supplier.unblacklisted", &*supplier, json!([])).await?;

    Ok(())
}

async fn status(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_SUPPLIER, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no supplier status \"{code}\".")))
}

async fn lock(supplier: &Supplier) -> laravel::Result<Option<Supplier>> {
    Supplier::scoped()
        .await?
        .filter(Supplier::id.eq(supplier.id))
        .lock_for_update()
        .first()
        .await
}

/// The supplier's row, locked. PHP fails like this for one that is deleted or another tenant's.
async fn locked(supplier: &Supplier) -> laravel::Result<Supplier> {
    lock(supplier).await?.ok_or_else(|| {
        exceptions::exception(
            "ErrorException",
            "Attempt to read property \"outstanding_balance\" on null",
        )
    })
}

async fn set_balance(row: &mut Supplier, balance: f64) -> laravel::Result<()> {
    update!(row {
        outstanding_balance: php::decimal(balance)?,
    })
    .await?;

    Ok(())
}

struct Entry {
    supplier_id: u64,
    kind: &'static str,
    amount: f64,
    reference: Reference,
    reference_number: Option<String>,
    balance_after: f64,
    note: Option<String>,
}

async fn write_ledger(entry: Entry) -> laravel::Result<SupplierLedger> {
    let ledger_entry_type_id = LedgerEntryType::id_of(entry.kind)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no ledger entry type \"{}\".", entry.kind)))?;

    create!(SupplierLedger {
        uuid: str::ulid().to_string(),
        supplier_id: entry.supplier_id,
        ledger_entry_type_id,
        amount: php::decimal(entry.amount)?,
        reference_type: entry.reference.class.map(str::to_owned),
        reference_id: entry.reference.id,
        reference_number: entry.reference_number,
        balance_after: php::decimal(entry.balance_after)?,
        note: entry.note,
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await
}
