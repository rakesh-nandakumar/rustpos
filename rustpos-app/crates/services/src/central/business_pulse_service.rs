//! `App\Services\Central\BusinessPulseService`: how the businesses are doing, for the landlord's
//! dashboard. The figures cover complete days only, against the same number of days before them.

mod entries;
mod facts;
mod signals;
mod usage;

use std::collections::HashMap;

use laravel::cache;
use laravel::db::{Condition, col};
use laravel::time::ToSpan;
use laravel::time::civil::{Date, DateTime};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::gross_profit_service::{self, GrossProfitReport};
use crate::models::AuditLog;
use crate::models::central::Tenant;
use crate::support::{clock, digest, mixed, php};
use crate::tenancy::Scoped;
use crate::tenancy::context::{self, Principal};
use crate::tenancy::scope::Without;

use self::entries::Entries;
use self::facts::{Facts, weekly};
pub use self::usage::Person;

pub const PERIODS: &[(i64, &str)] = &[
    (7, "Last 7 complete days"),
    (28, "Last 28 complete days"),
    (84, "Last 84 complete days"),
];

const DEFAULT_CURRENCY: &str = "LKR";
const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};
/// What the landlord gets to hear about.
const NOTABLE: [&str; 9] = [
    "invoice.deleted",
    "invoice.payment_voided",
    "return.deleted",
    "credit_note.voided",
    "user.impersonated",
    "user.locked",
    "role.updated",
    "user.password_reset_by_admin",
    "damage.recorded",
];

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Pulse {
    pub currency: String,
    pub from: String,
    pub to: String,
    pub days: i64,
    pub generated_at: String,
    pub timezone: String,
    pub totals: Financials,
    pub previous: Financials,
    pub sales_change: Option<f64>,
    pub outstanding: f64,
    pub shortage: f64,
    pub invoice_count: i64,
    /// What deserves a look, the largest amount first.
    pub signals: Vec<Signal>,
    pub tenants: Vec<Business>,
    pub trend: Vec<Day>,
    /// The first day of each week of the period.
    pub weeks: Vec<String>,
    /// What customers owe, by the invoice's age: up to 7, 30 and 60 days, and older.
    pub aging: [f64; 4],
    pub events: Vec<Event>,
    pub people: Vec<Person>,
    pub costs_estimated: bool,
    /// How many businesses sold something and recorded no expense.
    pub missing_expenses: usize,
    /// The way from the sales to the net profit.
    pub bridge: Vec<Step>,
}

#[derive(Clone, Debug, Default, Deserialize, Serialize)]
pub struct Financials {
    pub net_sales: f64,
    pub cogs: f64,
    pub gross_profit: f64,
    pub income: f64,
    pub expenses: f64,
    pub net_profit: f64,
    pub margin: Option<f64>,
    pub expense_count: i64,
    pub estimated: bool,
}

/// One business's row.
#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Business {
    #[serde(flatten)]
    pub financials: Financials,
    pub id: u64,
    pub name: String,
    pub status: String,
    pub previous_sales: f64,
    /// In percent. `None` when nothing was sold before.
    pub change: Option<f64>,
    pub sales_delta: f64,
    pub invoices: i64,
    /// Paid back in cash.
    pub refunded: f64,
    pub refund_total: f64,
    pub returns: i64,
    pub returned_sales: f64,
    pub outstanding: f64,
    pub shortage: f64,
    /// The invoices of each week.
    pub weeks: Vec<i64>,
    pub users: i64,
    pub active_users: i64,
    pub events: i64,
    pub logins: i64,
    pub last_activity: Option<String>,
    pub storage_bytes: Option<u64>,
    pub storage_calculated_at: Option<String>,
}

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Signal {
    pub tenant_id: u64,
    pub tenant: String,
    pub kind: SignalKind,
    pub title: String,
    pub evidence: String,
    pub impact: f64,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SignalKind {
    Warning,
    Danger,
    Opportunity,
}

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Day {
    pub date: String,
    pub sales: f64,
    pub profit: f64,
    pub net_profit: f64,
    pub returns: f64,
}

/// A line of a business's audit log, without its description: that may name customers.
#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Event {
    pub tenant_id: u64,
    pub tenant: String,
    pub action: String,
    pub at: String,
}

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct Step {
    pub label: String,
    pub amount: f64,
    pub total: bool,
}

/// What the dashboard's filters select, once checked.
#[derive(Clone, Debug, Serialize)]
pub struct Selection {
    pub days: i64,
    pub currency: String,
    pub tenant_id: Option<u64>,
    pub ids: Vec<u64>,
    #[serde(serialize_with = "midnight_text")]
    pub from: Date,
    #[serde(serialize_with = "midnight_text")]
    pub until: Date,
}

