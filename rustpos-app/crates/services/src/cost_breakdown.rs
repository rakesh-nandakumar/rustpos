//! `App\Services\CostBreakdown`: how a received product's Cost Price came about, step by step,
//! from the figures saved on its GRN line:
//!
//! ```text
//! Supplier Price
//!   − unit and line discounts, in the order they were given
//!   − its share of the bill discounts
//!   = net price per unit paid for
//!   ÷ spread over every unit received, free goods included
//!   = Cost Price   (or the Cost Price entered, where the workspace allows it)
//!   + markup
//!   = Minimum Selling Price … Cashier Discount Limit … Selling Price
//! ```
//!
//! It only reads: `grn_discount_calculator` works the figures out.

use data::models::Branch;
use data::models::catalog::Product;
use data::models::inventory::{Grn, GrnItem};
use data::models::lookups::GrnStatus;
use data::services::grn_discount_calculator::FREE_GOODS_BILL;
use data::services::price_settings;
use data::support::pricing::price_levels::PriceLevels;
use data::support::{json as php_json, lazy, mixed, php, quantity};
use data::tenancy::Scoped;
use laravel::model::Relation;
use serde::Serialize;
use serde_json::Value;

use crate::unit_conversion_service;

/// One line of the calculation: its amount for the whole GRN line, and per unit.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Step {
    pub label: String,
    pub detail: Option<String>,
    pub line: Option<f64>,
    pub unit: Option<f64>,
    /// `start`, `minus`, `add`, `subtotal`, `adjust` or `total`.
    pub kind: &'static str,
}

#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Breakdown {
    pub steps: Vec<Step>,
    pub received: f64,
    pub free: f64,
    pub charged: f64,
    pub cost: Option<f64>,
    pub markup: Option<f64>,
    pub minimum: Option<f64>,
    pub minimum_entered: bool,
    pub limit: Option<f64>,
    pub selling: Option<f64>,
    pub margin: Option<f64>,
    pub margin_percent: Option<f64>,
}

/// A confirmed receipt of a product.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Receipt {
    pub grn_number: String,
    pub supplier: Option<String>,
    pub branch: Option<String>,
    pub date: Option<String>,
    pub quantity: String,
    pub breakdown: Breakdown,
}

/// The product's latest confirmed receipts in the branches that the user can see, newest first.
/// PHP's default `limit` is 5.
pub async fn recent_for(product: &Product, limit: u64) -> laravel::Result<Vec<Receipt>> {
    let branches = Branch::visible().await?;
    let items = GrnItem::scoped()
        .await?
        .filter(GrnItem::product_id.eq(product.id))
        .filter(GrnItem::grn.exists_where(Grn::visible().await? & Grn::grn_status_id.eq(GrnStatus::CONFIRMED as u16)))
        .with((
            GrnItem::grn.with((Grn::supplier, Grn::branch.query(move |query| query.filter(branches)))),
            GrnItem::product,
            GrnItem::unit,
        ))
        .order_by(GrnItem::id.desc())
        .limit(limit)
        .get()
        .await?;

    let mut receipts = Vec::with_capacity(items.len());
    for item in items {
        let grn = item.grn.as_ref();
        receipts.push(Receipt {
            grn_number: grn.map_or_else(String::new, |grn| grn.grn_number.clone()),
            supplier: grn.and_then(|grn| Some(grn.supplier.as_ref()?.name.clone())),
            branch: grn.and_then(|grn| Some(grn.branch.as_ref()?.name.clone())),
            date: grn.and_then(|grn| Some(grn.confirmed_at?.strftime("%d %b %Y").to_string())),
            quantity: quantity::format(php::float(item.quantity.clone()), item.unit.as_ref()),
            breakdown: for_item(&item).await?,
        });
    }

    Ok(receipts)
}

