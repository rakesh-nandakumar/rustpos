//! `App\Services\MissingCostService`: sold lines whose cost isn't known, and entering it afterwards.

use data::models::Branch;
use data::models::lookups::Status;
use data::models::returns::ReturnItem;
use data::models::sales::{Invoice, InvoiceItem};
use data::services::{audit_log, cost_tracking};
use data::support::{exceptions, json as php_json, lazy, mixed, php, shared};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::db::{Builder, Condition};
use laravel::model::{Relation, update};
use laravel::numeric::Decimal;
use serde::Serialize;
use serde_json::{Value, json};

use crate::stock_columns::cost as money;
use crate::{invoice_cost_service, unit_conversion_service};

const MAX_COST: &str = "9999999999.999999";
const MAX_TOTAL: f64 = 999_999_999_999.999_999;

/// What a line brought in, and the cost that the profit reports assume for it.
#[derive(Clone, Copy, Debug, PartialEq, Serialize)]
pub struct Amounts {
    pub net_sales: f64,
    pub assumed_cogs: f64,
}

/// Whether the user may enter a missing cost.
pub async fn can_correct() -> laravel::Result<bool> {
    Ok(cost_tracking::enabled().await?
        && may("reports_missing_cost.access").await?
        && may("reports_missing_cost.edit").await?)
}

async fn may(permission: &str) -> laravel::Result<bool> {
    match context::current().user() {
        Some(user) => user.has_permission_to(permission).await,
        None => Ok(false),
    }
}

/// The sold lines without a cost, with what the report shows of them.
pub async fn query(branch_id: Option<u64>) -> laravel::Result<Builder<InvoiceItem>> {
    let allowed = cost_tracking::enabled().await? && may("reports_missing_cost.access").await?;
    laravel::abort_unless(allowed, 403)?;
    if let Some(branch_id) = branch_id {
        laravel::abort_unless(context::current().can_access_branch(branch_id).await?, 403)?;
    }

    let mut invoices = Invoice::visible().await? & active_invoice().await?;
    if let Some(branch_id) = branch_id {
        invoices = invoices & Invoice::branch_id.eq(branch_id);
    }
    let (visible, branches) = (Invoice::visible().await?, Branch::visible().await?);

    Ok(InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::cogs_total.is_null())
        .filter(InvoiceItem::invoice.exists_where(invoices))
        .with((
            InvoiceItem::invoice.query(move |query| query.filter(visible)).with((
                Invoice::items,
                Invoice::branch.query(move |query| query.filter(branches)),
            )),
            InvoiceItem::unit,
        )))
}

pub async fn amounts(item: &InvoiceItem) -> laravel::Result<Amounts> {
    let invoice = lazy::one(item.invoice.try_loaded(), item.invoice_id).await?;
    let Some(invoice) = invoice else {
        return Err(exceptions::exception(
            "Error",
            "Call to a member function loadMissing() on null",
        ));
    };
    let net_sales = net_sales_of(&invoice, item.id).await?;

    Ok(Amounts {
        net_sales,
        assumed_cogs: mixed::decimal(&item.original_net_sales).unwrap_or(net_sales),
    })
}

async fn net_sales_of(invoice: &Invoice, item_id: u64) -> laravel::Result<f64> {
    let shares = invoice_cost_service::net_sales(invoice).await?;

    Ok(shares.get(&item_id).copied().unwrap_or(0.0))
}

/// Enters what one sold unit of a line cost, and corrects the line's returns with it. Only a line
/// without a cost takes one.
pub async fn correct(item_id: u64, unit_cost: &Value) -> laravel::Result<InvoiceItem> {
    laravel::abort_unless(can_correct().await?, 403)?;
    validate(unit_cost)?;

    shared::connection()?
        .transaction_with_attempts(3, async |_| save(item_id, unit_cost).await)
        .await
}

