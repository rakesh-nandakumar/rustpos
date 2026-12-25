//! The expenses and other income that the businesses recorded.

use std::collections::{BTreeMap, HashMap};

use laravel::numeric::Decimal;
use laravel::stream::TryStreamExt;
use laravel::time::civil::Date;

use super::{ANY_BRANCH, Period};
use crate::models::finance::{Expense, ExpenseCategory, OtherIncome, OtherIncomeCategory};
use crate::support::php;
use crate::tenancy::Scoped;

const PAGE: u64 = 200;

/// The expenses and other income that a business recorded, in cents.
#[derive(Default)]
pub(super) struct Entries {
    pub(super) income: i64,
    pub(super) expenses: i64,
    pub(super) expense_count: i64,
    /// Whether an entry had no valid classification, and so was left out.
    pub(super) estimated: bool,
    /// Income and expenses of each day.
    pub(super) daily: BTreeMap<Date, (i64, i64)>,
}

impl Entries {
    pub(super) async fn of(ids: &[u64], period: Period) -> laravel::Result<HashMap<u64, Self>> {
        let mut entries: HashMap<u64, Self> = HashMap::new();

        let mut pages = Expense::scoped_without(ANY_BRANCH)
            .await?
            .filter(Expense::tenant_id.is_in(ids.iter().copied()))
            .filter(Expense::expense_date.ge(period.from))
            .filter(Expense::expense_date.lt(period.until))
            .filter(Expense::is_template.eq(false))
            .with(Expense::category)
            .chunk_by_id(PAGE);
        while let Some(page) = pages.try_next().await? {
            for entry in &page {
                let classification = entry.category.as_ref().map(|category| category.classification.as_str());
                let of_tenant = entries.entry(entry.tenant_id).or_default();
                if !is_listed(ExpenseCategory::CLASSIFICATIONS, classification) {
                    of_tenant.estimated = true;
                    continue;
                }
                let amount = cents(&entry.amount);
                of_tenant.expenses += amount;
                of_tenant.daily.entry(entry.expense_date).or_default().1 += amount;
                of_tenant.expense_count += 1;
            }
        }

        let mut pages = OtherIncome::scoped_without(ANY_BRANCH)
            .await?
            .filter(OtherIncome::tenant_id.is_in(ids.iter().copied()))
            .filter(OtherIncome::income_date.ge(period.from))
            .filter(OtherIncome::income_date.lt(period.until))
            .with(OtherIncome::category)
            .chunk_by_id(PAGE);
        while let Some(page) = pages.try_next().await? {
            for entry in &page {
                let classification = entry.category.as_ref().map(|category| category.classification.as_str());
                let of_tenant = entries.entry(entry.tenant_id).or_default();
                if !is_listed(OtherIncomeCategory::CLASSIFICATIONS, classification) {
                    of_tenant.estimated = true;
                    continue;
                }
                let amount = cents(&entry.amount);
                of_tenant.income += amount;
                of_tenant.daily.entry(entry.income_date).or_default().0 += amount;
            }
        }

        Ok(entries)
    }

    pub(super) fn sum(entries: &HashMap<u64, Self>) -> Self {
        entries.values().fold(Self::default(), |mut sum, entry| {
            sum.income += entry.income;
            sum.expenses += entry.expenses;
            sum.expense_count += entry.expense_count;
            sum.estimated |= entry.estimated;

            sum
        })
    }
}

fn is_listed(classifications: &[(&str, &str)], value: Option<&str>) -> bool {
    classifications.iter().any(|(known, _)| Some(*known) == value)
}

fn cents(amount: &Decimal) -> i64 {
    php::round(php::float(amount.clone()) * 100.0, 0) as i64
}
