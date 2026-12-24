//! `App\Services\GrnPrnCreditService`: pays a GRN with the credit of purchase returns (PRNs), by the
//! products that were returned.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::model::{Relation, create, update};
use serde::Serialize;
use serde_json::{Value, json};

use crate::models::catalog::Product;
use crate::models::inventory::{Grn, GrnPrnCredit, GrnPrnCreditItem, ReturnGrn, ReturnGrnItem};
use crate::models::lookups::{ReturnGrnStatus, UnitOfMeasure};
use crate::stock_columns::price;
use crate::support::json::{numeric, truthy, values};
use crate::support::{clock, exceptions, mixed, php, serial_input};
use crate::tenancy::{Scoped, context};

/// A purchase return with credit left.
#[derive(Clone, Debug)]
pub struct AvailableCredit {
    pub prn: ReturnGrn,
    /// The credit that confirmed GRNs already use: PHP's `used_credit`.
    pub used_credit: f64,
}

/// A returned product, and how much of its credit can still be used.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct SelectionItem {
    pub return_grn_item_id: u64,
    pub product: String,
    pub unit: String,
    pub unit_cost: f64,
    pub returned_quantity: f64,
    pub line_cents: i64,
    pub used: i64,
    pub used_cents: i64,
    pub available: i64,
    pub quantity: i64,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub amount: Option<f64>,
}

/// The credits that [`apply`] reserved.
#[derive(Clone, Debug, Default)]
pub struct Applied {
    pub cents: i64,
    /// What to store on the GRN, or `None` when it uses no credit.
    pub details: Option<Value>,
}

/// The returns whose credit a GRN of this supplier and branch can use, oldest first.
pub async fn available(supplier_id: u64, branch_id: u64) -> laravel::Result<Vec<AvailableCredit>> {
    assert_branch(branch_id).await?;

    let mut credits = Vec::new();
    for prn in creditable(supplier_id, branch_id).await? {
        let used = unreleased(&prn).await?;
        let used_credit = total(&used);
        if has_legacy(&used).await? || available_cents(&prn, used_credit) <= 0 {
            continue;
        }
        let items = selection_items(&prn).await?;
        if items.iter().any(|item| item.available > 0 && item.unit_cost > 0.0) {
            credits.push(AvailableCredit { prn, used_credit });
        }
    }

    Ok(credits)
}

pub fn available_cents(prn: &ReturnGrn, used_credit: f64) -> i64 {
    cents(php::float(prn.total_cost.clone())) - cents(used_credit)
}

/// Whether a return still has credit that older versions took as an amount, without naming products.
pub async fn has_legacy_credit(supplier_id: u64, branch_id: u64) -> laravel::Result<bool> {
    assert_branch(branch_id).await?;

    for prn in creditable(supplier_id, branch_id).await? {
        let used = unreleased(&prn).await?;
        if has_legacy(&used).await? && available_cents(&prn, total(&used)) > 0 {
            return Ok(true);
        }
    }

    Ok(false)
}

/// The products of a return, with what each is worth.
///
/// Their cents add up to the return's total: the cents lost in rounding down go to the lines that
/// lost the most.
pub async fn selection_items(prn: &ReturnGrn) -> laravel::Result<Vec<SelectionItem>> {
    let items = ReturnGrnItem::scoped()
        .await?
        .filter(ReturnGrnItem::return_grn_id.eq(prn.id))
        .with((ReturnGrnItem::product, ReturnGrnItem::unit))
        .order_by(ReturnGrnItem::id.asc())
        .get()
        .await?;
    let used = used_by_item(&items).await?;

    let mut line_cents = Vec::with_capacity(items.len());
    let mut remainders = Vec::with_capacity(items.len());
    for (index, item) in items.iter().enumerate() {
        let exact = php::float(item.quantity.clone()) * mixed::decimal(&item.unit_cost).unwrap_or(0.0) * 100.0;
        let whole = (exact + 0.000_000_1).floor();
        line_cents.push(whole as i64);
        remainders.push((index, exact - whole));
    }
    if !items.is_empty() {
        let missing = cents(php::float(prn.total_cost.clone())) - line_cents.iter().sum::<i64>();
        if missing < 0 || missing > items.len() as i64 {
            return Err(refused(format!(
                "PRN {} has inconsistent product values and needs review.",
                prn.return_grn_number
            )));
        }
        // The sort is stable, so equal remainders keep the order of the ids.
        remainders.sort_by(|a, b| b.1.total_cmp(&a.1));
        for (index, _) in remainders.into_iter().take(missing as usize) {
            line_cents[index] += 1;
        }
    }

    Ok(items
        .iter()
        .zip(line_cents)
        .map(|(item, line_cents)| {
            let (used, used_amount) = used.get(&item.id).copied().unwrap_or_default();
            let quantity = php::float(item.quantity.clone());
            let product: Option<&Product> = item.product.as_ref();
            let unit: Option<&UnitOfMeasure> = item.unit.as_ref();

            SelectionItem {
                return_grn_item_id: item.id,
                product: product.map_or_else(|| "Product unavailable".to_owned(), |product| product.name.clone()),
                unit: unit.map_or_else(|| "unit".to_owned(), |unit| unit.name.clone()),
                unit_cost: mixed::decimal(&item.unit_cost).unwrap_or(0.0),
                returned_quantity: quantity,
                line_cents,
                used,
                used_cents: cents(used_amount),
                available: (quantity.floor() as i64 - used).max(0),
                quantity: 0,
                amount: None,
            }
        })
        .collect())
}