pub fn authorize() -> laravel::Result<()> {
    let current = context::current();
    let is_admin = matches!(current.principal(), Some(Principal::Central(admin)) if admin.is_active);

    laravel::abort_unless(is_admin && current.is_central() && current.tenant_id().is_none(), 403)
}

/// The currencies that the businesses work in.
pub async fn currencies() -> laravel::Result<Vec<String>> {
    authorize()?;
    let tenants: Vec<Tenant> = Tenant::scoped().await?.with(Tenant::settings_row).get().await?;
    let mut currencies: Vec<String> = tenants.iter().map(currency_of).collect();
    currencies.sort();
    currencies.dedup();

    Ok(currencies)
}

/// The names of the businesses that work in this currency.
pub async fn tenant_options(currency: &str) -> laravel::Result<Vec<(u64, String)>> {
    authorize()?;

    Ok(tenants_in(currency, None)
        .await?
        .into_iter()
        .map(|tenant| (tenant.id, tenant.name))
        .collect())
}

/// Checks the dashboard's filters, which come from the browser.
pub async fn scope(filters: &Value) -> laravel::Result<Selection> {
    authorize()?;
    let days = match &filters["days"] {
        Value::Null => 28,
        days => php::int(&mixed::text(days)),
    };
    let currency = match &filters["currency"] {
        Value::Null => DEFAULT_CURRENCY.to_owned(),
        currency => mixed::text(currency),
    };
    check(days, &currency)?;
    let tenant_id = if mixed::blank(&filters["tenant_id"]) {
        None
    } else {
        let text = mixed::text(&filters["tenant_id"]);
        let id = text.parse::<u64>().ok().filter(|id| *id > 0 && !text.starts_with('+'));
        laravel::abort_unless(id.is_some(), 422)?;

        id
    };

    let mut ids: Vec<u64> = tenants_in(&currency, None)
        .await?
        .iter()
        .map(|tenant| tenant.id)
        .collect();
    ids.sort_unstable();
    if let Some(tenant_id) = tenant_id {
        laravel::abort_unless(ids.contains(&tenant_id), 404)?;
        ids = vec![tenant_id];
    }
    let until = clock::today();

    Ok(Selection {
        from: until.checked_sub(days.days())?,
        until,
        days,
        currency,
        tenant_id,
        ids,
    })
}

pub async fn dashboard_report(filters: &Value, refresh: bool) -> laravel::Result<Pulse> {
    let selection = scope(filters).await?;

    report(selection.days, &selection.currency, refresh, selection.tenant_id).await
}

/// The report over the last `days` complete days, kept for five minutes. `refresh` makes it anew.
pub async fn report(days: i64, currency: &str, refresh: bool, tenant_id: Option<u64>) -> laravel::Result<Pulse> {
    authorize()?;
    check(days, currency)?;
    let tenants = tenants_in(currency, tenant_id).await?;
    let until = clock::today();

    // The businesses are part of the key, so one that was deleted since or changed its currency isn't
    // shown from an earlier result.
    let members: Vec<_> = tenants
        .iter()
        .map(|tenant| {
            let settings = tenant.settings_row.as_ref().and_then(|settings| settings.updated_at);

            (tenant.id, tenant.updated_at, settings)
        })
        .collect();
    let fingerprint = digest::sha256(&serde_json::to_string(&members)?);
    let key = format!("central-business-pulse:v2:{currency}:{days}:{until}:{fingerprint}");
    if refresh {
        cache::forget(&key).await?;
    }

    cache::remember(&key, 5.minutes(), async || {
        Box::pin(compute(&tenants, currency, days, until)).await
    })
    .await
}

fn check(days: i64, currency: &str) -> laravel::Result<()> {
    let is_period = PERIODS.iter().any(|(period, _)| *period == days);
    let is_currency = currency.len() == 3 && currency.bytes().all(|letter| letter.is_ascii_uppercase());

    laravel::abort_unless(is_period && is_currency, 422)
}

async fn tenants_in(currency: &str, tenant_id: Option<u64>) -> laravel::Result<Vec<Tenant>> {
    let mut tenants = Tenant::scoped().await?;
    if let Some(id) = tenant_id {
        tenants = tenants.filter(Tenant::id.eq(id));
    }
    let mut tenants: Vec<Tenant> = tenants.with(Tenant::settings_row).order_by(Tenant::name).get().await?;
    tenants.retain(|tenant| currency_of(tenant) == currency);

    Ok(tenants)
}