async fn save(item_id: u64, unit_cost: &Value) -> laravel::Result<InvoiceItem> {
    let item = InvoiceItem::scoped().await?.find_or_fail(item_id).await?;
    let any_branch = Without {
        branch: true,
        ..Without::default()
    };
    let mut invoice = Invoice::scoped_without(any_branch)
        .await?
        .filter(active_invoice().await?)
        .lock_for_update()
        .find_or_fail(item.invoice_id)
        .await?;
    let branch_id = invoice.branch_id.unwrap_or(0);
    laravel::abort_unless(context::current().can_access_branch(branch_id).await?, 403)?;

    let mut item = InvoiceItem::scoped()
        .await?
        .lock_for_update()
        .find_or_fail(item_id)
        .await?;
    if item.cogs_total.is_some() {
        return Err(exceptions::invalid(
            "unit_cost",
            "This invoice line already has a verified cost. Reload the report.",
        ));
    }
    let quantity = php::float(item.quantity.clone());
    let total = php::round(mixed::float(unit_cost) * quantity, 6);
    if !total.is_finite() || !(0.0..=MAX_TOTAL).contains(&total) || quantity <= 0.0 {
        return Err(exceptions::invalid(
            "unit_cost",
            "The quantity or resulting total cost is invalid.",
        ));
    }
    update!(item {
        cogs_total: money(total)?
    })
    .await?;

    invoice.load(Invoice::items).await?;
    let revenue = match mixed::decimal(&item.original_net_sales) {
        Some(revenue) => revenue,
        None => net_sales_of(&invoice, item.id).await?,
    };
    let product = lazy::one_with_trashed(item.product.try_loaded(), item.product_id).await?;
    let in_base_unit = async |unit_id: Option<u64>, quantity: f64| match (&product, unit_id) {
        (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(product, unit_id, quantity).await,
        _ => Ok(quantity),
    };
    let base_quantity = in_base_unit(item.unit_id, quantity).await?;

    let returns = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::invoice_item_id.eq(item.id))
        .with(ReturnItem::reason)
        .get()
        .await?;
    for mut returned in returns {
        let unit_id = returned.unit_id.or(item.unit_id);
        let quantity = in_base_unit(unit_id, php::float(returned.quantity.clone())).await?;
        let ratio = (quantity / base_quantity.max(0.000001)).min(1.0);
        let is_damaged = returned.reason.as_ref().is_some_and(|reason| reason.triggers_damage);
        let net_sales_reversal = match returned.net_sales_reversal.clone() {
            Some(reversal) => reversal,
            None => money(revenue * ratio)?,
        };
        let cost = if returned.is_add_back_to_stock && !is_damaged {
            total * ratio
        } else {
            0.0
        };
        update!(returned {
            net_sales_reversal,
            verified_cogs_reversal: money(cost)?,
            assumed_cogs_reversal: money(0.0)?,
        })
        .await?;
    }

    audit_log::record(
        "invoice_item.cost_corrected",
        &item,
        json!({
            "invoice": invoice.invoice_number,
            "product": item.product_name,
            "unit_id": item.unit_id,
            "quantity": item.quantity.clone().with_scale(4).to_string(),
            "original_purchase_cost_per_sold_unit": unit_cost,
            "cogs_total": total,
        }),
    )
    .await?;
    item.refresh().await?;

    Ok(item)
}

/// `bail|required|numeric|min:0|max:9999999999.999999|decimal:0,6`.
fn validate(unit_cost: &Value) -> laravel::Result<()> {
    let number = php_json::numeric(unit_cost);
    if number.is_some_and(|number| !number.is_finite()) {
        return Err(exceptions::invalid("unit_cost", "Enter a finite purchase cost."));
    }

    let text = mixed::text(unit_cost);
    let max: Decimal = MAX_COST.parse().expect("the limit is a number");
    let above_max = match text.trim().parse::<Decimal>() {
        Ok(exact) => exact > max,
        Err(_) => number.is_some_and(|number| number > php::float(max)),
    };
    let message = if mixed::blank(unit_cost) {
        "The unit cost field is required.".to_owned()
    } else if number.is_none() {
        "The unit cost field must be a number.".to_owned()
    } else if number.is_some_and(|number| number < 0.0) {
        "The unit cost field must be at least 0.".to_owned()
    } else if above_max {
        format!("The unit cost field must not be greater than {MAX_COST}.")
    } else if decimals(&text).is_none_or(|decimals| decimals > 6) {
        "The unit cost field must have 0-6 decimal places.".to_owned()
    } else {
        return Ok(());
    };

    Err(exceptions::invalid("unit_cost", message))
}

/// The digits after the point, or `None` for a number in another notation, such as `1e3`.
fn decimals(number: &str) -> Option<usize> {
    let digits = |text: &str| text.bytes().all(|byte| byte.is_ascii_digit());
    let number = number.strip_suffix('\n').unwrap_or(number);
    let (whole, fraction) = number.split_once('.').unwrap_or((number, ""));
    let whole = whole.strip_prefix(['+', '-']).unwrap_or(whole);

    (digits(whole) && digits(fraction)).then_some(fraction.len())
}

/// Invoices that weren't cancelled or voided.
async fn active_invoice() -> laravel::Result<Condition> {
    let cancelled = Status::code.is_in([Status::CANCELLED, Status::VOID]) & Status::visible().await?;

    Ok(!Invoice::order_status.exists_where(cancelled))
}
