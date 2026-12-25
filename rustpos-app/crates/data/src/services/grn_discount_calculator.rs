//! `App\Services\GrnDiscountCalculator`: what a GRN's lines cost after discounts, free goods and
//! expenses, in the units of the document. Every step rounds to cents.
//!
//! The order never changes: the Supplier Price, the line's discounts, the discounts on the whole
//! bill, and then the free goods, by spreading what is left over every unit received.
//!
//! It's in this crate because the tenant's settings name the free goods methods.

use serde::Serialize;
use serde_json::{Value, json};

use crate::support::json::{numeric, values};
use crate::support::{exceptions, php};

/// Each item's free units lower that item's own cost.
pub const FREE_GOODS_ITEM: &str = "item";

/// The saving from free goods is spread over every unit of the bill.
pub const FREE_GOODS_BILL: &str = "bill";

const MAX_QUANTITY: f64 = 99_999_999.9999;
const MAX_MONEY: f64 = 9_999_999_999.99;
const MAX_AMOUNT: f64 = 9e15;

/// Turns any stored value into one of the two methods.
pub fn free_goods_method(method: Option<&str>) -> &'static str {
    if method == Some(FREE_GOODS_BILL) {
        FREE_GOODS_BILL
    } else {
        FREE_GOODS_ITEM
    }
}

/// PHP's result array.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Calculation {
    pub items: Vec<Item>,
    pub header: Header,
}

/// A line's amounts. The totals that are `Option`s are `None` when the line has no price.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Item {
    pub quantity: f64,
    pub unit_cost: Option<f64>,
    pub batch_cost: Option<f64>,
    pub cost_override: Option<f64>,
    pub free_quantity: f64,
    pub discounts: Vec<Value>,
    pub gross_total: Option<f64>,
    pub free_discount_total: Option<f64>,
    pub line_discount_total: Option<f64>,
    pub bill_discount_total: f64,
    /// 0 for a line without a price: PHP adds the expenses to its null.
    pub net_total: f64,
    pub expense_total: f64,
    pub calculated_unit_cost: f64,
    pub cost_total: f64,
    pub effective_unit_cost: f64,
}

/// The whole bill. `gross_total`, `net_total` and `total_cost` are `None` when a line has no price.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct Header {
    pub discounts: Vec<Value>,
    pub expenses: Value,
    pub gross_total: Option<f64>,
    pub free_discount_total: f64,
    pub line_discount_total: f64,
    pub bill_discount_total: f64,
    pub expense_total: f64,
    pub net_total: Option<f64>,
    pub total_cost: Option<f64>,
    pub free_goods_allocation: &'static str,
}

/// A discount as entered, with its numbers checked.
struct Discount {
    label: String,
    is_percentage: bool,
    value: f64,
    scope: Option<String>,
    minimum_amount: Option<f64>,
    minimum_quantity: Option<f64>,
}

/// A line while the discounts are taken off.
struct Priced {
    item: Item,
    net_total: Option<f64>,
    weight: f64,
}