/// How many units of each line, and how much money, GRNs already use.
async fn used_by_item(items: &[ReturnGrnItem]) -> laravel::Result<HashMap<u64, (i64, f64)>> {
    let ids: Vec<u64> = items.iter().map(|item| item.id).collect();
    let unreleased = GrnPrnCredit::visible().await? & GrnPrnCredit::released_at.is_null();
    let taken = GrnPrnCreditItem::scoped()
        .await?
        .filter(GrnPrnCreditItem::return_grn_item_id.is_in(ids))
        .filter(GrnPrnCreditItem::credit.exists_where(unreleased))
        .get()
        .await?;

    let mut used: HashMap<u64, (i64, f64)> = HashMap::new();
    for item in taken {
        let (quantity, amount) = used.entry(item.return_grn_item_id).or_default();
        *quantity += i64::from(item.quantity);
        *amount += php::float(item.amount);
    }

    Ok(used)
}

/// What the chosen quantities are worth. It skips an item that isn't valid, since the form asks
/// while somebody is still typing.
pub fn preview_amount(items: &[Value]) -> f64 {
    let cents: i64 = items
        .iter()
        .filter_map(|item| {
            let quantity = numeric(&item["quantity"]).filter(|quantity| quantity.trunc() == *quantity)?;
            let returned = Some(mixed::float(&item["returned_quantity"])).filter(|returned| *returned > 0.0)?;

            Some(credit_cents(
                (quantity as i64).max(0),
                serial_input::int(&item["used"]),
                serial_input::int(&item["used_cents"]),
                serial_input::int(&item["line_cents"]),
                returned,
            ))
        })
        .sum();

    cents as f64 / 100.0
}

/// The line's value up to and including these units, less what was used of it before. The last unit
/// so takes whatever cents are left.
fn credit_cents(quantity: i64, used: i64, used_cents: i64, line_cents: i64, returned: f64) -> i64 {
    if quantity <= 0 {
        return 0;
    }

    php::round((used + quantity) as f64 * line_cents as f64 / returned, 0) as i64 - used_cents
}

/// The credits to show for a GRN: the applied ones once it's confirmed, and the chosen ones before.
pub async fn display_details(grn: &Grn) -> laravel::Result<Vec<Value>> {
    if grn.confirmed_at.is_some() {
        return applied_credits(grn).await;
    }

    let details = grn.prn_credit_details.as_ref().and_then(|details| values(&details.0));
    let mut credits = Vec::new();
    for row in details.unwrap_or_default() {
        let prn = match mixed::id(&row["return_grn_id"]) {
            Some(id) => ReturnGrn::scoped().await?.find(id).await?,
            None => None,
        };
        let products = match &prn {
            Some(prn) => product_names(prn.id).await?,
            None => HashMap::new(),
        };
        let items: Vec<Value> = values(&row["items"])
            .unwrap_or_default()
            .into_iter()
            .filter(|item| item.is_object() && serial_input::int(&item["quantity"]) > 0)
            .map(|item| {
                let product = mixed::id(&item["return_grn_item_id"]).and_then(|id| products.get(&id));

                json!({
                    "product": product.map_or("Product unavailable", String::as_str),
                    "quantity": serial_input::int(&item["quantity"]),
                    "amount": preview_amount(std::slice::from_ref(item)),
                })
            })
            .collect();
        credits.push(json!({
            "reference": prn.map_or_else(|| "PRN unavailable".to_owned(), |prn| prn.return_grn_number),
            "amount": mixed::float(&row["amount"]),
            "status": "Not applied",
            "items": items,
        }));
    }

    Ok(credits)
}

