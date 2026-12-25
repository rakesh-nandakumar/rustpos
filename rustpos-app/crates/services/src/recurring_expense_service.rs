//! `App\Services\RecurringExpenseService`: writes the expenses that a recurring template stands for.

use data::models::finance::Expense;
use data::support::{clock, exceptions, shared};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::model::{create, update};
use laravel::time::ToSpan;
use laravel::time::civil::Date;
use laravel::time::tz::TimeZone;

/// The first date after those that the template has made an expense for.
pub async fn first_pending_date(template: &Expense) -> laravel::Result<Date> {
    first_pending(Some(template.id), template.expense_date, template.recurrence.as_deref()).await
}

/// [`first_pending_date`] of a template that may not be saved yet: then `template_id` is `None`.
pub(crate) async fn first_pending(
    template_id: Option<u64>,
    starts: Date,
    recurrence: Option<&str>,
) -> laravel::Result<Date> {
    let mut date = starts;
    let last = match template_id {
        Some(id) => {
            Expense::scoped_without(ANY_BRANCH_WITH_DELETED)
                .await?
                .filter(Expense::template_id.eq(id))
                .max(Expense::occurrence_date)
                .await?
        }
        None => None,
    };
    if let Some(last) = last {
        while date <= last {
            date = next_date(starts, recurrence, date)?;
        }
    }

    Ok(date)
}

/// Writes every expense that is due by `through`, or by today where the business is, and returns
/// how many are new.
pub async fn generate(template: &Expense, through: Option<Date>) -> laravel::Result<i64> {
    shared::connection()?
        .transaction_with_attempts(3, async |_| generate_due(template.id, through).await)
        .await
}

const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};
const ANY_BRANCH_WITH_DELETED: Without = Without {
    soft_deletes: true,
    ..ANY_BRANCH
};

async fn generate_due(template_id: u64, through: Option<Date>) -> laravel::Result<i64> {
    let mut template = Expense::scoped_without(ANY_BRANCH)
        .await?
        .lock_for_update()
        .find_or_fail(template_id)
        .await?;
    if !template.is_template || !template.is_active {
        return Ok(0);
    }
    let through = match through {
        Some(through) => through,
        None => clock::now_in(&TimeZone::get(&context::current().timezone().await?)?).date(),
    };
    let mut date = match template.next_occurrence_date {
        Some(date) => date,
        None => first_pending_date(&template).await?,
    };

    let mut count = 0;
    while date <= through {
        // A deleted one stays deleted.
        let exists = Expense::scoped_without(ANY_BRANCH_WITH_DELETED)
            .await?
            .filter(Expense::template_id.eq(template.id))
            .filter(Expense::occurrence_date.eq(date))
            .exists()
            .await?;
        if !exists {
            create!(Expense {
                template_id: template.id,
                occurrence_date: date,
                branch_id: template.branch_id,
                category_id: template.category_id,
                expense_date: date,
                amount: template.amount.clone(),
                description: template.description.clone(),
                reference: template.reference.clone(),
                payment_status: template.payment_status.clone(),
                payment_method_id: template.payment_method_id,
                attachment_path: template.attachment_path.clone(),
                is_template: false,
            })
            .await?;
            count += 1;
        }
        date = next_date(template.expense_date, template.recurrence.as_deref(), date)?;
    }
    update!(template {
        next_occurrence_date: date
    })
    .await?;

    Ok(count)
}

/// Months and years count from the first date, so one that starts on the 31st returns to the 31st
/// after a shorter month.
fn next_date(starts: Date, recurrence: Option<&str>, date: Date) -> laravel::Result<Date> {
    let years = i64::from(date.year()) - i64::from(starts.year());

    Ok(match recurrence {
        Some("weekly") => date.checked_add(1.week())?,
        Some("yearly") => starts.checked_add((years + 1).years())?,
        Some("monthly") => {
            let months = years * 12 + i64::from(date.month()) - i64::from(starts.month());
            starts.checked_add((months + 1).months())?
        }
        other => {
            let shown = other.map_or("NULL".to_owned(), |other| format!("'{other}'"));

            return Err(exceptions::exception(
                "UnhandledMatchError",
                format!("Unhandled match case {shown}"),
            ));
        }
    })
}

#[cfg(test)]
mod tests {
    use laravel::time::civil::date;

    use super::next_date;

    #[test]
    fn a_month_too_short_for_the_day_does_not_move_later_ones() {
        let starts = date(2026, 1, 31);
        let february = next_date(starts, Some("monthly"), starts).unwrap();

        assert_eq!(february, date(2026, 2, 28));
        assert_eq!(next_date(starts, Some("monthly"), february).unwrap(), date(2026, 3, 31));
        assert_eq!(
            next_date(date(2024, 2, 29), Some("yearly"), date(2027, 2, 28)).unwrap(),
            date(2028, 2, 29)
        );
    }
}