/// `lines`, `discounts` and `expenses` are what the form sent, or the stored rows.
pub fn calculate(
    lines: &[Value],
    discounts: &Value,
    free_goods: Option<&str>,
    expenses: &Value,
) -> laravel::Result<Calculation> {
    let method = free_goods_method(free_goods);
    if lines.is_empty() {
        return Err(exceptions::invalid("items", "Add at least one received item."));
    }

    let mut priced = Vec::with_capacity(lines.len());
    let mut quantity = 0.0;
    let mut is_complete = true;
    let mut has_free = false;
    for (index, line) in lines.iter().enumerate() {
        let line = price_line(index, line)?;
        let is_entered = line.item.unit_cost.is_none() && line.item.batch_cost.is_none();
        has_free = has_free || (line.net_total.is_none() || !is_entered) && line.item.free_quantity > 0.0;
        quantity += line.item.quantity;
        is_complete = is_complete && line.net_total.is_some();
        priced.push(line);
    }

    let rows = discount_rows(discounts, "discounts", false)?;
    if !is_complete && !rows.is_empty() {
        return Err(exceptions::invalid(
            "discounts",
            "Enter supplier prices for every item before adding bill discounts.",
        ));
    }
    let subtotal = php::round(priced.iter().filter_map(|line| line.net_total).sum(), 2);
    if subtotal > MAX_AMOUNT {
        return Err(exceptions::invalid(
            "items",
            "The resulting receipt amount is too large.",
        ));
    }

    let (discounts, remaining) = take_bill_discounts(&mut priced, rows, subtotal, php::round(quantity, 4))?;
    let expense_total = total_expenses(expenses)?;
    add_expenses(&mut priced, expense_total, is_complete);

    // Only now are the free goods spread, once every discount is off the bill.
    let weights: Vec<f64> = priced.iter().map(|line| line.weight).collect();
    let spreads_bill = method == FREE_GOODS_BILL && is_complete && has_free && weights.iter().sum::<f64>() > 0.0;
    let shares = spreads_bill.then(|| allocate(remaining, &weights));
    let items: Vec<Item> = priced
        .into_iter()
        .enumerate()
        .map(|(index, Priced { mut item, .. })| {
            let total = shares.as_ref().map_or(item.net_total, |shares| shares[index]);
            item.calculated_unit_cost = php::round(total / item.quantity, 6);
            item.cost_total = item
                .cost_override
                .map_or(total, |cost| php::round(cost * item.quantity, 6));
            item.effective_unit_cost = item.cost_override.unwrap_or(item.calculated_unit_cost);

            item
        })
        .collect();

    let sum = |amount: fn(&Item) -> Option<f64>| php::round(items.iter().filter_map(amount).sum(), 2);
    let net_total = is_complete.then(|| php::round(remaining + expense_total, 2));
    let header = Header {
        discounts,
        expenses: expenses.clone(),
        gross_total: is_complete.then(|| sum(|item| item.gross_total)),
        free_discount_total: sum(|item| item.free_discount_total),
        line_discount_total: sum(|item| item.line_discount_total),
        bill_discount_total: php::round(subtotal - remaining, 2),
        expense_total,
        net_total,
        total_cost: net_total,
        free_goods_allocation: method,
    };

    Ok(Calculation { items, header })
}

fn price_line(index: usize, line: &Value) -> laravel::Result<Priced> {
    let path = format!("items.{index}");
    let on = |field: &str| format!("{path}.{field}");
    let optional = |field: &str, places: i32| match given(line, field) {
        Some(value) => number(value, &on(field), MAX_MONEY, places).map(Some),
        None => Ok(None),
    };

    let quantity = number(
        line.get("quantity").unwrap_or(&Value::Null),
        &on("quantity"),
        MAX_QUANTITY,
        4,
    )?;
    if quantity <= 0.0 {
        return Err(exceptions::invalid(
            on("quantity"),
            "Received quantity must be greater than zero.",
        ));
    }
    let free = match given(line, "free_quantity") {
        Some(free) => number(free, &on("free_quantity"), quantity, 4)?,
        None => 0.0,
    };
    let unit_cost = optional("unit_cost", 2)?;
    let batch_cost = optional("batch_cost", 2)?;
    let cost_override = optional("cost_override", 6)?;

    // A Cost Price entered on its own already covers every unit received, free ones included.
    let supplier_price = batch_cost.or(unit_cost);
    let is_entered = supplier_price.is_none() && cost_override.is_some();
    let rows = discount_rows(line.get("discounts").unwrap_or(&Value::Null), &on("discounts"), true)?;
    if supplier_price.is_none() && !rows.is_empty() {
        return Err(exceptions::invalid(
            on("unit_cost"),
            "Enter a supplier price before adding discounts.",
        ));
    }

    let mut item = Item {
        quantity,
        unit_cost,
        batch_cost,
        cost_override,
        free_quantity: free,
        discounts: Vec::with_capacity(rows.len()),
        gross_total: None,
        free_discount_total: None,
        line_discount_total: None,
        bill_discount_total: 0.0,
        net_total: 0.0,
        expense_total: 0.0,
        calculated_unit_cost: 0.0,
        cost_total: 0.0,
        effective_unit_cost: 0.0,
    };
    let Some(cost) = supplier_price.or(cost_override) else {
        return Ok(Priced {
            item,
            net_total: None,
            weight: 0.0,
        });
    };

    let gross = php::round(quantity * cost, 2);
    if gross > MAX_AMOUNT {
        return Err(exceptions::invalid(
            on("unit_cost"),
            "The resulting receipt amount is too large.",
        ));
    }
    let free_amount = if is_entered { 0.0 } else { php::round(free * cost, 2) };
    let before = php::round(gross - free_amount, 2);
    let mut remaining = before;
    for (key, row) in rows.into_iter().enumerate() {
        let amount = if row.is_percentage {
            php::round(remaining * row.value / 100.0, 2)
        } else if row.scope.as_deref() == Some("unit") {
            php::round(row.value * (quantity - free), 2)
        } else {
            php::round(row.value, 2)
        };
        check_amount(amount, remaining, &format!("{path}.discounts.{key}.value"))?;
        item.discounts.push(json!({
            "label": row.label,
            "type": row.kind(),
            "value": row.value,
            "scope": row.scope,
            "basis": remaining,
            "amount": amount,
        }));
        remaining = php::round(remaining - amount, 2);
    }

    // What every unit received is worth at the price after the line's discounts.
    let charged = if is_entered {
        quantity
    } else {
        php::round(quantity - free, 4)
    };
    let weight = if charged > 0.0 {
        remaining * quantity / charged
    } else {
        gross
    };
    item.gross_total = Some(gross);
    item.free_discount_total = Some(free_amount);
    item.line_discount_total = Some(php::round(before - remaining, 2));

    Ok(Priced {
        item,
        net_total: Some(remaining),
        weight,
    })
}