async fn applied_credits(grn: &Grn) -> laravel::Result<Vec<Value>> {
    let visible = ReturnGrn::visible().await?;
    let credits = GrnPrnCredit::scoped()
        .await?
        .filter(GrnPrnCredit::grn_id.eq(grn.id))
        .with((
            GrnPrnCredit::return_grn.query(move |prns| prns.filter(visible)),
            GrnPrnCredit::items.with(GrnPrnCreditItem::return_grn_item.with(ReturnGrnItem::product)),
        ))
        .order_by(GrnPrnCredit::id.asc())
        .get()
        .await?;

    Ok(credits
        .iter()
        .map(|credit| {
            let prn = credit.return_grn.as_ref();
            let items: Vec<Value> = credit
                .items
                .iter()
                .map(|item| {
                    let product = item.return_grn_item.as_ref().and_then(|line| line.product.as_ref());

                    json!({
                        "product": product.map_or("Product unavailable", |product| &product.name),
                        "quantity": item.quantity,
                        "amount": php::float(item.amount.clone()),
                    })
                })
                .collect();

            json!({
                "reference": prn.map_or("PRN unavailable", |prn| &prn.return_grn_number),
                "amount": php::float(credit.amount.clone()),
                "status": if credit.released_at.is_some() { "Released" } else { "Applied" },
                "items": items,
            })
        })
        .collect())
}

/// The names of a return's products, by the id of their line.
async fn product_names(prn_id: u64) -> laravel::Result<HashMap<u64, String>> {
    let items = ReturnGrnItem::scoped()
        .await?
        .filter(ReturnGrnItem::return_grn_id.eq(prn_id))
        .with(ReturnGrnItem::product)
        .get()
        .await?;

    Ok(items
        .iter()
        .filter_map(|item| Some((item.id, item.product.as_ref()?.name.clone())))
        .collect())
}

/// Reserves the credits that a GRN chose. Call it in the transaction that confirms the GRN, with the
/// GRN's final totals.
pub async fn apply(grn: &Grn) -> laravel::Result<Applied> {
    let details = grn
        .prn_credit_details
        .as_ref()
        .map_or(&Value::Null, |details| &details.0);
    if !truthy(details) {
        return Ok(Applied::default());
    }
    let branch_id = grn.branch_id.unwrap_or_default();
    let supplier_id = match grn.supplier_id {
        Some(supplier_id) if context::current().can_access_branch(branch_id).await? => supplier_id,
        _ => {
            return Err(refused(
                "A supplier and accessible branch are required for PRN credits.",
            ));
        }
    };

    // The returns are locked by id, so that two GRNs never wait for each other.
    let mut selected: BTreeMap<u64, Vec<&Value>> = BTreeMap::new();
    for row in values(details).unwrap_or_default() {
        let (Some(id), Some(rows)) = (numeric(&row["return_grn_id"]), values(&row["items"])) else {
            return Err(refused("Select the PRN again and choose whole product quantities."));
        };
        if id < 1.0 || selected.insert(id as u64, rows).is_some() {
            return Err(refused("Each PRN can only be selected once."));
        }
    }

    let mut total_cents = 0;
    let mut normalized = Vec::with_capacity(selected.len());
    for (id, rows) in selected {
        let prn = ReturnGrn::everywhere()
            .await?
            .filter(ReturnGrn::branch_id.eq(branch_id))
            .filter(ReturnGrn::supplier_id.eq(supplier_id))
            .lock_for_update()
            .find(id)
            .await?;
        let Some(prn) = prn.filter(|prn| prn.is_confirmed() && prn.credit_eligible) else {
            return Err(refused(
                "A selected PRN is no longer available for this supplier and branch.",
            ));
        };
        let used = GrnPrnCredit::scoped()
            .await?
            .filter(GrnPrnCredit::return_grn_id.eq(prn.id))
            .filter(GrnPrnCredit::released_at.is_null())
            .lock_for_update()
            .get()
            .await?;
        if has_legacy(&used).await? {
            return Err(refused(format!(
                "PRN {} has an earlier amount-based allocation and cannot be allocated by product.",
                prn.return_grn_number
            )));
        }

        let chosen = choose(&prn, &rows).await?;
        let cents: i64 = chosen.iter().map(|(_, cents)| cents).sum();
        if cents > available_cents(&prn, total(&used)) {
            return Err(refused(format!(
                "PRN {} no longer has enough credit available.",
                prn.return_grn_number
            )));
        }
        total_cents += cents;
        if total_cents > grn.supplier_payable_cents() {
            return Err(refused(
                "PRN credits cannot exceed the GRN amount after supplier adjustment.",
            ));
        }

        let credit = create!(GrnPrnCredit {
            grn_id: grn.id,
            return_grn_id: id,
            amount: price(cents as f64 / 100.0)?,
        })
        .await?;
        for (item, cents) in &chosen {
            create!(GrnPrnCreditItem {
                grn_prn_credit_id: credit.id,
                return_grn_item_id: item.return_grn_item_id,
                quantity: item.quantity as u32,
                amount: price(*cents as f64 / 100.0)?,
            })
            .await?;
        }
        let items: Vec<SelectionItem> = chosen.into_iter().map(|(item, _)| item).collect();
        normalized.push(json!({ "return_grn_id": id, "amount": cents as f64 / 100.0, "items": items }));
    }

    Ok(Applied {
        cents: total_cents,
        details: Some(normalized.into()),
    })
}