pub async fn for_item(item: &GrnItem) -> laravel::Result<Breakdown> {
    let product = lazy::one_with_trashed(item.product.try_loaded(), item.product_id).await?;
    let grn = lazy::one(item.grn.try_loaded(), item.grn_id).await?;

    let received = php::float(item.quantity.clone());
    let free = php::float(item.free_quantity.clone());
    // A Cost Price entered on its own covers every unit received already.
    let entered = mixed::decimal(&item.cost_override).filter(|_| item.batch_cost.is_none() && item.unit_cost.is_none());
    let charged = match entered {
        Some(_) => received,
        None => php::round(received - free, 4),
    };
    let steps = match entered {
        Some(cost) => vec![step(
            "Cost Price entered",
            Some("No Supplier Price was given, so there was nothing to calculate.".to_owned()),
            Some(cost * received),
            Some(cost),
            "total",
        )],
        None => calculated_steps(item, grn.as_ref(), received, free, charged),
    };

    let cost = base_cost(item, product.as_ref()).await?;
    let markup = mixed::decimal(&item.markup_percentage).or_else(|| {
        product
            .as_ref()
            .and_then(|product| mixed::decimal(&product.markup_percentage))
    });
    let minimum = mixed::decimal(&item.min_sale_price);
    let selling = mixed::decimal(&item.sale_price);
    let levels = PriceLevels::resolve(
        selling,
        cost,
        markup,
        mixed::decimal(&item.discount_limit_price),
        price_settings::cashier_discount_share().await?,
        minimum.filter(|_| item.min_sale_price_entered),
    );
    let margin = selling.zip(cost).map(|(selling, cost)| selling - cost);

    Ok(Breakdown {
        steps,
        received,
        free,
        charged,
        cost,
        markup,
        minimum: minimum.or_else(|| PriceLevels::minimum_price(cost, markup)),
        minimum_entered: item.min_sale_price_entered,
        limit: levels.limit,
        selling,
        margin: margin.map(|margin| php::round(margin, 2)),
        margin_percent: selling
            .zip(margin)
            .filter(|(selling, _)| *selling > 0.0)
            .map(|(selling, margin)| php::round(margin / selling * 100.0, 2)),
    })
}

fn calculated_steps(item: &GrnItem, grn: Option<&Grn>, received: f64, free: f64, charged: f64) -> Vec<Step> {
    let Some(price) = mixed::decimal(&item.batch_cost).or_else(|| mixed::decimal(&item.unit_cost)) else {
        return Vec::new();
    };
    let each = |amount: f64| (charged > 0.0).then(|| php::round(amount / charged, 6));

    let free_goods = if free > 0.0 {
        format!(" (plus {} free)", units(free))
    } else {
        String::new()
    };
    let mut steps = vec![step(
        "Supplier Price",
        Some(format!("{} charged{free_goods}", units(charged))),
        Some(php::round(price * charged, 2)),
        Some(price),
        "start",
    )];

    for row in rows(item.discounts.as_deref()) {
        let amount = mixed::float(&row["amount"]);
        let label = if scope(row) == "unit" {
            "Unit discount"
        } else {
            "Line discount"
        };
        steps.push(step(
            label,
            Some(discount_detail(row)),
            Some(-amount),
            each(-amount),
            "minus",
        ));
    }

    let bill_share = mixed::decimal(&item.bill_discount_total).unwrap_or(0.0);
    if bill_share > 0.0 {
        let detail = share_of(
            rows(grn.and_then(|grn| grn.discounts.as_deref())).filter_map(|row| {
                let eligible = row.get("eligible") != Some(&Value::Bool(false));
                eligible.then(|| filled_text(&row["label"]).unwrap_or_else(|| "Bill discount".to_owned()))
            }),
            true,
        );
        steps.push(step(
            "Bill discounts",
            Some(detail),
            Some(-bill_share),
            each(-bill_share),
            "minus",
        ));
    }

    let expense_share = php::float(item.expense_total.clone());
    if expense_share > 0.0 {
        let detail = share_of(
            rows(grn.and_then(|grn| grn.expenses.as_deref()))
                .map(|row| filled_text(&row["name"]).unwrap_or_else(|| "Expense".to_owned())),
            false,
        );
        steps.push(step(
            "Expenses",
            Some(detail),
            Some(expense_share),
            each(expense_share),
            "add",
        ));
    }

    let Some(net) = mixed::decimal(&item.net_total) else {
        return steps;
    };
    let calculated =
        mixed::decimal(&item.calculated_unit_cost).or_else(|| (received > 0.0).then(|| php::round(net / received, 6)));

    if charged > 0.0 && (steps.len() > 1 || free > 0.0) {
        steps.push(step(
            "Net price",
            Some("After every discount, per unit paid for".to_owned()),
            Some(net),
            each(net),
            "subtotal",
        ));
    }

    if let Some(calculated) = calculated {
        let difference = |otherwise: f64| {
            if charged > 0.0 {
                php::round(calculated - net / charged, 6)
            } else {
                otherwise
            }
        };
        if shares_whole_bill(item, grn) {
            let share = php::round(calculated * received, 2);
            steps.push(step(
                "Free goods across the bill",
                Some("The net bill is shared over every unit on it, free goods included".to_owned()),
                Some(php::round(share - net, 2)),
                Some(difference(calculated)),
                "adjust",
            ));
        } else if free > 0.0 {
            steps.push(step(
                "Free goods",
                Some(format!(
                    "Spread over {} received ({} charged + {} free)",
                    units(received),
                    units(charged),
                    units(free)
                )),
                Some(0.0),
                Some(difference(0.0)),
                "adjust",
            ));
        }
    }

    let cost_override = mixed::decimal(&item.cost_override);
    let (label, kind) = match cost_override {
        None => ("Cost Price", "total"),
        Some(_) => ("Calculated cost", "subtotal"),
    };
    let line = calculated.map(|calculated| php::round(calculated * received, 2));
    steps.push(step(label, None, line, calculated, kind));
    if let Some(cost) = cost_override {
        steps.push(step(
            "Cost Price entered",
            Some("Entered on the GRN in place of the calculated cost".to_owned()),
            Some(php::round(cost * received, 2)),
            Some(cost),
            "total",
        ));
    }

    steps
}

