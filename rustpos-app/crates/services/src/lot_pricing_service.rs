//! `App\Services\LotPricingService`: changes the prices and cost of a lot.

use laravel::model::update;
use laravel::numeric::Decimal;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value, json};

use crate::models::inventory::StockBatch;
use crate::support::{exceptions, json as php_json, lazy, php, shared};
use crate::tenancy::{Scoped, context};
use crate::{audit_log, cost_tracking, price_settings};

const MAX_PRICE: Limit = Limit(9_999_999_999.99, "9999999999.99");
const MAX_COST: Limit = Limit(9_999_999_999.999_999, "9999999999.999999");

/// A bound, and how a message writes it.
#[derive(Clone, Copy)]
struct Limit(f64, &'static str);

/// Prices as a form gives them, in any type: a blank one is cleared. `None` for `discount_limit`
/// (the Cashier Discount Limit) or `minimum` (the Minimum Selling Price), PHP's `false`, leaves what
/// the lot has. `from_product` says which screen it is, and so which permission it needs.
pub async fn update(
    lot: &StockBatch,
    cost: &Value,
    selling_price: &Value,
    from_product: bool,
    discount_limit: Option<&Value>,
    minimum: Option<&Value>,
) -> laravel::Result<()> {
    let permission = if from_product {
        "isms_products.edit"
    } else {
        "inventory_batches.edit"
    };
    let current = context::current();
    let may_edit = match current.user() {
        Some(user) => user.has_permission_to(permission).await?,
        None => false,
    };
    if !may_edit || !current.can_access_branch(lot.branch_id).await? {
        return Err(laravel::abort(403));
    }

    let mut invalid = InvalidInput::new();
    let mut data = Map::new();

    check_selling_price(&mut invalid, selling_price);
    data.insert("sale_price".to_owned(), selling_price.clone());

    if cost_tracking::enabled().await? {
        let cost = blank_as_null(cost);
        check_cost(&mut invalid, &cost);
        data.insert("batch_cost".to_owned(), cost);
    }

    // In order: Minimum Selling Price <= Cashier Discount Limit <= Selling Price.
    let minimum = minimum.map(blank_as_null);
    if let Some(minimum) = &minimum {
        let above = "The minimum selling price cannot be above the selling price.";
        check_level(&mut invalid, "min_sale_price", minimum, selling_price, above);
        data.insert("min_sale_price".to_owned(), minimum.clone());
    }
    if let Some(limit) = discount_limit.map(blank_as_null) {
        let above = if price_settings::last_prices().await? {
            "The last price cannot be above the selling price."
        } else {
            "The cashier discount limit cannot be above the selling price."
        };
        check_level(&mut invalid, "discount_limit_price", &limit, selling_price, above);

        // Left as it is, the minimum is what the lot has now.
        let floor = match &minimum {
            Some(minimum) => php_json::numeric(minimum),
            None => stored_minimum(lot.id).await?,
        };
        let below = floor.is_some_and(|floor| php_json::numeric(&limit).is_none_or(|limit| limit < floor));
        if below && !limit.is_null() {
            invalid = invalid.with(
                "discount_limit_price",
                "The cashier discount limit cannot be below the minimum selling price.",
            );
        }
        data.insert("discount_limit_price".to_owned(), limit);
    }
    if !invalid.errors().is_empty() {
        return Err(invalid.into());
    }

    shared::transaction(async |_| save(lot.id, &data).await).await
}

async fn save(lot_id: u64, data: &Map<String, Value>) -> laravel::Result<()> {
    let locked = StockBatch::scoped()
        .await?
        .filter(StockBatch::id.eq(lot_id))
        .lock_for_update()
        .first()
        .await?
        .ok_or_else(|| {
            exceptions::exception(
                "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
                format!("No query results for model [{}] {lot_id}", StockBatch::PHP_CLASS),
            )
        })?;
    let before = json!({
        "batch_cost": text(&locked.batch_cost, 6),
        "sale_price": text(&locked.sale_price, 2),
        "discount_limit_price": text(&locked.discount_limit_price, 2),
        "min_sale_price": text(&locked.min_sale_price, 2),
    });

    // Stock without batches keeps one price and cost across its lots at a branch.
    let product = lazy::one_with_trashed(locked.product.try_loaded(), locked.product_id).await?;
    let has_batches = match product {
        Some(product) => product.tracks_batches().await?,
        None => false,
    };
    let lots = if has_batches {
        vec![locked.clone()]
    } else {
        StockBatch::scoped()
            .await?
            .filter(StockBatch::product_id.eq(locked.product_id))
            .filter(StockBatch::branch_id.eq(locked.branch_id))
            .lock_for_update()
            .get()
            .await?
    };
    for mut lot in lots {
        let changed = |column: &str, current: &Option<Decimal>| match data.get(column) {
            Some(value) => decimal(value),
            None => Ok(current.clone()),
        };
        let sale_price = changed("sale_price", &lot.sale_price)?;
        let batch_cost = changed("batch_cost", &lot.batch_cost)?;
        let min_sale_price = changed("min_sale_price", &lot.min_sale_price)?;
        let discount_limit_price = changed("discount_limit_price", &lot.discount_limit_price)?;
        update!(lot {
            sale_price,
            batch_cost,
            min_sale_price,
            discount_limit_price
        })
        .await?;
    }

    audit_log::record(
        "batch.pricing_updated",
        &locked,
        json!({ "before": before, "after": data }),
    )
    .await?;

    Ok(())
}

async fn stored_minimum(lot_id: u64) -> laravel::Result<Option<f64>> {
    let minimum: Option<Option<Decimal>> = StockBatch::unscoped()
        .filter(StockBatch::id.eq(lot_id))
        .value(StockBatch::min_sale_price)
        .await?;

    Ok(minimum.flatten().map(php::float))
}

/// `$value === '' ? null : $value`.
fn blank_as_null(value: &Value) -> Value {
    if value == "" { Value::Null } else { value.clone() }
}

/// `required|numeric|min:0.01|max:9999999999.99`.
fn check_selling_price(invalid: &mut InvalidInput, price: &Value) {
    if price.is_null() || price.as_str().is_some_and(|price| price.trim().is_empty()) {
        add(invalid, "sale_price", "The sale price field is required.");

        return;
    }
    check_number(invalid, "sale_price", "sale price", price);
    if size(price) < 0.01 {
        add(invalid, "sale_price", "The sale price field must be at least 0.01.");
    }
    check_max(invalid, "sale_price", "sale price", price, MAX_PRICE);
}

/// `nullable|numeric|min:0|max:9999999999.999999`.
fn check_cost(invalid: &mut InvalidInput, cost: &Value) {
    if cost.is_null() {
        return;
    }
    check_number(invalid, "batch_cost", "batch cost", cost);
    if size(cost) < 0.0 {
        add(invalid, "batch_cost", "Cost Price must be zero or greater.");
    }
    check_max(invalid, "batch_cost", "batch cost", cost, MAX_COST);
}

/// `nullable|numeric|min:0|max:9999999999.99|lte:sale_price`.
fn check_level(invalid: &mut InvalidInput, field: &str, price: &Value, selling_price: &Value, above: &str) {
    if price.is_null() {
        return;
    }
    let name = field.replace('_', " ");
    check_number(invalid, field, &name, price);
    if size(price) < 0.0 {
        add(invalid, field, &format!("The {name} field must be at least 0."));
    }
    check_max(invalid, field, &name, price, MAX_PRICE);

    let both_numbers = php_json::numeric(price).is_some() && php_json::numeric(selling_price).is_some();
    let comparable = both_numbers || (price.is_string() && selling_price.is_string());
    if !comparable || size(price) > size(selling_price) {
        add(invalid, field, above);
    }
}

fn check_number(invalid: &mut InvalidInput, field: &str, name: &str, value: &Value) {
    if php_json::numeric(value).is_none() {
        add(invalid, field, &format!("The {name} field must be a number."));
    }
}

fn check_max(invalid: &mut InvalidInput, field: &str, name: &str, value: &Value, max: Limit) {
    if size(value) > max.0 {
        add(
            invalid,
            field,
            &format!("The {name} field must not be greater than {}.", max.1),
        );
    }
}

fn add(invalid: &mut InvalidInput, field: &str, message: &str) {
    *invalid = std::mem::take(invalid).with(field, message);
}

/// What Laravel compares with a limit: the number, or the length of a text that isn't one.
fn size(value: &Value) -> f64 {
    php_json::numeric(value).unwrap_or_else(|| value.as_str().map_or(0.0, |text| text.chars().count() as f64))
}

/// A checked price for a decimal column, which rounds it to its own scale.
fn decimal(value: &Value) -> laravel::Result<Option<Decimal>> {
    if let Some(exact) = value.as_str().and_then(|text| php::trim(text).parse().ok()) {
        return Ok(Some(exact));
    }

    php_json::numeric(value).map(php::decimal).transpose()
}

/// A decimal attribute as PHP casts it: text with the column's scale.
fn text(price: &Option<Decimal>, scale: usize) -> Option<String> {
    let price = php::float(price.clone()?);

    Some(php::number_format_with(price, scale, ".", ""))
}
