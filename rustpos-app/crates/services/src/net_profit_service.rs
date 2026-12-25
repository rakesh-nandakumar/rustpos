//! `App\Services\NetProfitService`: the gross profit of a month or a year with the other income added
//! and the recorded expenses taken off.

use std::collections::BTreeMap;

use data::models::finance::{Expense, ExpenseCategory, OtherIncome, OtherIncomeCategory};
use data::support::{clock, php};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use indexmap::IndexMap;
use laravel::db::{Builder, col};
use laravel::numeric::Decimal;
use laravel::stream::TryStreamExt;
use laravel::time::ToSpan;
use laravel::time::civil::Date;
use laravel::time::tz::TimeZone;
use serde::Serialize;
use serde_json::{Value, json};

use crate::gross_profit_service::{self, Breakdown, ProductProfit};
use crate::reports::report_month_range;

const PAGE: u64 = 200;

#[derive(Clone, Debug, Default, Serialize)]
pub struct NetProfitReport {
    pub totals: NetTotals,
    /// By month: `2026-06`.
    pub monthly: BTreeMap<String, MonthProfit>,
    /// What each expense category came to, by its id.
    pub categories: IndexMap<u64, CategoryTotal>,
    pub rows: Vec<Row>,
    pub breakdown: Breakdown,
    pub products: IndexMap<String, ProductProfit>,
    pub warnings: Vec<&'static str>,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct Profits {
    pub other_operating_income: f64,
    pub non_operating_income: f64,
    pub operating_expenses: f64,
    pub non_operating_expenses: f64,
    pub finance_costs: f64,
    pub income_tax: f64,
    pub net_sales: f64,
    pub cogs: f64,
    pub gross_profit: f64,
    pub other_income: f64,
    pub operating_profit: f64,
    pub profit_before_tax: f64,
    pub net_profit: f64,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct MonthProfit {
    #[serde(flatten)]
    pub profits: Profits,
    pub estimated: bool,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct NetTotals {
    #[serde(flatten)]
    pub profits: Profits,
    pub verified_cogs: f64,
    pub assumed_cogs: f64,
    pub total_income: f64,
    pub total_expenses: f64,
    pub estimated: bool,
    pub net_margin: Option<f64>,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct CategoryTotal {
    pub name: String,
    pub classification: String,
    pub cents: i64,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct Row {
    pub line: String,
    pub amount: f64,
    pub status: &'static str,
}

/// The net profit of a period: `period` is the data of the report's month filter.
pub async fn report(period: &Value, branch_id: Option<u64>) -> laravel::Result<NetProfitReport> {
    let is_allowed = match context::current().user() {
        Some(user) => user.has_permission_to("reports_net_profit.access").await?,
        None => false,
    };
    laravel::abort_unless(is_allowed, 403)?;

    let (from, to) = report_month_range::bounds(period)?;
    // The totals come from the whole period. Adding up rounded months would move a year by cents.
    let dates = json!({ "range": "custom", "from": from.to_string(), "to": to.to_string() });
    let gross = gross_profit_service::report_for_net_profit(&dates, branch_id).await?;

    let mut totals = NetTotals {
        profits: Profits {
            net_sales: php::round(gross.totals.net_sales, 2),
            cogs: php::round(gross.totals.cogs, 2),
            gross_profit: php::round(gross.totals.gross_profit, 2),
            ..Profits::default()
        },
        verified_cogs: gross.totals.verified_cogs,
        assumed_cogs: gross.totals.assumed_cogs,
        ..NetTotals::default()
    };
    let mut gross_by_month = BTreeMap::<&str, f64>::new();
    for (day, profit) in &gross.daily {
        *gross_by_month.entry(&day[..7]).or_default() += profit;
    }
    let mut sales_by_month = BTreeMap::<&str, (f64, f64)>::new();
    for (day, metrics) in &gross.daily_metrics {
        let (net_sales, cogs) = sales_by_month.entry(&day[..7]).or_default();
        *net_sales += metrics.net_sales;
        *cogs += metrics.cogs;
    }

    let mut entries = Entries::default();
    let mut monthly = BTreeMap::new();
    let mut is_estimated = gross.totals.estimated;
    let mut month = from;
    while month <= to {
        let key = month.strftime("%Y-%m").to_string();
        let (net_sales, cogs) = sales_by_month.get(key.as_str()).copied().unwrap_or_default();
        let mut profits = Profits {
            gross_profit: php::round(gross_by_month.get(key.as_str()).copied().unwrap_or(0.0), 2),
            net_sales: php::round(net_sales, 2),
            cogs: php::round(cogs, 2),
            ..Profits::default()
        };
        let is_unclassified = entries.add_month(&mut profits, month, branch_id).await?;
        profits.settle();

        let estimated = gross.totals.estimated || is_unclassified;
        is_estimated |= estimated;
        totals.profits.add_entries(&profits);
        monthly.insert(key, MonthProfit { profits, estimated });
        month = month.checked_add(1.month())?;
    }

    totals.profits.settle();
    let of = totals.profits;
    totals.total_income = php::round(of.net_sales + of.other_income, 2);
    totals.total_expenses = php::round(
        of.cogs + of.operating_expenses + of.non_operating_expenses + of.finance_costs + of.income_tax,
        2,
    );
    totals.estimated = is_estimated;
    totals.net_margin = (of.net_sales.abs() > 0.000001).then(|| php::round(of.net_profit / of.net_sales * 100.0, 2));

    let mut warnings = Vec::new();
    if entries.has_unclassified {
        warnings.push("Some recorded entries have no valid classification and are excluded. Review their categories.");
    }
    if is_estimated {
        warnings.push("Estimated / Provisional. Missing costs or classifications prevent a verified Net Profit.");
    }
    if entries.expense_count == 0 {
        warnings.push(
            "No expense entries are recorded for this period. Unrecorded expenses are excluded from these results.",
        );
    }
    if has_due_templates(to, branch_id).await? {
        warnings.push(
            "Recurring expense entries are due. Generate due entries from Expenses to include them in this report.",
        );
    }

    Ok(NetProfitReport {
        rows: rows(&totals, &entries.categories),
        totals,
        monthly,
        categories: entries.categories,
        breakdown: gross.breakdown,
        products: gross.products,
        warnings,
    })
}

impl Profits {
    /// Works out the results from the parts.
    fn settle(&mut self) {
        self.other_income = php::round(self.other_operating_income + self.non_operating_income, 2);
        self.operating_profit = php::round(
            self.gross_profit + self.other_operating_income - self.operating_expenses,
            2,
        );
        self.profit_before_tax = php::round(
            self.operating_profit + self.non_operating_income - self.non_operating_expenses - self.finance_costs,
            2,
        );
        self.net_profit = php::round(self.profit_before_tax - self.income_tax, 2);
    }

    /// Adds a month's recorded income and expenses.
    fn add_entries(&mut self, month: &Self) {
        for (total, amount) in [
            (&mut self.other_operating_income, month.other_operating_income),
            (&mut self.non_operating_income, month.non_operating_income),
            (&mut self.operating_expenses, month.operating_expenses),
            (&mut self.non_operating_expenses, month.non_operating_expenses),
            (&mut self.finance_costs, month.finance_costs),
            (&mut self.income_tax, month.income_tax),
        ] {
            *total = php::round(*total + amount, 2);
        }
    }
}

/// What the recorded entries come to over the months.
#[derive(Default)]
struct Entries {
    categories: IndexMap<u64, CategoryTotal>,
    expense_count: u64,
    has_unclassified: bool,
}

impl Entries {
    /// Adds a month's entries to `profits`, and returns whether one had no valid classification.
    async fn add_month(&mut self, profits: &mut Profits, month: Date, branch_id: Option<u64>) -> laravel::Result<bool> {
        let days = (month, month.last_of_month());
        let mut is_unclassified = false;

        let mut pages = entries_of::<Expense>(branch_id)
            .await?
            .filter(Expense::expense_date.between(days.0, days.1))
            .filter(Expense::is_template.eq(false))
            .with(Expense::category)
            .chunk_by_id(PAGE);
        while let Some(page) = pages.try_next().await? {
            for entry in &page {
                let category = entry
                    .category
                    .as_ref()
                    .filter(|category| is_listed(ExpenseCategory::CLASSIFICATIONS, &category.classification));
                let Some(category) = category else {
                    is_unclassified = true;
                    continue;
                };
                let amount = cents(&entry.amount);
                self.expense_count += 1;
                self.categories
                    .entry(entry.category_id)
                    .or_insert_with(|| CategoryTotal {
                        name: category.name.clone(),
                        classification: category.classification.clone(),
                        cents: 0,
                    })
                    .cents += amount;
                add_cents(
                    match category.classification.as_str() {
                        "operating" => &mut profits.operating_expenses,
                        "non_operating" => &mut profits.non_operating_expenses,
                        "finance" => &mut profits.finance_costs,
                        _ => &mut profits.income_tax,
                    },
                    amount,
                );
            }
        }

        let mut pages = entries_of::<OtherIncome>(branch_id)
            .await?
            .filter(OtherIncome::income_date.between(days.0, days.1))
            .with(OtherIncome::category)
            .chunk_by_id(PAGE);
        while let Some(page) = pages.try_next().await? {
            for entry in &page {
                let classification = entry
                    .category
                    .as_ref()
                    .map(|category| category.classification.as_str())
                    .filter(|value| is_listed(OtherIncomeCategory::CLASSIFICATIONS, value));
                let total = match classification {
                    Some("operating") => &mut profits.other_operating_income,
                    Some(_) => &mut profits.non_operating_income,
                    None => {
                        is_unclassified = true;
                        continue;
                    }
                };
                add_cents(total, cents(&entry.amount));
            }
        }
        self.has_unclassified |= is_unclassified;

        Ok(is_unclassified)
    }
}

fn is_listed(classifications: &[(&str, &str)], value: &str) -> bool {
    classifications.iter().any(|(known, _)| *known == value)
}

fn cents(amount: &Decimal) -> i64 {
    php::round(php::float(amount.clone()) * 100.0, 0) as i64
}

/// Adds in whole cents, so that no fraction builds up.
fn add_cents(total: &mut f64, cents: i64) {
    *total = (php::round(*total * 100.0, 0) + cents as f64) / 100.0;
}

/// The entries of every branch that the user may see, or of one.
async fn entries_of<M: Scoped>(branch_id: Option<u64>) -> laravel::Result<Builder<M>> {
    let mut query = M::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?;
    if let Some(ids) = context::current().accessible_branch_ids().await? {
        query = query.filter(col("branch_id").is_in(ids));
    }
    if let Some(branch_id) = branch_id {
        query = query.filter(col("branch_id").eq(branch_id));
    }

    Ok(query)
}

/// Whether a template has expenses to write by the end of the period, or by today if that's sooner.
async fn has_due_templates(to: Date, branch_id: Option<u64>) -> laravel::Result<bool> {
    let timezone = TimeZone::get(&context::current().timezone().await?)?;
    let through = to.min(clock::now_in(&timezone).date());

    entries_of::<Expense>(branch_id)
        .await?
        .filter(Expense::is_template.eq(true))
        .filter(Expense::is_active.eq(true))
        .filter(Expense::next_occurrence_date.le(through))
        .exists()
        .await
}

fn rows(totals: &NetTotals, categories: &IndexMap<u64, CategoryTotal>) -> Vec<Row> {
    let of = &totals.profits;
    let status = if totals.estimated {
        "Estimated / Provisional"
    } else {
        "Verified"
    };
    let row = |line: &str, amount: f64| Row {
        line: line.to_owned(),
        amount,
        status,
    };

    let mut rows = vec![
        row("Gross Profit", of.gross_profit),
        row("Other Operating Income", of.other_operating_income),
    ];
    rows.extend(
        categories
            .values()
            .filter(|category| category.classification == "operating")
            .map(|category| {
                row(
                    &format!("Operating expense — {}", category.name),
                    -category.cents as f64 / 100.0,
                )
            }),
    );
    rows.extend([
        row("Operating Expenses", -of.operating_expenses),
        row("Operating Profit", of.operating_profit),
        row("Non-operating Income", of.non_operating_income),
        row("Non-operating Expenses", -of.non_operating_expenses),
        row("Finance Costs", -of.finance_costs),
        row("Profit Before Tax", of.profit_before_tax),
        row("Income Tax", -of.income_tax),
        row("Net Profit", of.net_profit),
    ]);

    rows
}