/// The line's final cost per base unit, which its stock is valued at.
async fn base_cost(item: &GrnItem, product: Option<&Product>) -> laravel::Result<Option<f64>> {
    let Some(cost) = mixed::decimal(&item.effective_unit_cost) else {
        return Ok(None);
    };
    let factor = match (product, item.unit_id) {
        (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(product, unit_id, 1.0).await?,
        _ => 1.0,
    };

    Ok((factor > 0.0).then(|| php::round(cost / factor, 6)))
}

/// Whether the line's cost includes free goods from elsewhere on the bill.
fn shares_whole_bill(item: &GrnItem, grn: Option<&Grn>) -> bool {
    let costs = mixed::decimal(&item.calculated_unit_cost).zip(mixed::decimal(&item.net_total));

    grn.is_some_and(|grn| grn.free_goods_allocation.as_deref() == Some(FREE_GOODS_BILL))
        && costs.is_some_and(|(calculated, net)| {
            (php::round(calculated * php::float(item.quantity.clone()), 2) - net).abs() >= 0.01
        })
}

fn discount_detail(row: &Value) -> String {
    let value = mixed::float(&row["value"]);
    let text = if row["type"] == "percentage" {
        let basis = mixed::float(&row["basis"]);

        format!("{}% of {}", units(value), php::number_format(basis, 2))
    } else {
        let per = if scope(row) == "unit" {
            " a unit"
        } else {
            " off the line"
        };

        format!("{}{per}", php::number_format(value, 2))
    };

    match filled_text(&row["label"]) {
        Some(label) => format!("{label} — {text}"),
        None => text,
    }
}

/// `$row['scope'] ?? 'line'`.
fn scope(row: &Value) -> &str {
    row["scope"].as_str().unwrap_or("line")
}

fn share_of(names: impl Iterator<Item = String>, once: bool) -> String {
    let mut listed: Vec<String> = Vec::new();
    for name in names {
        if !once || !listed.contains(&name) {
            listed.push(name);
        }
    }

    if listed.is_empty() {
        "This line's share".to_owned()
    } else {
        format!("This line's share of: {}", listed.join(", "))
    }
}

fn rows(json: Option<&Value>) -> impl Iterator<Item = &Value> {
    json.and_then(php_json::values).unwrap_or_default().into_iter()
}

fn filled_text(value: &Value) -> Option<String> {
    (!mixed::blank(value)).then(|| mixed::text(value))
}

/// Such as `1,234.5`.
fn units(value: f64) -> String {
    let text = php::number_format(value, 4);

    text.trim_end_matches('0').trim_end_matches('.').to_owned()
}

fn step(label: &str, detail: Option<String>, line: Option<f64>, unit: Option<f64>, kind: &'static str) -> Step {
    Step {
        label: label.to_owned(),
        detail,
        line,
        unit,
        kind,
    }
}