fn currency_of(tenant: &Tenant) -> String {
    let currency = tenant
        .settings_row
        .as_ref()
        .and_then(|settings| settings.locale_currency.as_deref())
        .filter(|currency| !php::empty(Some(currency)))
        .unwrap_or(DEFAULT_CURRENCY);

    php::trim(currency).to_uppercase()
}

/// Whole days: from the first one's midnight up to, but without, `until`'s.
#[derive(Clone, Copy)]
struct Period {
    from: Date,
    until: Date,
}

impl Period {
    fn holds(self, column: &'static str) -> Condition {
        col(column).ge(midnight(self.from)) & col(column).lt(midnight(self.until))
    }

    /// The filter of the gross profit report, which includes its last day.
    fn filter(self) -> laravel::Result<Value> {
        Ok(json!({ "range": "custom", "from": self.from, "to": self.until.yesterday()? }))
    }
}

fn midnight(day: Date) -> DateTime {
    day.at(0, 0, 0, 0)
}

fn midnight_text<S: serde::Serializer>(day: &Date, serializer: S) -> Result<S::Ok, S::Error> {
    serializer.serialize_str(&clock::format(midnight(*day)))
}

async fn compute(tenants: &[Tenant], currency: &str, days: i64, until: Date) -> laravel::Result<Pulse> {
    let ids: Vec<u64> = tenants.iter().map(|tenant| tenant.id).collect();
    let from = until.checked_sub(days.days())?;
    let period = Period { from, until };
    let before = Period {
        from: from.checked_sub(days.days())?,
        until: from,
    };
    let gross = gross_profit_service::central_report(&period.filter()?, &ids).await?;
    let previous = gross_profit_service::central_report(&before.filter()?, &ids).await?;
    let entries = Entries::of(&ids, period).await?;
    let previous_entries = Entries::of(&ids, before).await?;
    let facts = Facts::of(&ids, period).await?;
    let mut usage = usage::of(&ids, period).await?;
    let nothing = Entries::default();

    let mut rows = Vec::with_capacity(tenants.len());
    let mut signals = Vec::new();
    for tenant in tenants {
        let id = tenant.id;
        let values = Financials::of(&gross_of(&gross, id), entries.get(&id).unwrap_or(&nothing));
        let prior = Financials::of(&gross_of(&previous, id), previous_entries.get(&id).unwrap_or(&nothing));
        let invoiced = facts.invoices.get(&id).copied().unwrap_or_default();
        let refunds = facts.refunds.get(&id).copied().unwrap_or_default();
        let shortage = facts.shortages.get(&id).copied().unwrap_or_default();
        let used = usage.tenants.remove(&id).unwrap_or_default();
        let row = Business {
            id,
            name: tenant.name.clone(),
            status: tenant.status.clone(),
            previous_sales: prior.net_sales,
            change: change(values.net_sales, prior.net_sales),
            sales_delta: values.net_sales - prior.net_sales,
            invoices: invoiced.count,
            refunded: refunds.cash,
            refund_total: refunds.total,
            returns: refunds.count,
            returned_sales: gross.tenants.get(&id).map_or(0.0, |metrics| metrics.sales_returns),
            outstanding: facts.outstanding.get(&id).copied().unwrap_or_default(),
            shortage: -shortage.amount,
            weeks: weekly(facts.activity.iter().filter(|(tenant, ..)| *tenant == id), from, days),
            users: used.users,
            active_users: used.active_users,
            events: used.events,
            logins: used.logins,
            last_activity: used.last_activity,
            storage_bytes: tenant.storage_calculated_at.map(|_| tenant.storage_used_bytes),
            storage_calculated_at: tenant.storage_calculated_at.map(clock::format),
            financials: values,
        };
        row.signals(&prior, invoiced.amount, shortage.count, days, &mut signals);
        rows.push(row);
    }
    signals.sort_by(|a: &Signal, b| b.impact.total_cmp(&a.impact));

    let totals = Financials::of(&gross_total(&gross), &Entries::sum(&entries));
    let prior_totals = Financials::of(&gross_total(&previous), &Entries::sum(&previous_entries));
    let name_of = |id: u64| {
        tenants
            .iter()
            .find(|tenant| tenant.id == id)
            .map(|tenant| tenant.name.clone())
    };
    for person in &mut usage.people {
        person.tenant = name_of(person.tenant_id).unwrap_or_default();
    }

    Ok(Pulse {
        currency: currency.to_owned(),
        from: from.strftime("%d %b %Y").to_string(),
        to: until.yesterday()?.strftime("%d %b %Y").to_string(),
        days,
        generated_at: clock::now().strftime("%d %b %H:%M").to_string(),
        timezone: context::current()
            .app_timezone()
            .iana_name()
            .unwrap_or("UTC")
            .to_owned(),
        sales_change: change(totals.net_sales, prior_totals.net_sales),
        outstanding: rows.iter().map(|row| row.outstanding).sum(),
        shortage: rows.iter().map(|row| row.shortage).sum(),
        invoice_count: rows.iter().map(|row| row.invoices).sum(),
        signals,
        trend: trend(&gross, &entries, period)?,
        weeks: (0..days / 7)
            .map(|week| Ok(from.checked_add(week.weeks())?.strftime("%d %b").to_string()))
            .collect::<laravel::Result<_>>()?,
        aging: facts.aging,
        events: events(&ids, period)
            .await?
            .into_iter()
            .map(|event| Event {
                tenant: name_of(event.tenant_id).unwrap_or_default(),
                tenant_id: event.tenant_id,
                action: event.action.replace(['.', '_'], " "),
                at: event.created_at.strftime("%d %b %H:%M").to_string(),
            })
            .collect(),
        people: usage.people,
        costs_estimated: gross.totals.estimated,
        missing_expenses: rows
            .iter()
            .filter(|row| row.financials.expense_count == 0 && row.invoices > 0)
            .count(),
        bridge: totals.bridge(),
        tenants: rows,
        totals,
        previous: prior_totals,
    })
}