/// Takes the discounts on the whole bill off its lines, and returns their rows and what is left.
///
/// The thresholds look at the bill before these discounts, and at everything received.
fn take_bill_discounts(
    lines: &mut [Priced],
    rows: Vec<Discount>,
    subtotal: f64,
    quantity: f64,
) -> laravel::Result<(Vec<Value>, f64)> {
    let mut remaining = subtotal;
    let mut discounts = Vec::with_capacity(rows.len());
    for (key, row) in rows.into_iter().enumerate() {
        let is_eligible =
            subtotal >= row.minimum_amount.unwrap_or(0.0) && quantity >= row.minimum_quantity.unwrap_or(0.0);
        let amount = if !is_eligible {
            0.0
        } else if row.is_percentage {
            php::round(remaining * row.value / 100.0, 2)
        } else {
            row.value
        };
        check_amount(amount, remaining, &format!("discounts.{key}.value"))?;
        discounts.push(json!({
            "label": row.label,
            "type": row.kind(),
            "value": row.value,
            "minimum_amount": row.minimum_amount,
            "minimum_quantity": row.minimum_quantity,
            "eligible": is_eligible,
            "basis": remaining,
            "amount": amount,
        }));

        let shares = allocate(amount, &net_totals(lines));
        for (line, share) in lines.iter_mut().zip(shares) {
            line.item.bill_discount_total = php::round(line.item.bill_discount_total + share, 2);
            line.net_total = line.net_total.map(|total| php::round(total - share, 2));
        }
        remaining = php::round(remaining - amount, 2);
    }

    Ok((discounts, remaining))
}

fn total_expenses(expenses: &Value) -> laravel::Result<f64> {
    let rows: Vec<(String, &Value)> = match expenses {
        Value::Array(rows) => rows
            .iter()
            .enumerate()
            .map(|(key, row)| (key.to_string(), row))
            .collect(),
        Value::Object(rows) => rows.iter().map(|(key, row)| (key.clone(), row)).collect(),
        _ => Vec::new(),
    };

    let mut total = 0.0;
    for (key, row) in rows {
        let path = format!("expenses.{key}.amount");
        let Some(amount) = row.get("amount").and_then(numeric) else {
            return Err(exceptions::invalid(path, "Enter a valid expense amount."));
        };
        let amount = php::round(amount, 2);
        if amount < 0.0 {
            return Err(exceptions::invalid(path, "Expense amount cannot be negative."));
        }
        total += amount;
    }

    Ok(total)
}

fn add_expenses(lines: &mut [Priced], total: f64, is_complete: bool) {
    let shares = (total > 0.0 && is_complete).then(|| allocate(total, &net_totals(lines)));
    for (index, line) in lines.iter_mut().enumerate() {
        line.item.expense_total = shares.as_ref().map_or(0.0, |shares| shares[index]);
        line.item.net_total = php::round(line.net_total.unwrap_or(0.0) + line.item.expense_total, 2);
    }
}

fn net_totals(lines: &[Priced]) -> Vec<f64> {
    lines.iter().map(|line| line.net_total.unwrap_or(0.0)).collect()
}

