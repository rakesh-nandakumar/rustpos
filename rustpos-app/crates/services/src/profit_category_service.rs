//! `App\Services\ProfitCategoryService`, with the rules of the `ProfitCategory` model: the
//! categories of expenses and of other income.
//!
//! PHP checks a category in the model's `saving` event. Only this service saves one, so the rules
//! are here.
//!
//! Also ports `App\Models\Finance\ProfitCategory`.

use data::models::finance::{Expense, ExpenseCategory, OtherIncome, OtherIncomeCategory};
use data::services::audit_log;
use data::support::{exceptions, mixed, php, shared, text};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::db::col;
use laravel::model::{Model, create, update};
use serde::Serialize;
use serde_json::{Map, Value, json};

use crate::form_rules::Rules;

/// The columns that a form fills in.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct CategoryFields {
    pub name: String,
    pub code: Option<String>,
    pub classification: String,
    /// `None` leaves it to the database.
    pub is_active: Option<bool>,
}

/// PHP's abstract `App\Models\Finance\ProfitCategory`.
pub trait ProfitCategory: Scoped + Model<Key = u64> {
    const MODULE: &'static str;
    const CLASSIFICATIONS: &'static [(&'static str, &'static str)];

    fn id(&self) -> u64;
    fn tenant_id(&self) -> u64;
    fn fields(&self) -> CategoryFields;
    fn insert(fields: CategoryFields) -> impl Future<Output = laravel::Result<Self>> + Send;
    fn store(&mut self, fields: CategoryFields) -> impl Future<Output = laravel::Result<()>> + Send;
    fn remove(self) -> impl Future<Output = laravel::Result<()>> + Send;

    /// Whether an entry uses it. Entries of other branches and deleted ones count too, since they
    /// keep their history.
    fn is_in_use(&self) -> impl Future<Output = laravel::Result<bool>> + Send;
}

macro_rules! profit_category {
    ($category:ident, $entry:ident) => {
        impl ProfitCategory for $category {
            const MODULE: &'static str = Self::MODULE;
            const CLASSIFICATIONS: &'static [(&'static str, &'static str)] = Self::CLASSIFICATIONS;

            fn id(&self) -> u64 {
                self.id
            }

            fn tenant_id(&self) -> u64 {
                self.tenant_id
            }

            fn fields(&self) -> CategoryFields {
                CategoryFields {
                    name: self.name.clone(),
                    code: self.code.clone(),
                    classification: self.classification.clone(),
                    is_active: Some(self.is_active),
                }
            }

            async fn insert(fields: CategoryFields) -> laravel::Result<Self> {
                let CategoryFields {
                    name,
                    code,
                    classification,
                    is_active,
                } = fields;

                match is_active {
                    Some(is_active) => {
                        create!($category {
                            name,
                            code,
                            classification,
                            is_active
                        })
                        .await
                    }
                    None => {
                        create!($category {
                            name,
                            code,
                            classification
                        })
                        .await
                    }
                }
            }

            async fn store(&mut self, fields: CategoryFields) -> laravel::Result<()> {
                let is_active = fields.is_active.unwrap_or(self.is_active);
                update!(self {
                    name: fields.name,
                    code: fields.code,
                    classification: fields.classification,
                    is_active,
                })
                .await?;

                Ok(())
            }

            async fn remove(self) -> laravel::Result<()> {
                self.delete().await?;

                Ok(())
            }

            async fn is_in_use(&self) -> laravel::Result<bool> {
                let history = Without {
                    branch: true,
                    soft_deletes: true,
                    ..Without::default()
                };

                $entry::scoped_without(history)
                    .await?
                    .filter($entry::category_id.eq(self.id))
                    .exists()
                    .await
            }
        }
    };
}

profit_category!(ExpenseCategory, Expense);
profit_category!(OtherIncomeCategory, OtherIncome);

/// Saves the form of a category, a new one when `category` is `None`.
pub async fn save<C: ProfitCategory>(category: Option<&C>, data: &Value) -> laravel::Result<C> {
    let action = if category.is_some() { "edit" } else { "create" };
    authorize(category, action).await?;

    shared::transaction(async |_| {
        let locked = match category {
            Some(category) => Some(lock::<C>(category.id()).await?),
            None => None,
        };
        if locked.is_some() {
            authorize(locked.as_ref(), "edit").await?;
        }

        let fields = validated(locked.as_ref(), data).await?;
        let recorded = json!(fields);
        let saved = match locked {
            Some(mut category) => {
                category.store(fields).await?;
                category
            }
            None => C::insert(fields).await?,
        };
        audit_log::record(&format!("{}.saved", C::META.table), &saved, recorded).await?;

        C::scoped().await?.find_or_fail(saved.id()).await
    })
    .await
}

