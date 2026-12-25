//! `App\Services\ProfitEntryService`: saving and deleting expenses and other income.
//!
//! Also ports `App\Models\Finance\ProfitEntry`.

use data::models::Branch;
use data::models::finance::{Expense, OtherIncome};
use data::models::lookups::PaymentMethod;
use data::services::audit_log;
use data::services::storage::tenant_storage::{self, NewFile};
use data::support::json::{numeric, truthy};
use data::support::{exceptions, mixed, php, shared};
use data::tenancy::soft_deletes::SoftDeletes;
use data::tenancy::{Scoped, context};
use laravel::model::{Model, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::Date;
use serde_json::{Value, json};

use crate::form_rules::{Rules, form_date};
use crate::profit_category_service::ProfitCategory;
use crate::recurring_expense_service;
use crate::stock_columns::price;
use crate::supplier_payment_service::Upload;

const MAX_FILE_KILOBYTES: usize = 10_240;

/// The columns that the forms fill in.
#[derive(Clone, Debug)]
pub struct EntryFields {
    pub category_id: u64,
    pub branch_id: u64,
    pub amount: Decimal,
    pub date: Date,
    pub description: Option<String>,
    pub reference: Option<String>,
    pub payment_status: String,
    pub payment_method_id: Option<u64>,
    pub attachment_path: Option<String>,
    /// Of an expense only.
    pub template: Template,
}

#[derive(Clone, Debug, Default)]
pub struct Template {
    pub is_template: bool,
    /// `None` leaves it to the database.
    pub is_active: Option<bool>,
    pub recurrence: Option<String>,
    pub next_occurrence_date: Option<Date>,
}

/// PHP's abstract `App\Models\Finance\ProfitEntry`.
pub trait ProfitEntry: Scoped + SoftDeletes + Model<Key = u64> {
    type Category: ProfitCategory;

    const MODULE: &'static str;
    const DATE_COLUMN: &'static str;
    const PAYMENT_STATUSES: &'static [(&'static str, &'static str)];
    /// The start of its audit log actions.
    const ACTION: &'static str;
    /// Whether it can be a template that repeats.
    const REPEATS: bool;

    fn id(&self) -> u64;
    fn tenant_id(&self) -> u64;
    fn fields(&self) -> EntryFields;
    fn insert(fields: EntryFields) -> impl Future<Output = laravel::Result<Self>> + Send;
    fn store(&mut self, fields: EntryFields) -> impl Future<Output = laravel::Result<()>> + Send;
    /// Writes the expenses that are due, when this is a template.
    fn generate_due(&self) -> impl Future<Output = laravel::Result<()>> + Send;
}

impl ProfitEntry for Expense {
    type Category = data::models::finance::ExpenseCategory;

    const MODULE: &'static str = Self::MODULE;
    const DATE_COLUMN: &'static str = Self::DATE_COLUMN;
    const PAYMENT_STATUSES: &'static [(&'static str, &'static str)] = Self::PAYMENT_STATUSES;
    const ACTION: &'static str = "expense";
    const REPEATS: bool = true;

    fn id(&self) -> u64 {
        self.id
    }

    fn tenant_id(&self) -> u64 {
        self.tenant_id
    }

    fn fields(&self) -> EntryFields {
        EntryFields {
            category_id: self.category_id,
            branch_id: self.branch_id,
            amount: self.amount.clone(),
            date: self.expense_date,
            description: self.description.clone(),
            reference: self.reference.clone(),
            payment_status: self.payment_status.clone(),
            payment_method_id: self.payment_method_id,
            attachment_path: self.attachment_path.clone(),
            template: Template {
                is_template: self.is_template,
                is_active: Some(self.is_active),
                recurrence: self.recurrence.clone(),
                next_occurrence_date: self.next_occurrence_date,
            },
        }
    }

    async fn insert(fields: EntryFields) -> laravel::Result<Self> {
        create!(Expense {
            category_id: fields.category_id,
            branch_id: fields.branch_id,
            amount: fields.amount,
            expense_date: fields.date,
            description: fields.description,
            reference: fields.reference,
            payment_status: fields.payment_status,
            payment_method_id: fields.payment_method_id,
            attachment_path: fields.attachment_path,
            is_template: fields.template.is_template,
            is_active: fields.template.is_active.unwrap_or(true),
            recurrence: fields.template.recurrence,
            next_occurrence_date: fields.template.next_occurrence_date,
        })
        .await
    }

    async fn store(&mut self, fields: EntryFields) -> laravel::Result<()> {
        update!(self {
            category_id: fields.category_id,
            branch_id: fields.branch_id,
            amount: fields.amount,
            expense_date: fields.date,
            description: fields.description,
            reference: fields.reference,
            payment_status: fields.payment_status,
            payment_method_id: fields.payment_method_id,
            attachment_path: fields.attachment_path,
            is_template: fields.template.is_template,
            is_active: fields.template.is_active.unwrap_or(self.is_active),
            recurrence: fields.template.recurrence,
            next_occurrence_date: fields.template.next_occurrence_date,
        })
        .await?;

        Ok(())
    }

    async fn generate_due(&self) -> laravel::Result<()> {
        if self.is_template {
            recurring_expense_service::generate(self, None).await?;
        }

        Ok(())
    }
}

impl ProfitEntry for OtherIncome {
    type Category = data::models::finance::OtherIncomeCategory;

    const MODULE: &'static str = Self::MODULE;
    const DATE_COLUMN: &'static str = Self::DATE_COLUMN;
    const PAYMENT_STATUSES: &'static [(&'static str, &'static str)] = Self::PAYMENT_STATUSES;
    const ACTION: &'static str = "other_income";
    const REPEATS: bool = false;

    fn id(&self) -> u64 {
        self.id
    }

    fn tenant_id(&self) -> u64 {
        self.tenant_id
    }

    fn fields(&self) -> EntryFields {
        EntryFields {
            category_id: self.category_id,
            branch_id: self.branch_id,
            amount: self.amount.clone(),
            date: self.income_date,
            description: self.description.clone(),
            reference: self.reference.clone(),
            payment_status: self.payment_status.clone(),
            payment_method_id: self.payment_method_id,
            attachment_path: self.attachment_path.clone(),
            template: Template::default(),
        }
    }

    async fn insert(fields: EntryFields) -> laravel::Result<Self> {
        create!(OtherIncome {
            category_id: fields.category_id,
            branch_id: fields.branch_id,
            amount: fields.amount,
            income_date: fields.date,
            description: fields.description,
            reference: fields.reference,
            payment_status: fields.payment_status,
            payment_method_id: fields.payment_method_id,
            attachment_path: fields.attachment_path,
        })
        .await
    }

    async fn store(&mut self, fields: EntryFields) -> laravel::Result<()> {
        update!(self {
            category_id: fields.category_id,
            branch_id: fields.branch_id,
            amount: fields.amount,
            income_date: fields.date,
            description: fields.description,
            reference: fields.reference,
            payment_status: fields.payment_status,
            payment_method_id: fields.payment_method_id,
            attachment_path: fields.attachment_path,
        })
        .await?;

        Ok(())
    }

    async fn generate_due(&self) -> laravel::Result<()> {
        Ok(())
    }
}

/// Saves the form of an entry, a new one when `entry` is `None`. `attachment` is PHP's
/// `attachment_upload`.
pub async fn save<E: ProfitEntry>(entry: Option<&E>, data: &Value, attachment: Option<&Upload>) -> laravel::Result<E> {
    authorize(entry, if entry.is_some() { "edit" } else { "create" }).await?;
    let (data, is_template) = with_template(entry, data);
    validate::<E>(&data, is_template)?;

    let id = |field: &str| mixed::id(&data[field]).unwrap_or(0);
    assert_branch(id("branch_id")).await?;
    let old = entry.map(ProfitEntry::fields);
    let category = E::Category::scoped().await?.find(id("category_id")).await?;
    check_category(category.as_ref(), old.as_ref())?;
    if !mixed::blank(&data["payment_method_id"]) {
        check_payment_method(id("payment_method_id"), old.as_ref()).await?;
    }
    let attachment = match attachment {
        Some(attachment) => Some(Some(store_attachment(attachment).await?)),
        None if truthy(&data["remove_attachment"]) => Some(None),
        None => None,
    };

    shared::transaction(async |_| {
        let locked = match entry {
            Some(entry) => {
                let locked = E::scoped().await?.lock_for_update().find_or_fail(entry.id()).await?;
                authorize(Some(&locked), "edit").await?;

                Some(locked)
            }
            None => None,
        };
        let old = locked.as_ref().map(ProfitEntry::fields);
        // Deleting a category locks the same row, so check it again under the lock.
        let category = E::Category::scoped()
            .await?
            .lock_for_update()
            .find(id("category_id"))
            .await?;
        check_category(category.as_ref(), old.as_ref())?;

        let mut fields = filled(old.as_ref(), &data, E::DATE_COLUMN)?;
        if let Some(attachment) = attachment.clone() {
            fields.attachment_path = attachment;
        }
        let is_moved = old
            .as_ref()
            .is_none_or(|old| old.date != fields.date || old.template.recurrence != fields.template.recurrence);
        if fields.template.is_template && is_moved {
            let next = recurring_expense_service::first_pending(
                locked.as_ref().map(ProfitEntry::id),
                fields.date,
                fields.template.recurrence.as_deref(),
            );
            fields.template.next_occurrence_date = Some(next.await?);
        }

        let recorded = json!({ "amount": amount_text(&fields.amount), "date": fields.date.to_string() });
        let saved = match locked {
            Some(mut entry) => {
                entry.store(fields).await?;
                entry
            }
            None => E::insert(fields).await?,
        };
        audit_log::record(&format!("{}.saved", E::ACTION), &saved, recorded).await?;
        saved.generate_due().await?;

        E::unscoped().find_or_fail(saved.id()).await
    })
    .await
}

pub async fn delete<E: ProfitEntry>(entry: &mut E) -> laravel::Result<()> {
    authorize(Some(entry), "delete").await?;
    entry.trash().await?;
    audit_log::record(
        &format!("{}.deleted", E::ACTION),
        &*entry,
        json!({ "amount": amount_text(&entry.fields().amount) }),
    )
    .await?;

    Ok(())
}

/// PHP shows a `decimal:2` column with its two places.
fn amount_text(amount: &Decimal) -> String {
    amount.clone().with_scale(2).to_string()
}

/// The form's data with what decides whether an expense repeats. A saved expense can't turn into a
/// template, or back.
fn with_template<E: ProfitEntry>(entry: Option<&E>, data: &Value) -> (Value, bool) {
    let mut data = data.clone();
    if !E::REPEATS {
        return (data, false);
    }
    let is_template = entry.map_or(truthy(&data["is_template"]), |entry| {
        entry.fields().template.is_template
    });
    if let Value::Object(fields) = &mut data {
        fields.insert("is_template".to_owned(), json!(is_template));
        if !is_template {
            fields.insert("recurrence".to_owned(), Value::Null);
        }
    }

    (data, is_template)
}

fn validate<E: ProfitEntry>(data: &Value, is_template: bool) -> laravel::Result<()> {
    let statuses: Vec<_> = <E as ProfitEntry>::PAYMENT_STATUSES
        .iter()
        .map(|(value, _)| *value)
        .collect();
    let mut rules = Rules::new(data);
    rules.field("category_id").required().integer();
    rules.field("branch_id").required().integer();
    rules
        .field("amount")
        .required()
        .numeric()
        .above_zero()
        .max(9_999_999_999.99)
        .decimals(2);
    rules.field(E::DATE_COLUMN).required().date();
    rules.field("description").nullable().text().max(2000.0);
    rules.field("reference").nullable().text().max(100.0);
    rules.field("payment_status").required().one_of(&statuses);
    rules.field("payment_method_id").nullable().integer();
    if E::REPEATS {
        let recurrences: Vec<_> = Expense::RECURRENCES.iter().map(|(value, _)| *value).collect();
        rules.field("is_active").boolean();
        let recurrence = rules.field("recurrence");
        if is_template {
            recurrence.required().one_of(&recurrences);
        }
    }

    rules.finish()
}

fn check_category<C: ProfitCategory>(category: Option<&C>, old: Option<&EntryFields>) -> laravel::Result<()> {
    let is_allowed = category.is_some_and(|category| {
        category.fields().is_active == Some(true) || old.is_some_and(|old| old.category_id == category.id())
    });
    if is_allowed {
        return Ok(());
    }

    Err(exceptions::invalid(
        "category_id",
        "Choose an active category from this workspace.",
    ))
}

async fn check_payment_method(id: u64, old: Option<&EntryFields>) -> laravel::Result<()> {
    let method = PaymentMethod::scoped().await?.find(id).await?;
    let is_allowed = method.is_some_and(|method| {
        let is_offered = method.is_active && !PaymentMethod::SYSTEM.contains(&method.code.as_str());

        is_offered || old.is_some_and(|old| old.payment_method_id == Some(method.id))
    });
    if is_allowed {
        return Ok(());
    }

    Err(exceptions::invalid(
        "payment_method_id",
        "Choose an active payment method from this workspace.",
    ))
}

async fn store_attachment(attachment: &Upload) -> laravel::Result<String> {
    const FIELD: &str = "attachment_upload";
    let mime = attachment.mime.as_deref();
    let mut rules = laravel::validation::InvalidInput::new();
    if !matches!(
        mime,
        Some("application/pdf" | "image/jpeg" | "image/png" | "image/webp")
    ) {
        rules = rules.with(
            FIELD,
            "The attachment upload field must be a file of type: pdf, jpg, jpeg, png, webp.",
        );
    }
    if attachment.bytes.len() > MAX_FILE_KILOBYTES * 1024 {
        rules = rules.with(
            FIELD,
            format!("The attachment upload field must not be greater than {MAX_FILE_KILOBYTES} kilobytes."),
        );
    }
    if !rules.errors().is_empty() {
        return Err(rules.into());
    }

    let file = NewFile {
        bytes: &attachment.bytes,
        mime,
    };
    tenant_storage::put_file("profit-attachments", file)
        .await
        .map_err(|error| exceptions::invalid(FIELD, error.to_string()))
}

/// `$entry->fill($attributes)`: what the form sent, on top of the entry's own values.
fn filled(old: Option<&EntryFields>, data: &Value, date_column: &str) -> laravel::Result<EntryFields> {
    let text = |field: &str, old: Option<String>| match data.get(field) {
        Some(value) => (!value.is_null()).then(|| mixed::text(value)),
        None => old,
    };
    let date = data[date_column].as_str().and_then(form_date);

    Ok(EntryFields {
        category_id: mixed::id(&data["category_id"]).unwrap_or(0),
        branch_id: mixed::id(&data["branch_id"]).unwrap_or(0),
        amount: price(numeric(&data["amount"]).unwrap_or(0.0))?,
        date: date.ok_or_else(|| exceptions::invalid(date_column, "The date is missing."))?,
        description: text("description", old.and_then(|old| old.description.clone())),
        reference: text("reference", old.and_then(|old| old.reference.clone())),
        payment_status: mixed::text(&data["payment_status"]),
        payment_method_id: match data.get("payment_method_id") {
            Some(value) if value.is_string() && mixed::blank(value) => {
                // The rules let an empty text through, and MySQL refuses it for a number.
                return Err(exceptions::exception(
                    "Illuminate\\Database\\QueryException",
                    "Incorrect integer value: '' for column 'payment_method_id' at row 1",
                ));
            }
            Some(value) => mixed::id(value),
            None => old.and_then(|old| old.payment_method_id),
        },
        attachment_path: old.and_then(|old| old.attachment_path.clone()),
        template: Template {
            is_template: truthy(&data["is_template"]),
            is_active: match data.get("is_active") {
                Some(value) => Some(truthy(value)),
                None => old.and_then(|old| old.template.is_active),
            },
            recurrence: text("recurrence", old.and_then(|old| old.template.recurrence.clone()))
                .filter(|recurrence| php::filled(Some(recurrence))),
            next_occurrence_date: old.and_then(|old| old.template.next_occurrence_date),
        },
    })
}

async fn authorize<E: ProfitEntry>(entry: Option<&E>, action: &str) -> laravel::Result<()> {
    let module = <E as ProfitEntry>::MODULE;
    let is_allowed = match context::current().user() {
        Some(user) => {
            user.has_permission_to(&format!("{module}.access")).await?
                && user.has_permission_to(&format!("{module}.{action}")).await?
        }
        None => false,
    };
    laravel::abort_unless(is_allowed, 403)?;
    if let Some(entry) = entry {
        let is_own = context::current().tenant_id() == Some(entry.tenant_id());
        laravel::abort_unless(is_own, 403)?;
        assert_branch(entry.fields().branch_id).await?;
    }

    Ok(())
}

async fn assert_branch(branch_id: u64) -> laravel::Result<()> {
    let is_open = context::current().can_access_branch(branch_id).await?
        && Branch::scoped()
            .await?
            .filter(Branch::id.eq(branch_id))
            .exists()
            .await?;

    laravel::abort_unless(is_open, 403)
}