/// The part of a gross profit report that the figures start from.
#[derive(Default)]
struct Gross {
    net_sales: f64,
    cogs: f64,
    gross_profit: f64,
    estimated: bool,
}

fn gross_of(report: &GrossProfitReport, tenant_id: u64) -> Gross {
    report
        .tenants
        .get(&tenant_id)
        .map_or_else(Gross::default, |metrics| Gross {
            net_sales: metrics.net_sales,
            cogs: metrics.cogs,
            gross_profit: metrics.gross_profit,
            estimated: metrics.estimated,
        })
}

fn gross_total(report: &GrossProfitReport) -> Gross {
    Gross {
        net_sales: report.totals.net_sales,
        cogs: report.totals.cogs,
        gross_profit: report.totals.gross_profit,
        estimated: report.totals.estimated,
    }
}

impl Financials {
    fn of(gross: &Gross, entries: &Entries) -> Self {
        let (income, expenses) = (entries.income as f64 / 100.0, entries.expenses as f64 / 100.0);

        Self {
            net_sales: gross.net_sales,
            cogs: gross.cogs,
            gross_profit: gross.gross_profit,
            income,
            expenses,
            net_profit: php::round(gross.gross_profit + income - expenses, 2),
            margin: (gross.net_sales > 0.0).then(|| gross.gross_profit / gross.net_sales * 100.0),
            expense_count: entries.expense_count,
            estimated: gross.estimated || entries.estimated,
        }
    }

    fn bridge(&self) -> Vec<Step> {
        [
            ("Net sales", self.net_sales, true),
            ("Goods cost", -self.cogs, false),
            ("Other income", self.income, false),
            ("Expenses & tax", -self.expenses, false),
            ("Net profit", self.net_profit, true),
        ]
        .into_iter()
        .map(|(label, amount, total)| Step {
            label: label.to_owned(),
            amount,
            total,
        })
        .collect()
    }
}

/// In percent. `None` when there was nothing before.
fn change(current: f64, previous: f64) -> Option<f64> {
    (previous > 0.0).then(|| (current - previous) / previous * 100.0)
}

fn trend(gross: &GrossProfitReport, entries: &HashMap<u64, Entries>, period: Period) -> laravel::Result<Vec<Day>> {
    let mut trend = Vec::new();
    let mut date = period.from;
    while date < period.until {
        let metrics = gross.daily_metrics.get(&date.to_string());
        let (income, expenses) = entries
            .values()
            .filter_map(|entry| entry.daily.get(&date))
            .fold((0, 0), |sum, day| (sum.0 + day.0, sum.1 + day.1));
        let profit = metrics.map_or(0.0, |day| day.gross_profit);
        trend.push(Day {
            date: date.strftime("%d %b").to_string(),
            sales: metrics.map_or(0.0, |day| day.net_sales),
            profit,
            net_profit: php::round(profit + (income - expenses) as f64 / 100.0, 2),
            returns: metrics.and_then(|day| day.sales_returns).unwrap_or_default(),
        });
        date = date.tomorrow()?;
    }

    Ok(trend)
}

async fn events(ids: &[u64], period: Period) -> laravel::Result<Vec<AuditLog>> {
    AuditLog::scoped()
        .await?
        .filter(AuditLog::tenant_id.is_in(ids.iter().copied()))
        .filter(period.holds("audit_logs.created_at"))
        .filter(AuditLog::action.is_in(NOTABLE))
        .order_by(AuditLog::created_at.desc())
        .limit(8)
        .get()
        .await
}