impl Discount {
    fn kind(&self) -> &'static str {
        if self.is_percentage { "percentage" } else { "fixed" }
    }
}

fn discount_rows(rows: &Value, path: &str, is_line: bool) -> laravel::Result<Vec<Discount>> {
    if rows.is_null() {
        return Ok(Vec::new());
    }
    let Some(rows) = values(rows) else {
        return Err(exceptions::invalid(path, "Discounts must be a list."));
    };

    rows.into_iter()
        .enumerate()
        .map(|(index, row)| discount_row(row, &format!("{path}.{index}"), is_line))
        .collect()
}

fn discount_row(row: &Value, path: &str, is_line: bool) -> laravel::Result<Discount> {
    let is_percentage = match row.get("type").and_then(Value::as_str) {
        Some("percentage") => true,
        Some("fixed") => false,
        _ => {
            return Err(exceptions::invalid(
                format!("{path}.type"),
                "Choose a fixed amount or a percentage.",
            ));
        }
    };
    let label = match row.get("label") {
        None | Some(Value::Null) => "",
        Some(Value::String(label)) if label.chars().count() <= 100 => label,
        _ => {
            return Err(exceptions::invalid(
                format!("{path}.label"),
                "Discount description must be at most 100 characters.",
            ));
        }
    };
    let (max, places) = if is_percentage { (100.0, 4) } else { (MAX_AMOUNT, 2) };
    let value = number(
        row.get("value").unwrap_or(&Value::Null),
        &format!("{path}.value"),
        max,
        places,
    )?;

    let mut discount = Discount {
        label: php::trim(label).to_owned(),
        is_percentage,
        value,
        scope: None,
        minimum_amount: None,
        minimum_quantity: None,
    };
    if is_line {
        discount.scope = match row.get("scope").and_then(Value::as_str) {
            Some(scope @ ("unit" | "line")) => Some(scope.to_owned()),
            _ => {
                return Err(exceptions::invalid(
                    format!("{path}.scope"),
                    "Choose per charged unit or whole line.",
                ));
            }
        };
    } else {
        let minimum = |field: &str, places: i32| match given(row, field) {
            Some(value) => number(value, &format!("{path}.{field}"), MAX_AMOUNT, places).map(Some),
            None => Ok(None),
        };
        discount.minimum_amount = minimum("minimum_amount", 2)?;
        discount.minimum_quantity = minimum("minimum_quantity", 4)?;
    }

    Ok(discount)
}

/// Shares an amount out to the cent: everyone gets the whole cents of their part, and the cents
/// that are left go to the largest remainders, the first of equals first.
fn allocate(amount: f64, balances: &[f64]) -> Vec<f64> {
    let total: f64 = balances.iter().sum();
    let mut shares = vec![0.0; balances.len()];
    if amount <= 0.0 || total <= 0.0 {
        return shares;
    }

    let cents = php::round(amount * 100.0, 0) as i64;
    let mut allocated = 0;
    let mut fractions = Vec::with_capacity(balances.len());
    for (index, balance) in balances.iter().enumerate() {
        let exact = cents as f64 * balance / total;
        let whole = exact.floor() as i64;
        shares[index] = whole as f64 / 100.0;
        allocated += whole;
        fractions.push((index, exact - whole as f64));
    }
    fractions.sort_by(|a, b| b.1.total_cmp(&a.1));
    for (index, _) in fractions {
        if allocated >= cents {
            break;
        }
        shares[index] = php::round(shares[index] + 0.01, 2);
        allocated += 1;
    }

    shares
}

/// The value of a field, unless it's missing, null or an empty text.
fn given<'a>(row: &'a Value, field: &str) -> Option<&'a Value> {
    row.get(field).filter(|value| !value.is_null() && *value != "")
}

fn number(value: &Value, path: &str, max: f64, places: i32) -> laravel::Result<f64> {
    numeric(value)
        .filter(|value| value.is_finite() && (0.0..=max).contains(value))
        .map(|value| php::round(value, places))
        .ok_or_else(|| {
            let max = php::float_to_string(max);

            exceptions::invalid(path, format!("Enter a number between 0 and {max}."))
        })
}

fn check_amount(amount: f64, remaining: f64, path: &str) -> laravel::Result<()> {
    if amount > remaining {
        return Err(exceptions::invalid(
            path,
            "Discount cannot exceed the remaining amount.",
        ));
    }

    Ok(())
}
