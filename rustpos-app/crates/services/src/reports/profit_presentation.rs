//! `App\Support\Reports\ProfitPresentation`: how the profit reports are shown. Every amount comes from
//! the report; this only arranges them into a statement, ratios, remarks and charts.

use std::cmp::Ordering;
use std::collections::BTreeMap;

use data::support::php;
use indexmap::IndexMap;
use laravel::time::ToSpan;
use laravel::time::civil::Date;
use serde::Serialize;

use crate::gross_profit_service::{Breakdown, GrossProfitReport, GrossTotals, ProductProfit};
use crate::net_profit_service::{CategoryTotal, NetProfitReport, NetTotals, Profits};

#[derive(Clone, Debug, Serialize)]
pub struct Presentation {
    pub kind: &'static str,
    pub title: &'static str,
    pub estimated: bool,
    pub missing_costs: bool,
    pub statement: Vec<Line>,
    pub metrics: Vec<Metric>,
    pub assessments: Vec<Assessment>,
    pub trend: Trend,
    pub bridge: Vec<Step>,
    /// The parts of the cost of goods, unless one is below zero or all are zero.
    pub composition: Vec<(&'static str, f64)>,
    pub products: Vec<ProductProfit>,
    pub categories: Vec<CategoryTotal>,
    /// The six products that moved the profit most.
    pub contributions: Vec<(String, f64)>,
    pub profit: f64,
    pub margin: Option<f64>,
    pub totals: Totals,
    pub warnings: Vec<&'static str>,
}

#[derive(Clone, Copy, Debug, Serialize)]
#[serde(untagged)]
pub enum Totals {
    Gross(GrossTotals),
    Net(NetTotals),
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Line {
    pub label: &'static str,
    pub amount: f64,
    pub formula: String,
    pub kind: Kind,
    pub deduction: bool,
    pub components: Vec<f64>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Kind {
    Line,
    Detail,
    Subtotal,
    Result,
}

/// A bar of the chart that leads from the sales to the profit.
#[derive(Clone, Debug, Serialize)]
pub struct Step {
    #[serde(flatten)]
    pub line: Line,
    pub start: f64,
    pub end: f64,
}

#[derive(Clone, Debug, Serialize)]
pub struct Metric {
    pub label: &'static str,
    pub value: Option<f64>,
    pub numerator: f64,
    pub denominator: f64,
    pub formula: &'static str,
    pub unit: &'static str,
}

#[derive(Clone, Debug, Serialize)]
pub struct Assessment {
    pub label: String,
    pub tone: &'static str,
    pub text: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct Trend {
    pub datasets: Vec<Dataset>,
    pub ticks: Vec<Tick>,
    pub zero: f64,
    pub count: usize,
}

#[derive(Clone, Debug, Serialize)]
pub struct Dataset {
    pub label: &'static str,
    pub field: &'static str,
    pub points: Vec<Point>,
}

#[derive(Clone, Debug, Serialize)]
pub struct Point {
    pub x: f64,
    pub y: f64,
    pub value: f64,
    pub label: String,
}

#[derive(Clone, Copy, Debug, Serialize)]
pub struct Tick {
    pub y: f64,
    pub value: f64,
}

/// `(1,234.50)` for a loss, and for a deduction of nothing.
pub fn amount(value: f64, is_deduction: bool) -> String {
    let formatted = php::number_format(value.abs(), 2);
    if value < 0.0 || (is_deduction && value == 0.0) {
        format!("({formatted})")
    } else {
        formatted
    }
}

/// `None` when there's nothing to divide by.
pub fn ratio(numerator: f64, denominator: f64, multiplier: f64) -> Option<f64> {
    (numerator.is_finite() && denominator.is_finite() && denominator > 0.000001)
        .then(|| numerator / denominator * multiplier)
}

pub fn measure(value: Option<f64>, unit: &str) -> String {
    let Some(value) = value else {
        return "N/A".to_owned();
    };
    let formatted = format!("{}{unit}", php::number_format(value.abs(), 2));
    if value < 0.0 {
        format!("({formatted})")
    } else {
        formatted
    }
}

/// `ProfitPresentation::make($report)`.
pub fn gross(report: &GrossProfitReport) -> laravel::Result<Presentation> {
    let totals = &report.totals;
    let figures = Figures {
        profits: Profits {
            net_sales: totals.net_sales,
            cogs: totals.cogs,
            gross_profit: totals.gross_profit,
            ..Profits::default()
        },
        verified_cogs: totals.verified_cogs,
        assumed_cogs: totals.assumed_cogs,
        total_income: 0.0,
        total_expenses: 0.0,
        estimated: totals.estimated,
        breakdown: report.breakdown,
        is_net: false,
    };
    let days: Vec<_> = report
        .daily_metrics
        .iter()
        .map(|(day, metrics)| (day.clone(), [metrics.net_sales, metrics.cogs, metrics.gross_profit]))
        .collect();
    let trend = trend(
        &without_gaps(&days)?,
        [
            ("net_sales", "Net Sales"),
            ("cogs", "COGS"),
            ("gross_profit", "Gross Profit"),
        ],
    );

    Ok(figures.present(
        report.products.values().cloned().collect(),
        Vec::new(),
        trend,
        Totals::Gross(*totals),
        Vec::new(),
    ))
}

/// `ProfitPresentation::make($report, net: true)`.
pub fn net(report: &NetProfitReport) -> Presentation {
    let totals = &report.totals;
    let figures = Figures {
        profits: totals.profits,
        verified_cogs: totals.verified_cogs,
        assumed_cogs: totals.assumed_cogs,
        total_income: totals.total_income,
        total_expenses: totals.total_expenses,
        estimated: totals.estimated,
        breakdown: report.breakdown,
        is_net: true,
    };
    let months: Vec<_> = report
        .monthly
        .iter()
        .map(|(month, of)| {
            let of = &of.profits;

            (month.clone(), [of.net_sales, of.cogs, of.net_profit])
        })
        .collect();
    let trend = trend(
        &months,
        [
            ("net_sales", "Net Sales"),
            ("cogs", "COGS"),
            ("net_profit", "Net Profit"),
        ],
    );

    figures.present(
        report.products.values().cloned().collect(),
        report.categories.values().cloned().collect(),
        trend,
        Totals::Net(*totals),
        report.warnings.clone(),
    )
}

/// What both reports show.
struct Figures {
    profits: Profits,
    verified_cogs: f64,
    assumed_cogs: f64,
    total_income: f64,
    total_expenses: f64,
    estimated: bool,
    breakdown: Breakdown,
    is_net: bool,
}

impl Figures {
    fn present(
        &self,
        mut products: Vec<ProductProfit>,
        mut categories: Vec<CategoryTotal>,
        trend: Trend,
        totals: Totals,
        warnings: Vec<&'static str>,
    ) -> Presentation {
        categories.sort_by_key(|category| std::cmp::Reverse(category.cents));
        let of = &self.profits;
        let profit = if self.is_net { of.net_profit } else { of.gross_profit };
        let margin = ratio(profit, of.net_sales, 100.0);
        let assessments = self.assessments(profit, margin, &products, &categories);

        let mut contributions = IndexMap::<String, f64>::new();
        for product in &products {
            *contributions.entry(product.product.clone()).or_default() += product.gross_profit;
        }
        let mut contributions: Vec<_> = contributions.into_iter().collect();
        contributions.sort_by(|(_, a), (_, b)| largest_first(*a, *b));
        contributions.truncate(6);
        products.sort_by(|a, b| largest_first(a.gross_profit, b.gross_profit));

        let statement = self.statement();
        let is_composed =
            self.verified_cogs.min(self.assumed_cogs) >= 0.0 && self.verified_cogs + self.assumed_cogs > 0.0;
        let mut metrics = self.metrics();
        if !is_composed {
            for metric in &mut metrics {
                if metric.label == "Verified cost share" {
                    metric.value = None;
                }
            }
        }

        Presentation {
            kind: if self.is_net { "net" } else { "gross" },
            title: if self.is_net { "Net Profit" } else { "Gross Profit" },
            estimated: self.estimated,
            missing_costs: products.iter().any(|product| product.missing_cost),
            bridge: bridge(&statement),
            statement,
            metrics,
            assessments,
            trend,
            composition: if is_composed {
                vec![
                    ("Verified COGS", self.verified_cogs),
                    ("Assumed COGS", self.assumed_cogs),
                ]
            } else {
                Vec::new()
            },
            products,
            categories,
            contributions,
            profit,
            margin,
            totals,
            warnings,
        }
    }

    fn statement(&self) -> Vec<Line> {
        let of = &self.profits;
        let from = &self.breakdown;
        let line = |label, amount, formula: &str| Line {
            label,
            amount,
            formula: formula.to_owned(),
            kind: Kind::Line,
            deduction: false,
            components: Vec::new(),
        };
        let deduction = |label, amount: f64, formula: &str| Line {
            deduction: true,
            ..line(label, -amount, formula)
        };
        let detail = |label, amount: f64, formula: &str| Line {
            kind: Kind::Detail,
            ..deduction(label, amount, formula)
        };
        let total = |label, amount, formula: &str, kind, components: Vec<f64>| Line {
            kind,
            components,
            ..line(label, amount, formula)
        };

        let mut lines = vec![
            line(
                "Sales before discounts",
                from.gross_sales,
                "Pre-discount selling amounts where available; VAT excluded. Historical unitemized sales use their recorded net sales.",
            ),
            deduction(
                "Less: sales discounts",
                from.discounts,
                "All applicable discounts, including allocated invoice discounts, counted once.",
            ),
            deduction(
                "Less: sales returns",
                from.sales_returns,
                "Original net selling amounts reversed by returns dated in this period.",
            ),
            total(
                "Net Sales",
                of.net_sales,
                "Sales before discounts − Sales discounts − Sales returns",
                Kind::Subtotal,
                vec![from.gross_sales, -from.discounts, -from.sales_returns],
            ),
            Line {
                components: vec![-from.sold_cogs, from.returned_cogs],
                ..deduction(
                    if of.cogs < 0.0 {
                        "COGS — net return credit"
                    } else {
                        "Less: Cost of Goods Sold"
                    },
                    of.cogs,
                    &format!(
                        "Sold costs {} − saleable return cost reversals {} = {}",
                        amount(from.sold_cogs, false),
                        amount(from.returned_cogs, false),
                        amount(of.cogs, false)
                    ),
                )
            },
            detail(
                "Verified COGS",
                self.verified_cogs,
                "Included in COGS above. Captured original purchase costs, net of saleable returns.",
            ),
            detail(
                "Assumed COGS",
                self.assumed_cogs,
                "Included in COGS above, not deducted again. Missing costs use original net selling amounts.",
            ),
            total(
                "Gross Profit",
                of.gross_profit,
                "Net Sales − COGS",
                if self.is_net { Kind::Subtotal } else { Kind::Result },
                vec![of.net_sales, -of.cogs],
            ),
        ];
        if !self.is_net {
            return lines;
        }

        lines.extend([
            line(
                "Add: other operating income",
                of.other_operating_income,
                "Recorded operating income excluding POS sales and VAT.",
            ),
            deduction(
                "Less: operating expenses",
                of.operating_expenses,
                "Recorded operating expense entries; recurring templates are excluded.",
            ),
            total(
                "Operating Profit",
                of.operating_profit,
                "Gross Profit + Other operating income − Operating expenses",
                Kind::Subtotal,
                vec![of.gross_profit, of.other_operating_income, -of.operating_expenses],
            ),
            line(
                "Add: non-operating income",
                of.non_operating_income,
                "Recorded non-operating income for the selected period.",
            ),
            deduction(
                "Less: non-operating expenses",
                of.non_operating_expenses,
                "Recorded expenses classified as non-operating.",
            ),
            deduction(
                "Less: finance costs",
                of.finance_costs,
                "Recorded expenses classified as finance costs.",
            ),
            total(
                "Profit Before Tax",
                of.profit_before_tax,
                "Operating Profit + Non-operating income − Non-operating expenses − Finance costs",
                Kind::Subtotal,
                vec![
                    of.operating_profit,
                    of.non_operating_income,
                    -of.non_operating_expenses,
                    -of.finance_costs,
                ],
            ),
            deduction(
                "Less: income tax",
                of.income_tax,
                "Recorded income-tax entries; no tax liability is inferred.",
            ),
            total(
                "Net Profit",
                of.net_profit,
                "Profit Before Tax − Income tax",
                Kind::Result,
                vec![of.profit_before_tax, -of.income_tax],
            ),
        ]);

        lines
    }

    fn metrics(&self) -> Vec<Metric> {
        let of = &self.profits;
        let from = &self.breakdown;
        let percent = |label, numerator, denominator, formula| Metric {
            label,
            value: ratio(numerator, denominator, 100.0),
            numerator,
            denominator,
            formula,
            unit: "%",
        };

        let mut metrics = vec![
            percent(
                "Gross margin",
                of.gross_profit,
                of.net_sales,
                "Gross Profit ÷ Net Sales × 100",
            ),
            percent("Markup on cost", of.gross_profit, of.cogs, "Gross Profit ÷ COGS × 100"),
        ];
        if self.is_net {
            let covered = of.profit_before_tax + of.finance_costs;
            metrics.extend([
                percent(
                    "Net profit margin",
                    of.net_profit,
                    of.net_sales,
                    "Net Profit ÷ Net Sales × 100",
                ),
                percent(
                    "Operating margin",
                    of.operating_profit,
                    of.net_sales,
                    "Operating Profit ÷ Net Sales × 100",
                ),
                percent(
                    "Pre-tax margin",
                    of.profit_before_tax,
                    of.net_sales,
                    "Profit Before Tax ÷ Net Sales × 100",
                ),
                percent(
                    "Expense-to-income ratio",
                    self.total_expenses,
                    self.total_income,
                    "All recorded costs including COGS ÷ Total income × 100",
                ),
                percent(
                    "Operating expense ratio",
                    of.operating_expenses,
                    of.net_sales,
                    "Operating expenses ÷ Net Sales × 100",
                ),
                Metric {
                    label: "Finance-cost coverage",
                    value: ratio(covered, of.finance_costs, 1.0),
                    numerator: covered,
                    denominator: of.finance_costs,
                    formula: "(Profit Before Tax + Finance costs) ÷ Finance costs",
                    unit: "×",
                },
            ]);
        } else {
            metrics.extend([
                percent("COGS-to-sales ratio", of.cogs, of.net_sales, "COGS ÷ Net Sales × 100"),
                percent(
                    "Verified cost share",
                    self.verified_cogs,
                    of.cogs,
                    "Verified COGS ÷ Total COGS × 100",
                ),
                percent(
                    "Discount rate",
                    from.discounts,
                    from.gross_sales,
                    "Sales discounts ÷ Sales before discounts × 100",
                ),
                percent(
                    "Period return ratio",
                    from.sales_returns,
                    from.gross_sales - from.discounts,
                    "Period sales returns ÷ Period sales after discounts × 100",
                ),
            ]);
        }

        metrics
    }

    fn assessments(
        &self,
        profit: f64,
        margin: Option<f64>,
        products: &[ProductProfit],
        categories: &[CategoryTotal],
    ) -> Vec<Assessment> {
        let is_loss = profit < 0.0;
        let retained = match margin {
            None => "A retained-profit ratio is unavailable because net sales are zero or negative.".to_owned(),
            Some(margin) => format!(
                "For every 100 in net sales, this period {} {} after {}",
                if is_loss { "lost" } else { "retained" },
                php::number_format(margin.abs(), 2),
                if self.is_net {
                    "all recorded costs."
                } else {
                    "cost of goods sold."
                }
            ),
        };
        let mut assessments = vec![
            Assessment {
                label: if is_loss { "Recorded loss" } else { "Recorded profit" }.to_owned(),
                tone: if is_loss { "negative" } else { "positive" },
                text: retained,
            },
            if self.estimated {
                Assessment {
                    label: "Cost confidence: Estimated".to_owned(),
                    tone: "warning",
                    text:
                        "Resolve missing purchase costs or classifications before relying on final profit and ratios."
                            .to_owned(),
                }
            } else {
                Assessment {
                    label: "Purchase costs captured".to_owned(),
                    tone: "neutral",
                    text: "Purchase-cost snapshots are recorded. Completeness still depends on all income and expenses being entered."
                        .to_owned(),
                }
            },
        ];

        let losses: Vec<_> = products
            .iter()
            .map(|product| product.gross_profit)
            .filter(|profit| *profit < 0.0)
            .collect();
        if !losses.is_empty() {
            let lost = losses.iter().fold(0.0, |sum, loss| sum + loss);
            assessments.push(Assessment {
                label: format!("{} loss-making product groups", losses.len()),
                tone: "negative",
                text: format!(
                    "Together these product groups contributed {} in gross profit. Review their pricing, discounts and original costs.",
                    amount(lost, false)
                ),
            });
        }
        if self.is_net
            && let Some(largest) = categories.first()
        {
            assessments.push(Assessment {
                label: "Largest recorded expense".to_owned(),
                tone: "neutral",
                text: format!(
                    "{} accounts for {} of recorded expenses, excluding COGS.",
                    largest.name,
                    amount(largest.cents as f64 / 100.0, false)
                ),
            });
        }

        assessments
    }
}

fn largest_first(a: f64, b: f64) -> Ordering {
    b.abs().partial_cmp(&a.abs()).unwrap_or(Ordering::Equal)
}

/// The statement as a chart: each amount starts where the last one ended, and a total starts at zero.
fn bridge(statement: &[Line]) -> Vec<Step> {
    let mut balance = 0.0;

    statement
        .iter()
        .filter(|line| line.kind != Kind::Detail)
        .map(|line| {
            let is_total = matches!(line.kind, Kind::Subtotal | Kind::Result);
            let start = if is_total { 0.0 } else { balance };
            balance = if is_total { line.amount } else { balance + line.amount };

            Step {
                line: line.clone(),
                start,
                end: balance,
            }
        })
        .collect()
}

/// A period's sales, costs and profit, by day or month.
type Series = Vec<(String, [f64; 3])>;

/// The days between the first and the last with the empty ones added, or their months when they are
/// more than 90 days apart.
fn without_gaps(days: &Series) -> laravel::Result<Series> {
    let (Some((first, _)), Some((last, _))) = (days.first(), days.last()) else {
        return Ok(Vec::new());
    };
    let (first, last): (Date, Date) = (first.parse()?, last.parse()?);
    let is_monthly = first.until(last)?.get_days() > 90;

    let mut filled = BTreeMap::<String, [f64; 3]>::new();
    let mut day = first;
    while day <= last {
        let format = if is_monthly { "%Y-%m" } else { "%Y-%m-%d" };
        filled.insert(day.strftime(format).to_string(), [0.0; 3]);
        day = if is_monthly {
            day.checked_add(1.month())?.first_of_month()
        } else {
            day.tomorrow()?
        };
    }
    for (day, amounts) in days {
        let key = if is_monthly { &day[..7] } else { day.as_str() };
        let totals = filled.entry(key.to_owned()).or_default();
        for (total, amount) in totals.iter_mut().zip(amounts) {
            *total += amount;
        }
    }

    Ok(filled.into_iter().collect())
}

/// The points of a line chart that is 680 wide and 182 high.
fn trend(series: &Series, fields: [(&'static str, &'static str); 3]) -> Trend {
    let numbers = || series.iter().flat_map(|(_, amounts)| *amounts);
    let min = numbers().fold(0.0, f64::min);
    let max = numbers().fold(0.0, f64::max);
    let range = (max - min).max(1.0);
    let y = |value: f64| php::round(182.0 - ((value - min) / range * 158.0), 2);
    let count = series.len();
    let steps = count.saturating_sub(1).max(1) as f64;

    let datasets = fields
        .into_iter()
        .enumerate()
        .map(|(field_index, (field, label))| Dataset {
            label,
            field,
            points: series
                .iter()
                .enumerate()
                .map(|(index, (label, amounts))| Point {
                    x: if count == 1 {
                        340.0
                    } else {
                        php::round(62.0 + index as f64 * 548.0 / steps, 2)
                    },
                    y: y(amounts[field_index]),
                    value: amounts[field_index],
                    label: label.clone(),
                })
                .collect(),
        })
        .collect();
    let ticks = (0..=4)
        .map(|step| {
            let value = min + range * f64::from(step) / 4.0;

            Tick { y: y(value), value }
        })
        .collect();

    Trend {
        datasets,
        ticks,
        zero: y(0.0),
        count,
    }
}