pub async fn delete<C: ProfitCategory>(category: &C) -> laravel::Result<()> {
    authorize(Some(category), "delete").await?;

    shared::transaction(async |_| {
        let category = lock::<C>(category.id()).await?;
        authorize(Some(&category), "delete").await?;
        if category.is_in_use().await? {
            return Err(exceptions::invalid(
                "category",
                "This category is used by saved entries. Deactivate it instead.",
            ));
        }

        let CategoryFields {
            name,
            code,
            classification,
            ..
        } = category.fields();
        audit_log::record(
            &format!("{}.deleted", C::META.table),
            &category,
            json!({ "name": name, "code": code, "classification": classification }),
        )
        .await?;
        category.remove().await
    })
    .await
}

async fn lock<C: ProfitCategory>(id: u64) -> laravel::Result<C> {
    C::scoped().await?.lock_for_update().find_or_fail(id).await
}

/// The category's values with the form's on top, checked as the model's `saving` event does.
async fn validated<C: ProfitCategory>(category: Option<&C>, data: &Value) -> laravel::Result<CategoryFields> {
    let mut values: Map<String, Value> = match category.map(|category| json!(category.fields())) {
        Some(Value::Object(fields)) => fields,
        _ => Map::new(),
    };
    for field in ["name", "code", "classification", "is_active"] {
        if let Some(value) = data.get(field) {
            values.insert(field.to_owned(), value.clone());
        }
    }
    let trimmed = |field: &str| values.get(field).map(mixed::text).unwrap_or_default();
    let name = php::trim(&trimmed("name")).to_owned();
    let code = Some(php::trim(&trimmed("code")).to_owned()).filter(|code| !code.is_empty());
    values.insert("name".to_owned(), json!(name));
    values.insert("code".to_owned(), json!(code));

    let values = Value::Object(values);
    let classifications: Vec<_> = C::CLASSIFICATIONS.iter().map(|(value, _)| *value).collect();
    let mut rules = Rules::new(&values);
    rules.field("name").required().text().max(100.0);
    if !rules.has("name") && is_taken(category, "name", &name).await? {
        rules.add("name", "The name has already been taken.");
    }
    rules.field("code").nullable().text().max(30.0);
    if let Some(code) = &code
        && !rules.has("code")
        && is_taken(category, "code", code).await?
    {
        rules.add("code", "The code has already been taken.");
    }
    rules.field("classification").required().one_of(&classifications);
    rules.field("is_active").boolean();
    rules.finish()?;

    Ok(CategoryFields {
        name,
        code,
        classification: mixed::text(&values["classification"]),
        is_active: values
            .get("is_active")
            .map(|value| *value == true || mixed::text(value) == "1"),
    })
}

/// `Rule::unique`: whether another category of the business has this value.
async fn is_taken<C: ProfitCategory>(category: Option<&C>, column: &str, value: &str) -> laravel::Result<bool> {
    let table = C::META.table;
    let mut query = shared::table(table)
        .filter(text::eq(&format!("{table}.{column}"), value)?)
        .filter(match context::current().tenant_id() {
            Some(tenant_id) => col("tenant_id").eq(tenant_id),
            None => col("tenant_id").is_null(),
        });
    if let Some(category) = category {
        query = query.filter(col("id").ne(category.id()));
    }

    query.exists().await
}

async fn authorize<C: ProfitCategory>(category: Option<&C>, action: &str) -> laravel::Result<()> {
    laravel::abort_unless(may::<C>(action).await?, 403)?;
    let is_own = category.is_none_or(|category| context::current().tenant_id() == Some(category.tenant_id()));

    laravel::abort_unless(is_own, 403)
}

async fn may<C: ProfitCategory>(action: &str) -> laravel::Result<bool> {
    let Some(user) = context::current().user() else {
        return Ok(false);
    };
    let module = <C as ProfitCategory>::MODULE;

    Ok(user.has_permission_to(&format!("{module}.access")).await?
        && user.has_permission_to(&format!("{module}.{action}")).await?)
}