/// The products chosen on one return, each with its credit in cents.
async fn choose(prn: &ReturnGrn, rows: &[&Value]) -> laravel::Result<Vec<(SelectionItem, i64)>> {
    let mut items: HashMap<u64, SelectionItem> = selection_items(prn)
        .await?
        .into_iter()
        .map(|item| (item.return_grn_item_id, item))
        .collect();

    let mut chosen = Vec::new();
    for row in rows {
        let whole = |field: &str| numeric(&row[field]).filter(|value| value.trunc() == *value && *value >= 0.0);
        let (Some(item_id), Some(quantity)) = (numeric(&row["return_grn_item_id"]), whole("quantity")) else {
            return Err(refused("Enter whole, non-negative product quantities."));
        };
        let quantity = quantity as i64;
        // Taking the item out refuses a product that is chosen twice.
        let Some(mut item) = items
            .remove(&(item_id as u64))
            .filter(|item| quantity <= item.available)
        else {
            return Err(refused(format!(
                "A product on PRN {} no longer has the selected quantity available.",
                prn.return_grn_number
            )));
        };
        if quantity == 0 {
            continue;
        }

        let cents = credit_cents(
            quantity,
            item.used,
            item.used_cents,
            item.line_cents,
            item.returned_quantity,
        );
        if cents <= 0 {
            return Err(refused("Selected PRN products must have a positive credit value."));
        }
        item.quantity = quantity;
        item.amount = Some(cents as f64 / 100.0);
        chosen.push((item, cents));
    }
    if chosen.is_empty() {
        return Err(refused("Choose at least one product on each selected PRN."));
    }

    Ok(chosen)
}

/// Gives the credits of a deleted GRN back to their returns.
pub async fn release(grn: &Grn) -> laravel::Result<()> {
    let credits = GrnPrnCredit::scoped()
        .await?
        .filter(GrnPrnCredit::grn_id.eq(grn.id))
        .filter(GrnPrnCredit::released_at.is_null())
        .order_by(GrnPrnCredit::return_grn_id.asc())
        .get()
        .await?;
    for mut credit in credits {
        ReturnGrn::everywhere()
            .await?
            .lock_for_update()
            .find_or_fail(credit.return_grn_id)
            .await?;
        update!(credit {
            released_at: Some(clock::now())
        })
        .await?;
    }

    Ok(())
}

async fn assert_branch(branch_id: u64) -> laravel::Result<()> {
    laravel::abort_unless(context::current().can_access_branch(branch_id).await?, 403)
}

/// The supplier's confirmed returns that give credit, in the order to use them.
async fn creditable(supplier_id: u64, branch_id: u64) -> laravel::Result<Vec<ReturnGrn>> {
    ReturnGrn::everywhere()
        .await?
        .filter(ReturnGrn::branch_id.eq(branch_id))
        .filter(ReturnGrn::supplier_id.eq(supplier_id))
        .filter(ReturnGrn::return_grn_status_id.eq(ReturnGrnStatus::CONFIRMED as u16))
        .filter(ReturnGrn::credit_eligible.eq(true))
        .order_by(ReturnGrn::confirmed_at.asc())
        .order_by(ReturnGrn::id.asc())
        .get()
        .await
}

async fn unreleased(prn: &ReturnGrn) -> laravel::Result<Vec<GrnPrnCredit>> {
    GrnPrnCredit::scoped()
        .await?
        .filter(GrnPrnCredit::return_grn_id.eq(prn.id))
        .filter(GrnPrnCredit::released_at.is_null())
        .get()
        .await
}

/// Whether one of the credits names no products.
async fn has_legacy(credits: &[GrnPrnCredit]) -> laravel::Result<bool> {
    if credits.is_empty() {
        return Ok(false);
    }
    let ids: Vec<u64> = credits.iter().map(|credit| credit.id).collect();
    let with_items: HashSet<u64> = GrnPrnCreditItem::scoped()
        .await?
        .filter(GrnPrnCreditItem::grn_prn_credit_id.is_in(ids.clone()))
        .pluck(GrnPrnCreditItem::grn_prn_credit_id)
        .await?
        .into_iter()
        .collect();

    Ok(ids.iter().any(|id| !with_items.contains(id)))
}

fn total(credits: &[GrnPrnCredit]) -> f64 {
    credits.iter().map(|credit| php::float(credit.amount.clone())).sum()
}

fn cents(amount: f64) -> i64 {
    php::round(amount * 100.0, 0) as i64
}

fn refused(message: impl Into<String>) -> laravel::Error {
    exceptions::invalid("prn_credit_details", message)
}
