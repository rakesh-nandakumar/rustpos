//! `App\Services\GrossProfitService`: what sales brought in after the cost of the goods. It only
//! reads: a cost that was never recorded counts as the line's own sales, and the result says so.

use std::collections::{BTreeMap, HashMap};

use data::models::catalog::{Product, ProductAttribute};
use data::models::central::Tenant;
use data::models::finance::Expense;
use data::models::lookups::Status;
use data::models::purchasing::SupplierPayment;
use data::models::returns::{ReturnDoc, ReturnItem};
use data::models::sales::{CashMovement, Invoice, InvoiceItem, PosSession, Till, Transaction, TransactionClaim};
use data::models::{Branch, Department};
use data::services::cost_tracking;
use data::support::{mixed, php};
use data::tenancy::context::Principal;
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use indexmap::IndexMap;
use laravel::db::{Builder, Condition, col};
use laravel::model::Relation;
use laravel::numeric::Decimal;
use laravel::stream::TryStreamExt;
use laravel::time::civil::DateTime;
use serde::Serialize;
use serde_json::Value;

use crate::reports::report_date_range::{self, Bounds};
use crate::{invoice_cost_service, unit_conversion_service};

const PAGE: u64 = 200;
const NOTHING: f64 = 0.000001;
const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};

/// What the report is limited to.
#[derive(Clone, Copy, Debug, Default)]
pub struct Filters {
    pub branch_id: Option<u64>,
    pub product_id: Option<u64>,
    pub department_id: Option<u64>,
    pub category_id: Option<u64>,
    pub sub_category_id: Option<u64>,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct GrossProfitReport {
    /// By `product-5`, or `custom-` and the name of a line without a product.
    pub products: IndexMap<String, ProductProfit>,
    /// The gross profit of each day.
    pub daily: BTreeMap<String, f64>,
    pub daily_metrics: BTreeMap<String, DayMetrics>,
    pub breakdown: Breakdown,
    pub totals: GrossTotals,
    pub tenants: IndexMap<u64, TenantMetrics>,
    /// Of [`sales_accumulation`] only: the newest day first.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub accumulation_days: Option<IndexMap<String, AccumulationDay>>,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct ProductProfit {
    pub product: String,
    pub department: Option<String>,
    pub subcategory: Option<String>,
    pub net_sales: f64,
    pub verified_cogs: f64,
    pub assumed_cogs: f64,
    pub missing_cost: bool,
    pub cogs: f64,
    pub gross_profit: f64,
    pub gross_margin: Option<f64>,
    pub status: &'static str,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct DayMetrics {
    pub net_sales: f64,
    pub cogs: f64,
    pub gross_profit: f64,
    pub estimated: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sales_returns: Option<f64>,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct TenantMetrics {
    pub net_sales: f64,
    pub cogs: f64,
    pub gross_profit: f64,
    pub sales_returns: f64,
    pub estimated: bool,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct Breakdown {
    pub gross_sales: f64,
    pub discounts: f64,
    pub sales_returns: f64,
    pub sold_cogs: f64,
    pub returned_cogs: f64,
}

#[derive(Clone, Copy, Debug, Default, Serialize)]
pub struct GrossTotals {
    pub net_sales: f64,
    pub verified_cogs: f64,
    pub assumed_cogs: f64,
    pub cogs: f64,
    pub gross_profit: f64,
    pub gross_margin: Option<f64>,
    pub estimated: bool,
}

/// One day of the sales accumulation report.
#[derive(Clone, Debug, Default, Serialize)]
pub struct AccumulationDay {
    pub invoice_count: i64,
    pub products: Vec<AccumulatedProduct>,
    pub pieces_sold: f64,
    pub outstanding: f64,
    pub payment_methods: IndexMap<u64, MethodTotal>,
    #[serde(flatten)]
    pub metrics: DayMetrics,
    pub expenses: Vec<DayExpense>,
    pub expense_total: f64,
    pub supplier_payment_total: f64,
    /// The till's cash-outs by what they were for, on a day with expenses.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub cash_outs_accumulated: Option<IndexMap<String, f64>>,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct AccumulatedProduct {
    pub product: String,
    pub barcode: String,
    pub attributes: String,
    pub unit: String,
    pub sold: f64,
    pub returned: f64,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct MethodTotal {
    pub name: String,
    pub sales: i64,
    pub amount: f64,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct DayExpense {
    pub source: &'static str,
    pub details: String,
    pub reference: String,
    pub status: String,
    pub method: String,
    pub branch: String,
    pub amount: f64,
    pub date: String,
}

/// The gross profit of a period: `dates` is the data of the report's date filter.
pub async fn report(dates: &Value, filters: Filters) -> laravel::Result<GrossProfitReport> {
    authorize("reports_gross_profit.access").await?;

    calculate(dates, filters, Reading::Branches).await
}

/// [`report`] for the net profit report, which has its own permission.
pub async fn report_for_net_profit(dates: &Value, branch_id: Option<u64>) -> laravel::Result<GrossProfitReport> {
    authorize("reports_net_profit.access").await?;

    calculate(dates, of_branch(branch_id), Reading::Branches).await
}

/// The sales of each day with what was sold, how it was paid, and the day's expenses.
pub async fn sales_accumulation(dates: &Value, branch_id: Option<u64>) -> laravel::Result<GrossProfitReport> {
    authorize("reports_sales_accumulation.access").await?;

    let mut report = calculate(dates, of_branch(branch_id), Reading::Accumulation).await?;
    let days = report.accumulation_days.take().unwrap_or_default();
    report.accumulation_days = Some(add_expenses(days, dates, branch_id).await?);

    Ok(report)
}

/// The figures of several businesses, for the landlord.
pub async fn central_report(dates: &Value, tenant_ids: &[u64]) -> laravel::Result<GrossProfitReport> {
    let current = context::current();
    let is_admin = matches!(current.principal(), Some(Principal::Central(admin)) if admin.is_active);
    laravel::abort_unless(is_admin && current.is_central() && current.tenant_id().is_none(), 403)?;

    // A deleted business is never part of it.
    let tenant_ids = Tenant::scoped()
        .await?
        .filter(Tenant::id.is_in(tenant_ids.iter().copied()))
        .pluck(Tenant::id)
        .await?;

    calculate(dates, Filters::default(), Reading::Tenants(tenant_ids)).await
}

fn of_branch(branch_id: Option<u64>) -> Filters {
    Filters {
        branch_id,
        ..Filters::default()
    }
}

async fn authorize(permission: &str) -> laravel::Result<()> {
    let is_allowed = match context::current().user() {
        Some(user) => user.has_permission_to(permission).await? && cost_tracking::enabled().await?,
        None => false,
    };

    laravel::abort_unless(is_allowed, 403)
}

/// Whose sales a report reads.
enum Reading {
    /// Those of the current business.
    Branches,
    /// The same, with the details of [`AccumulationDay`].
    Accumulation,
    Tenants(Vec<u64>),
}

/// The rows that the report may read, whichever table they're in.
struct Scope {
    tenant_ids: Option<Vec<u64>>,
    accessible: Option<Vec<u64>>,
    branch_id: Option<u64>,
}

impl Scope {
    fn on(&self, table: &str) -> Condition {
        let column = format!("{table}.branch_id");
        let conditions = [
            self.tenant_ids
                .clone()
                .map(|ids| col(format!("{table}.tenant_id")).is_in(ids)),
            self.accessible.clone().map(|ids| col(column.clone()).is_in(ids)),
            self.branch_id.map(|id| col(column.clone()).eq(id)),
        ];

        all(conditions.into_iter().flatten())
    }
}

fn all(conditions: impl IntoIterator<Item = Condition>) -> Condition {
    conditions
        .into_iter()
        .reduce(|all, condition| all & condition)
        .unwrap_or_else(|| laravel::db::raw!("1 = 1").into())
}

async fn active_invoice() -> laravel::Result<Condition> {
    let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;

    Ok(!Invoice::order_status.exists_where(cancelled))
}

async fn calculate(dates: &Value, filters: Filters, reading: Reading) -> laravel::Result<GrossProfitReport> {
    let current = context::current();
    if let Some(branch_id) = filters.branch_id {
        laravel::abort_unless(current.can_access_branch(branch_id).await?, 403)?;
    }
    let is_accumulation = matches!(reading, Reading::Accumulation);
    // The archived-invoice mode is not ported. Its restricted accounts get no report, never one with
    // sales left out. PHP's own report fails for them with an SQL error.
    let is_restricted = current.is_ta_enabled().await? && current.is_ta_user().await?;
    laravel::abort_unless(!is_restricted, 403)?;
    let scope = match reading {
        Reading::Tenants(ids) => Scope {
            tenant_ids: Some(ids),
            accessible: None,
            branch_id: filters.branch_id,
        },
        _ => Scope {
            tenant_ids: None,
            accessible: current.accessible_branch_ids().await?,
            branch_id: filters.branch_id,
        },
    };

    let departments = Department::scoped().await?.get().await?;
    let mut figures = Figures {
        departments: departments
            .into_iter()
            .map(|department| (department.id, department.name))
            .collect(),
        ..Figures::default()
    };
    let mut days = Days::default();

    let invoices = Invoice::scoped_without(ANY_BRANCH)
        .await?
        .filter(scope.on("invoices"))
        .filter(active_invoice().await?);
    let invoices = report_date_range::apply(invoices, dates, "invoices.created_at")?;
    let mut pages = with_invoice_details(invoices, is_accumulation).await?.chunk_by_id(PAGE);
    while let Some(page) = pages.try_next().await? {
        for invoice in &page {
            add_invoice(&mut figures, &mut days, invoice, &filters, is_accumulation).await?;
        }
    }

    let mut pages = returns_query(&scope, dates).await?.chunk_by_id(PAGE);
    while let Some(page) = pages.try_next().await? {
        for item in &page {
            add_return(&mut figures, &mut days, item, &filters, is_accumulation).await?;
        }
    }

    Ok(figures.finish(is_accumulation.then_some(days)))
}

async fn with_invoice_details(query: Builder<Invoice>, is_accumulation: bool) -> laravel::Result<Builder<Invoice>> {
    if !is_accumulation {
        return Ok(
            query.with(Invoice::items.with(InvoiceItem::product.with((Product::main_category, Product::sub_category))))
        );
    }

    let mut settled = Vec::new();
    for code in [Status::APPROVED, Status::UTILIZED] {
        settled.extend(Status::id_of(Status::CTX_TRANSACTION, code).await?);
    }
    let paid = Transaction::visible_without(ANY_BRANCH).await? & Transaction::status_id.is_in(settled);

    Ok(query.with((
        Invoice::items.with((
            InvoiceItem::product.with((
                Product::main_category,
                Product::sub_category,
                Product::attributes.query(|query| query.order_by(ProductAttribute::sort_order)),
            )),
            InvoiceItem::unit,
        )),
        Invoice::claims
            .query(move |query| query.filter(TransactionClaim::transaction.exists_where(paid)))
            .with(TransactionClaim::transaction.with(Transaction::method)),
    )))
}

async fn returns_query(scope: &Scope, dates: &Value) -> laravel::Result<Builder<ReturnItem>> {
    let invoice = Invoice::visible_without(ANY_BRANCH).await? & active_invoice().await? & scope.on("invoices");
    let cancelled = Status::code.eq(Status::RETURN_CANCELLED) & Status::visible().await?;
    let mut document = ReturnDoc::visible_without(ANY_BRANCH).await?
        & !ReturnDoc::status.exists_where(cancelled)
        & scope.on("returns");
    if let Some(period) = report_date_range::condition(dates, "returns.created_at")? {
        document &= period;
    }

    Ok(ReturnItem::scoped()
        .await?
        .filter(ReturnItem::invoice.exists_where(invoice))
        .filter(ReturnItem::return_doc.exists_where(document))
        .with((
            ReturnItem::invoice_item.with(InvoiceItem::product.with((
                Product::main_category,
                Product::sub_category,
                Product::attributes.query(|query| query.order_by(ProductAttribute::sort_order)),
            ))),
            ReturnItem::product.with((
                Product::main_category,
                Product::attributes.query(|query| query.order_by(ProductAttribute::sort_order)),
            )),
            ReturnItem::reason,
            ReturnItem::return_doc,
            ReturnItem::unit,
        )))
}

/// The totals while the sales and returns are read.
#[derive(Default)]
struct Figures {
    report: GrossProfitReport,
    /// The names of the departments that aren't deleted.
    departments: HashMap<u64, String>,
}

/// What one line adds. A return's amounts are negative.
struct Amounts<'a> {
    key: String,
    name: &'a str,
    day: &'a str,
    sales: f64,
    verified: f64,
    assumed: f64,
    is_missing: bool,
    tenant_id: u64,
    product: Option<&'a Product>,
}

impl Figures {
    fn add(&mut self, amounts: Amounts<'_>) {
        let Amounts {
            sales,
            verified,
            assumed,
            is_missing,
            ..
        } = amounts;
        let row = self
            .report
            .products
            .entry(amounts.key)
            .or_insert_with(|| ProductProfit {
                product: amounts.name.to_owned(),
                department: amounts
                    .product
                    .and_then(|product| product.main_category.as_ref())
                    .and_then(|category| self.departments.get(&category.department_id?))
                    .cloned(),
                subcategory: amounts
                    .product
                    .and_then(|product| product.sub_category.as_ref())
                    .map(|category| category.name.clone()),
                ..ProductProfit::default()
            });
        row.net_sales += sales;
        row.verified_cogs += verified;
        row.assumed_cogs += assumed;
        row.missing_cost |= is_missing;

        let daily = self.report.daily.entry(amounts.day.to_owned()).or_default();
        *daily = *daily + sales - verified - assumed;

        let day = self.report.daily_metrics.entry(amounts.day.to_owned()).or_default();
        day.net_sales += sales;
        day.cogs += verified + assumed;
        day.gross_profit += sales - verified - assumed;
        day.estimated |= is_missing;

        let tenant = self.report.tenants.entry(amounts.tenant_id).or_default();
        tenant.net_sales += sales;
        tenant.cogs += verified + assumed;
        tenant.gross_profit += sales - verified - assumed;
        tenant.estimated |= is_missing;
    }

    fn finish(self, days: Option<Days>) -> GrossProfitReport {
        let mut report = self.report;
        for row in report.products.values_mut() {
            row.cogs = row.verified_cogs + row.assumed_cogs;
            row.gross_profit = row.net_sales - row.cogs;
            row.gross_margin = margin(row.gross_profit, row.net_sales);
            row.status = if row.missing_cost {
                "Estimated / Provisional"
            } else {
                "Verified"
            };
        }
        let sum =
            |field: fn(&ProductProfit) -> f64| report.products.values().map(field).fold(0.0, |sum, value| sum + value);
        let mut totals = GrossTotals {
            net_sales: sum(|row| row.net_sales),
            verified_cogs: sum(|row| row.verified_cogs),
            assumed_cogs: sum(|row| row.assumed_cogs),
            cogs: sum(|row| row.cogs),
            gross_profit: sum(|row| row.gross_profit),
            gross_margin: None,
            estimated: report.products.values().any(|row| row.missing_cost),
        };
        totals.gross_margin = margin(totals.gross_profit, totals.net_sales);
        report.totals = totals;
        report.accumulation_days = days.map(|days| days.finish(&report.daily_metrics));

        report
    }
}

fn margin(profit: f64, sales: f64) -> Option<f64> {
    (sales.abs() > NOTHING).then(|| profit / sales * 100.0)
}

/// The days of the accumulation report while they fill up.
#[derive(Default)]
struct Days(HashMap<String, OpenDay>);

#[derive(Default)]
struct OpenDay {
    day: AccumulationDay,
    /// By the product, name, barcode and unit of a line.
    products: IndexMap<(Option<u64>, String, String, Option<u64>), AccumulatedProduct>,
}

impl Days {
    fn finish(self, metrics: &BTreeMap<String, DayMetrics>) -> IndexMap<String, AccumulationDay> {
        let days: BTreeMap<_, _> = self.0.into_iter().collect();

        days.into_iter()
            .rev()
            .map(|(date, open)| {
                let mut day = open.day;
                day.products = open.products.into_values().collect();
                day.outstanding = php::round(day.outstanding, 2);
                day.metrics = metrics.get(&date).copied().unwrap_or_default();

                (date, day)
            })
            .collect()
    }

    fn add_invoice(&mut self, date: &str, invoice: &Invoice) {
        let day = &mut self.0.entry(date.to_owned()).or_default().day;
        day.invoice_count += 1;
        day.outstanding += float(&invoice.balance);

        let mut methods = IndexMap::<u64, (String, f64)>::new();
        for claim in invoice.claims.iter() {
            let Some(transaction) = claim.transaction.as_ref() else {
                continue;
            };
            let method = methods.entry(transaction.payment_method_id).or_insert_with(|| {
                let name = transaction.method.as_ref().map(|method| method.name.clone());

                (name.unwrap_or_else(|| "Unknown".to_owned()), 0.0)
            });
            method.1 += float(&claim.amount);
        }
        for (id, (name, amount)) in methods {
            let total = day.payment_methods.entry(id).or_insert_with(|| MethodTotal {
                name,
                ..MethodTotal::default()
            });
            total.sales += 1;
            total.amount += amount;
        }
    }

    async fn add_line(&mut self, date: &str, line: Line<'_>) -> laravel::Result<()> {
        let sold = line.sold;
        let product = sold.and_then(|sold| sold.product.as_ref()).or(line.product);
        let name = sold
            .map(|sold| sold.product_name.clone())
            .or_else(|| product.map(|product| product.name.clone()))
            .unwrap_or_else(|| "Unknown product".to_owned());
        let barcode = sold
            .and_then(|sold| sold.product_barcode.clone())
            .or_else(|| product.and_then(|product| product.barcode.clone()))
            .unwrap_or_default();

        let open = self.0.entry(date.to_owned()).or_default();
        let row = open
            .products
            .entry((line.product_id, name.clone(), barcode.clone(), line.unit_id))
            .or_insert_with(|| AccumulatedProduct {
                product: name,
                barcode,
                attributes: product.map(attributes_of).unwrap_or_default(),
                unit: line.unit.to_owned(),
                ..AccumulatedProduct::default()
            });
        if line.is_returned {
            row.returned += line.quantity;

            return Ok(());
        }

        row.sold += line.quantity;
        open.day.pieces_sold += match (product, line.unit_id.filter(|id| *id != 0)) {
            (Some(product), Some(unit_id)) => {
                unit_conversion_service::to_base_unit(product, unit_id, line.quantity).await?
            }
            _ => line.quantity,
        };

        Ok(())
    }
}

/// A sold or returned line of the accumulation report.
struct Line<'a> {
    /// The invoice's line: the sold one itself, or the one that came back.
    sold: Option<&'a InvoiceItem>,
    product: Option<&'a Product>,
    product_id: Option<u64>,
    unit_id: Option<u64>,
    unit: &'a str,
    quantity: f64,
    is_returned: bool,
}

fn attributes_of(product: &Product) -> String {
    product
        .attributes
        .iter()
        .map(|attribute| format!("{}: {}", attribute.key, attribute.value.as_deref().unwrap_or("")))
        .collect::<Vec<_>>()
        .join(", ")
}

/// Whether the filters let a line through. A returned line without its invoice line has no
/// categories of its own.
fn includes(
    filters: &Filters,
    product_id: Option<u64>,
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    product: Option<&Product>,
) -> bool {
    let department_id = product
        .and_then(|product| product.main_category.as_ref())
        .and_then(|category| category.department_id)
        // PHP compares the category's id with the department here.
        .or(main_category_id);
    let category_id = main_category_id.or_else(|| product.and_then(|product| product.main_category_id));
    let sub_category_id = sub_category_id.or_else(|| product.and_then(|product| product.sub_category_id));
    let passes = |wanted: Option<u64>, id: Option<u64>| wanted.is_none_or(|wanted| id.unwrap_or(0) == wanted);

    passes(filters.product_id, product_id)
        && passes(filters.department_id, department_id)
        && passes(filters.category_id, category_id)
        && passes(filters.sub_category_id, sub_category_id)
}

fn includes_sold(filters: &Filters, item: &InvoiceItem) -> bool {
    includes(
        filters,
        item.product_id,
        item.main_category_id,
        item.sub_category_id,
        item.product.as_ref(),
    )
}

async fn add_invoice(
    figures: &mut Figures,
    days: &mut Days,
    invoice: &Invoice,
    filters: &Filters,
    is_accumulation: bool,
) -> laravel::Result<()> {
    let day = day_of(invoice.created_at);
    if is_accumulation {
        days.add_invoice(&day, invoice);
    }

    let revenue = invoice_cost_service::net_sales(invoice).await?;
    for item in invoice.items.iter().filter(|item| includes_sold(filters, item)) {
        let net = revenue.get(&item.id).copied().unwrap_or(0.0);
        let recorded = mixed::decimal(&item.cogs_total);
        let assumed = mixed::decimal(&item.original_net_sales).unwrap_or(net);
        let listed = float(&item.line_total) + float(&item.discount_amount) + float(&item.deal_discount_amount);
        let gross_sales = net.max(float(&item.gross_total)).max(listed);

        let breakdown = &mut figures.report.breakdown;
        breakdown.gross_sales += gross_sales;
        breakdown.discounts += gross_sales - net;
        breakdown.sold_cogs += recorded.unwrap_or(assumed);
        figures.add(Amounts {
            key: key_of(item.product_id, &item.product_name),
            name: &item.product_name,
            day: &day,
            sales: net,
            verified: recorded.unwrap_or(0.0),
            assumed: if recorded.is_none() { assumed } else { 0.0 },
            is_missing: recorded.is_none(),
            tenant_id: invoice.tenant_id,
            product: item.product.as_ref(),
        });
        if is_accumulation {
            days.add_line(
                &day,
                Line {
                    sold: Some(item),
                    product: item.product.as_ref(),
                    product_id: item.product_id,
                    unit_id: item.unit_id,
                    unit: item.unit.as_ref().map_or("", |unit| unit.code.as_str()),
                    quantity: float(&item.quantity),
                    is_returned: false,
                },
            )
            .await?;
        }
    }

    // An old sale that was brought over without its lines.
    if invoice.items.is_empty() && filters.product_id.is_none() && filters.category_id.is_none() {
        let net = payable(invoice);
        figures.report.breakdown.gross_sales += net;
        figures.report.breakdown.sold_cogs += net;
        figures.add(Amounts {
            key: "unitemized".to_owned(),
            name: "Historical sales without items",
            day: &day,
            sales: net,
            verified: 0.0,
            assumed: net,
            is_missing: true,
            tenant_id: invoice.tenant_id,
            product: None,
        });
    }

    Ok(())
}

async fn add_return(
    figures: &mut Figures,
    days: &mut Days,
    item: &ReturnItem,
    filters: &Filters,
    is_accumulation: bool,
) -> laravel::Result<()> {
    let source = item.invoice_item.as_ref();
    let product = item.product.as_ref();
    let is_included = match source {
        Some(source) => includes_sold(filters, source),
        None => includes(filters, item.product_id, None, None, product),
    };
    if !is_included {
        return Ok(());
    }

    let Reversal {
        sales,
        verified,
        assumed,
        is_missing,
    } = reversal(item).await?;
    let name = source
        .map(|source| source.product_name.as_str())
        .or(product.map(|product| product.name.as_str()))
        .unwrap_or("Unknown product");
    let unlisted = source.map_or("Unknown product", |source| source.product_name.as_str());
    let day = day_of(item.return_doc.as_ref().and_then(|document| document.created_at));

    let breakdown = &mut figures.report.breakdown;
    breakdown.sales_returns += sales;
    breakdown.returned_cogs += verified + assumed;
    figures.add(Amounts {
        key: key_of(item.product_id, unlisted),
        name,
        day: &day,
        sales: -sales,
        verified: -verified,
        assumed: -assumed,
        is_missing,
        tenant_id: item.tenant_id,
        product: source.and_then(|source| source.product.as_ref()),
    });
    figures.report.tenants.entry(item.tenant_id).or_default().sales_returns += sales;
    let metrics = figures.report.daily_metrics.entry(day.clone()).or_default();
    metrics.sales_returns = Some(metrics.sales_returns.unwrap_or(0.0) + sales);

    if is_accumulation {
        days.add_line(
            &day,
            Line {
                sold: source,
                product,
                product_id: item.product_id,
                unit_id: item.unit_id,
                unit: item.unit.as_ref().map_or("", |unit| unit.code.as_str()),
                quantity: float(&item.quantity),
                is_returned: true,
            },
        )
        .await?;
    }

    Ok(())
}

/// What a returned line takes back.
struct Reversal {
    sales: f64,
    verified: f64,
    assumed: f64,
    is_missing: bool,
}

async fn reversal(item: &ReturnItem) -> laravel::Result<Reversal> {
    if let Some(sales) = mixed::decimal(&item.net_sales_reversal) {
        return Ok(Reversal {
            sales,
            verified: mixed::decimal(&item.verified_cogs_reversal).unwrap_or(0.0),
            assumed: mixed::decimal(&item.assumed_cogs_reversal).unwrap_or(0.0),
            is_missing: item.verified_cogs_reversal.is_none(),
        });
    }

    // An old return may not say which line it's of. Its cost is never made up from today's lot or
    // from the refund.
    let invoice = Invoice::scoped_without(ANY_BRANCH)
        .await?
        .with(Invoice::items)
        .find_or_fail(item.invoice_id.unwrap_or(0))
        .await?;
    let sources: Vec<&InvoiceItem> = match item.invoice_item.as_ref() {
        Some(source) => vec![source],
        None => invoice
            .items
            .iter()
            .filter(|line| line.product_id == item.product_id)
            .collect(),
    };
    let revenue = invoice_cost_service::net_sales(&invoice).await?;
    let sold = |line: &&InvoiceItem| {
        mixed::decimal(&line.original_net_sales).unwrap_or_else(|| revenue.get(&line.id).copied().unwrap_or(0.0))
    };
    let sum = |values: Vec<f64>| values.into_iter().fold(0.0, |sum, value| sum + value);

    let quantity = sum(sources.iter().map(|line| float(&line.quantity)).collect());
    let ratio = (float(&item.quantity) / quantity.max(NOTHING)).min(1.0);
    let mut reversal = Reversal {
        sales: sum(sources.iter().map(sold).collect()) * ratio,
        verified: sum(sources
            .iter()
            .filter_map(|line| mixed::decimal(&line.cogs_total))
            .collect())
            * ratio,
        assumed: sum(sources
            .iter()
            .filter(|line| line.cogs_total.is_none())
            .map(sold)
            .collect())
            * ratio,
        is_missing: sources.is_empty() || sources.iter().any(|line| line.cogs_total.is_none()),
    };
    if sources.is_empty() {
        reversal.sales = float(&item.grand_total).max(0.0).min(payable(&invoice));
        reversal.assumed = reversal.sales;
    }
    let is_damaged = item.reason.as_ref().is_some_and(|reason| reason.triggers_damage);
    if !item.is_add_back_to_stock || is_damaged {
        reversal.verified = 0.0;
        reversal.assumed = 0.0;
    }

    Ok(reversal)
}

/// An invoice's total without VAT.
fn payable(invoice: &Invoice) -> f64 {
    (float(&invoice.net_total) - float(&invoice.vat_total)).max(0.0)
}

fn key_of(product_id: Option<u64>, name: &str) -> String {
    match product_id.filter(|id| *id != 0) {
        Some(id) => format!("product-{id}"),
        None => format!("custom-{name}"),
    }
}

fn float(value: &Decimal) -> f64 {
    php::float(value.clone())
}

fn day_of(at: Option<DateTime>) -> String {
    at.map(|at| at.date().to_string()).unwrap_or_default()
}

/// A day's expenses and its cash-outs while they're read.
#[derive(Default)]
struct Spent {
    expenses: Vec<DayExpense>,
    cash_outs: IndexMap<String, f64>,
}

/// Adds the expenses, the supplier payments and the till's cash-outs of the period.
async fn add_expenses(
    days: IndexMap<String, AccumulationDay>,
    dates: &Value,
    branch_id: Option<u64>,
) -> laravel::Result<IndexMap<String, AccumulationDay>> {
    let accessible = context::current().accessible_branch_ids().await?;
    let Bounds { from, to } = report_date_range::bounds(dates)?;
    let branches = |table: &str| {
        Scope {
            tenant_ids: None,
            accessible: accessible.clone(),
            branch_id,
        }
        .on(table)
    };
    let on_dates = |column: &'static str| {
        all([
            from.map(|from| col(column).ge(from.date())),
            to.map(|to| col(column).le(to.date())),
        ]
        .into_iter()
        .flatten())
    };
    let mut spent = BTreeMap::<String, Spent>::new();

    let visible_branches = Branch::visible().await?;
    let mut pages = Expense::scoped_without(ANY_BRANCH)
        .await?
        .filter(Expense::is_template.eq(false))
        .filter(branches("expenses"))
        .filter(on_dates("expenses.expense_date"))
        .with((
            Expense::category,
            Expense::payment_method,
            Expense::branch.query(move |query| query.filter(visible_branches)),
        ))
        .order_by(Expense::expense_date)
        .order_by(Expense::id)
        .chunk(PAGE);
    while let Some(page) = pages.try_next().await? {
        for expense in &page {
            let category = expense.category.as_ref().map(|category| category.name.as_str());
            let date = expense.expense_date.to_string();
            spent.entry(date.clone()).or_default().expenses.push(DayExpense {
                source: "Expense",
                details: joined([category, expense.description.as_deref()]),
                reference: or_dash(expense.reference.as_deref()),
                status: label(Expense::PAYMENT_STATUSES, &expense.payment_status),
                method: name_or_dash(expense.payment_method.as_ref().map(|method| &method.name)),
                branch: name_or_dash(expense.branch.as_ref().map(|branch| &branch.name)),
                amount: float(&expense.amount),
                date,
            });
        }
    }

    let visible_branches = Branch::visible().await?;
    let mut pages = SupplierPayment::scoped_without(ANY_BRANCH)
        .await?
        .filter(SupplierPayment::status.eq("paid"))
        .filter(SupplierPayment::settled_date.is_not_null())
        .filter(branches("supplier_payments"))
        .filter(on_dates("supplier_payments.settled_date"))
        .with((
            SupplierPayment::supplier,
            SupplierPayment::payment_method,
            SupplierPayment::branch.query(move |query| query.filter(visible_branches)),
        ))
        .order_by(SupplierPayment::settled_date)
        .order_by(SupplierPayment::id)
        .chunk(PAGE);
    while let Some(page) = pages.try_next().await? {
        for payment in &page {
            let supplier = payment.supplier.as_ref();
            let supplier_name = supplier
                .and_then(|supplier| supplier.business_name.as_deref())
                .filter(|name| !php::empty(Some(name)))
                .or(supplier.map(|supplier| supplier.name.as_str()))
                .unwrap_or("Unknown supplier");
            let invoice = payment
                .invoice_reference
                .as_deref()
                .filter(|reference| !php::empty(Some(reference)))
                .map(|reference| format!("Invoice {reference}"));
            let date = payment.settled_date.map(|date| date.to_string()).unwrap_or_default();
            spent.entry(date.clone()).or_default().expenses.push(DayExpense {
                source: "Supplier payment",
                details: joined([Some(supplier_name), invoice.as_deref()]),
                reference: or_dash(Some(&payment.payment_number)),
                status: label(SupplierPayment::STATUSES, &payment.status),
                method: name_or_dash(payment.payment_method.as_ref().map(|method| &method.name)),
                branch: name_or_dash(payment.branch.as_ref().map(|branch| &branch.name)),
                amount: float(&payment.amount),
                date,
            });
        }
    }

    let session = PosSession::visible_without(ANY_BRANCH).await? & branches("pos_sessions");
    let (visible_branches, tills) = (Branch::visible().await?, Till::visible().await?);
    let movements = CashMovement::scoped()
        .await?
        .filter(CashMovement::source.eq(CashMovement::SOURCE_MANUAL))
        .filter(CashMovement::r#type.eq(CashMovement::OUT))
        .filter(CashMovement::session.exists_where(session))
        .with((
            CashMovement::reason,
            CashMovement::session.with((
                PosSession::branch.query(move |query| query.filter(visible_branches)),
                PosSession::till.query(move |query| query.filter(tills)),
            )),
        ));
    let mut pages = report_date_range::apply(movements, dates, "cash_movements.created_at")?
        .order_by(CashMovement::created_at)
        .order_by(CashMovement::id)
        .chunk(PAGE);
    while let Some(page) = pages.try_next().await? {
        for movement in &page {
            let session = movement.session.as_ref();
            let reason = movement
                .reason
                .as_ref()
                .map_or("Manual cash-out", |reason| reason.name.as_str());
            let details = match movement.note.as_deref().filter(|note| !php::empty(Some(note))) {
                Some(note) => format!("{reason} — {note}"),
                None => reason.to_owned(),
            };
            let till = session
                .and_then(|session| session.till.as_ref())
                .filter(|till| !php::empty(Some(&till.name)));
            let date = movement.created_at.date().to_string();
            let amount = float(&movement.amount);
            let spent = spent.entry(date.clone()).or_default();
            *spent.cash_outs.entry(details.clone()).or_default() += amount;
            spent.expenses.push(DayExpense {
                source: "Till cash-out",
                details,
                reference: format!("Session #{}", movement.pos_session_id),
                status: "Cash out".to_owned(),
                method: till.map_or_else(|| "Cash".to_owned(), |till| format!("Till: {}", till.name)),
                branch: name_or_dash(
                    session
                        .and_then(|session| session.branch.as_ref())
                        .map(|branch| &branch.name),
                ),
                amount,
                date,
            });
        }
    }

    let mut days: BTreeMap<_, _> = days.into_iter().collect();
    for (date, spent) in spent {
        let total = |is_supplier: bool| {
            let amounts = spent.expenses.iter().map(|expense| {
                let counts = (expense.source == "Supplier payment") == is_supplier;

                if counts { expense.amount } else { 0.0 }
            });

            php::round(amounts.fold(0.0, |sum, amount| sum + amount), 2)
        };
        let day = days.entry(date).or_default();
        day.supplier_payment_total = total(true);
        day.expense_total = total(false);
        day.expenses = spent.expenses;
        day.cash_outs_accumulated = Some(spent.cash_outs);
    }

    Ok(days.into_iter().rev().collect())
}

/// The parts that aren't empty: `implode(' — ', array_filter($parts))`.
fn joined(parts: [Option<&str>; 2]) -> String {
    parts
        .into_iter()
        .flatten()
        .filter(|part| !php::empty(Some(part)))
        .collect::<Vec<_>>()
        .join(" — ")
}

/// `$text ?: '—'`.
fn or_dash(text: Option<&str>) -> String {
    text.filter(|text| !php::empty(Some(text))).unwrap_or("—").to_owned()
}

/// `$name ?? '—'`.
fn name_or_dash(name: Option<&String>) -> String {
    name.map_or("—", String::as_str).to_owned()
}

fn label(labels: &[(&str, &str)], value: &str) -> String {
    if let Some((_, label)) = labels.iter().find(|(known, _)| *known == value) {
        return (*label).to_owned();
    }
    let mut letters = value.chars();

    letters
        .next()
        .map(|first| first.to_ascii_uppercase().to_string() + letters.as_str())
        .unwrap_or_default()
}
