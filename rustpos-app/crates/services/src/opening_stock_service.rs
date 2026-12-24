//! `App\Services\OpeningStockService`: receives the stock that a new product starts with, on a goods
//! receipt of its own.

use std::collections::HashSet;

use laravel::db;
use laravel::time::civil::{Date, DateTime};
use laravel::validation::InvalidInput;
use serde_json::{Map, Value, json};

use crate::customer_credit_limit_service::CREDIT_LIMIT_EXCEEDED;
use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::inventory::{Grn, ProductSerial};
use crate::models::purchasing::Supplier;
use crate::stock_exceptions::StockReferenceException;
use crate::support::{exceptions, json, lazy, mixed, php, serial_input, shared};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, context};
use crate::{cost_tracking, grn_service};

const PREFIX: &str = "data.opening_stock";
const MAX_QUANTITY: (f64, &str) = (99_999_999.9999, "99999999.9999");
const MAX_MONEY: (f64, &str) = (9_999_999_999.99, "9999999999.99");
/// How far a quantity may be from a whole number and still count as one.
const WHOLE: f64 = 0.000_01;

/// Receives the stock on a confirmed goods receipt.
///
/// `data` is what the form sent: `branch_id`, `supplier_id`, `reference`, `note`, and `items` with
/// their quantities, prices, dates and serials. The product and its unit come from the saved product.
/// Call it in the transaction that creates the product, so that a refused receipt leaves neither.
pub async fn create(product: &Product, data: &Value, confirmed_by_user_id: u64) -> laravel::Result<Grn> {
    let data = Value::Object(validate(product, data).await?);
    let branch_id = mixed::id(&data["branch_id"]).unwrap_or_default();
    let header = json!({
        "branch_id": branch_id,
        "supplier_id": mixed::id(&data["supplier_id"]),
        "reference": data["reference"],
        "note": data["note"],
    });
    let amount = |value: &Value| (!value.is_null()).then(|| mixed::float(value));
    let lines: Vec<Value> = keyed(&data["items"])
        .iter()
        .map(|(_, item)| {
            json!({
                "product_id": product.id,
                "unit_id": product.base_unit_id,
                "quantity": mixed::float(&item["quantity"]),
                "unit_cost": amount(&item["unit_cost"]),
                "sale_price": mixed::float(&item["sale_price"]),
                "batch_cost": amount(&item["batch_cost"]),
                "manufacture_date": item["manufacture_date"],
                "expiry_date": item["expiry_date"],
                "serial_numbers": item["serial_numbers"],
            })
        })
        .collect();

    let received = context::current()
        .run_for_branch(
            branch_id,
            shared::transaction(async |_| {
                let mut grn = Box::pin(grn_service::create(&header, &lines)).await?;
                Box::pin(grn_service::confirm(&mut grn, confirmed_by_user_id)).await?;

                Ok(grn)
            }),
        )
        .await;

    received.map_err(|error| {
        if let Some(refused) = error.downcast_ref::<StockReferenceException>() {
            exceptions::invalid(format!("{PREFIX}.items"), &refused.message)
        } else if exceptions::is(&error, CREDIT_LIMIT_EXCEEDED) {
            exceptions::invalid("data.supplier_id", error.to_string())
        } else {
            error
        }
    })
}

/// How the saved product is tracked. Tenant settings can force it, so the form doesn't decide.
#[derive(Clone, Copy)]
struct Tracking {
    batches: bool,
    serials: bool,
    expiry: bool,
}

/// The form's data with the values cleared that this product doesn't have.
async fn validate(product: &Product, data: &Value) -> laravel::Result<Map<String, Value>> {
    let batches = product.tracks_batches().await?;
    let tracking = Tracking {
        batches,
        serials: batches && product.tracks_serials().await?,
        expiry: batches && product.tracks_expiry().await?,
    };

    let mut data = data.as_object().cloned().unwrap_or_default();
    clear_blank(&mut data, "supplier_id");
    let mut items = keyed(data.get("items").unwrap_or(&Value::Null));
    let has_costs = cost_tracking::enabled().await?;
    for (_, item) in &mut items {
        if let Some(item) = item.as_object_mut() {
            clean(item, tracking, has_costs);
        }
    }
    if let Some(cleaned) = data.get_mut("items") {
        match cleaned {
            Value::Array(all) => *all = items.iter().map(|(_, item)| item.clone()).collect(),
            Value::Object(all) => *all = items.iter().cloned().collect(),
            _ => {}
        }
    }

    let mut form = Form::default();
    check_rules(&mut form, &data, &items, tracking).await?;
    check_references(&mut form, &data).await?;
    check_items(&mut form, product, &items, tracking).await?;

    if form.invalid.errors().is_empty() {
        Ok(data)
    } else {
        Err(form.invalid.into())
    }
}

fn clean(item: &mut Map<String, Value>, tracking: Tracking, has_costs: bool) {
    for field in [
        "unit_cost",
        "sale_price",
        "batch_cost",
        "manufacture_date",
        "expiry_date",
    ] {
        clear_blank(item, field);
    }

    let mut clear = |fields: &[&str]| {
        for field in fields {
            item.insert((*field).to_owned(), Value::Null);
        }
    };
    if !has_costs {
        clear(&["unit_cost", "batch_cost"]);
    }
    if !tracking.batches {
        clear(&["batch_cost", "manufacture_date"]);
    }
    if !tracking.expiry {
        clear(&["expiry_date"]);
    }
    if tracking.serials {
        let serials = serial_numbers(item.get("serial_numbers").unwrap_or(&Value::Null));
        item.insert("serial_numbers".to_owned(), serials);
    } else {
        clear(&["serial_numbers"]);
    }
}

fn clear_blank(data: &mut Map<String, Value>, field: &str) {
    if let Some(value) = data.get_mut(field)
        && value == ""
    {
        *value = Value::Null;
    }
}

/// `SerialInput::numbers`, for text or a list of texts. Anything else is left for the rules to refuse.
fn serial_numbers(raw: &Value) -> Value {
    let is_plain = match raw {
        Value::Null | Value::String(_) => true,
        Value::Array(items) => !items.iter().any(|item| item.is_array() || item.is_object()),
        _ => false,
    };

    if is_plain {
        serial_input::numbers(raw).into()
    } else {
        raw.clone()
    }
}

/// The items with their array keys, which the messages name.
fn keyed(items: &Value) -> Vec<(String, Value)> {
    match items {
        Value::Array(items) => items
            .iter()
            .enumerate()
            .map(|(key, item)| (key.to_string(), item.clone()))
            .collect(),
        Value::Object(items) => items.iter().map(|(key, item)| (key.clone(), item.clone())).collect(),
        _ => Vec::new(),
    }
}

/// How Laravel's messages name a field: it words the fields of a list's items as they are.
fn label(path: &str) -> String {
    if path.starts_with(&format!("{PREFIX}.items.")) {
        path.to_owned()
    } else {
        path.replace('_', " ")
    }
}

/// The errors, in the order that Laravel's validator finds them.
#[derive(Default)]
struct Form {
    invalid: InvalidInput,
}

impl Form {
    fn add(&mut self, path: &str, message: impl Into<String>) {
        self.invalid = std::mem::take(&mut self.invalid).with(path, message.into());
    }

    fn has(&self, path: &str) -> bool {
        self.invalid.errors().contains_key(path)
    }

    /// Adds `The $name field $problem.`
    fn field(&mut self, path: &str, problem: &str) {
        self.add(path, format!("The {} field {problem}.", label(path)));
    }

    /// `required`. Laravel checks nothing else of a field without a value.
    fn required(&mut self, path: &str, value: &Value) -> bool {
        let is_missing = match value {
            Value::Null => true,
            Value::String(text) => php::blank(Some(text)),
            Value::Array(items) => items.is_empty(),
            Value::Object(items) => items.is_empty(),
            _ => false,
        };
        if is_missing {
            self.field(path, "is required");
        }

        !is_missing
    }

    fn integer(&mut self, path: &str, value: &Value) {
        if whole_number(value).is_none() {
            self.field(path, "must be an integer");
        }
    }

    fn text(&mut self, path: &str, value: &Value, max: usize) {
        if !value.is_string() {
            self.field(path, "must be a string");
        }
        // The length of a text, or the number of items: Laravel measures a number as its text.
        let size = match value {
            Value::String(text) => text.chars().count(),
            Value::Array(items) => items.len(),
            Value::Object(items) => items.len(),
            value => value.to_string().chars().count(),
        };
        if size > max {
            self.field(path, &format!("must not be greater than {max} characters"));
        }
    }

    fn number(&mut self, path: &str, value: &Value, min: (f64, &str), max: (f64, &str)) {
        if json::numeric(value).is_none() {
            self.field(path, "must be a number");
        }
        let size = json::numeric(value).unwrap_or_else(|| match value {
            Value::String(text) => text.chars().count() as f64,
            Value::Array(items) => items.len() as f64,
            Value::Object(items) => items.len() as f64,
            _ => 0.0,
        });
        if size < min.0 {
            self.field(path, &format!("must be at least {}", min.1));
        }
        if size > max.0 {
            self.field(path, &format!("must not be greater than {}", max.1));
        }
    }

    fn date(&mut self, path: &str, value: &Value) {
        if date_of(value).is_none() {
            self.field(path, "must be a valid date");
        }
    }
}

/// The validator's rules, in its order: first the fields by name, then those of every item.
async fn check_rules(
    form: &mut Form,
    data: &Map<String, Value>,
    items: &[(String, Value)],
    tracking: Tracking,
) -> laravel::Result<()> {
    let get = |field: &str| data.get(field).unwrap_or(&Value::Null);
    let zero = (0.0, "0");

    let path = format!("{PREFIX}.branch_id");
    if form.required(&path, get("branch_id")) {
        form.integer(&path, get("branch_id"));
    }
    if given(get("supplier_id")) {
        form.integer("data.supplier_id", get("supplier_id"));
    }
    for (field, max) in [("reference", 100), ("note", 500)] {
        if given(get(field)) {
            form.text(&format!("{PREFIX}.{field}"), get(field), max);
        }
    }

    let path = format!("{PREFIX}.items");
    if form.required(&path, get("items")) {
        let is_list = matches!(get("items"), Value::Array(_) | Value::Object(_));
        if !is_list {
            form.field(&path, "must be an array");
        }
        if is_list && !tracking.batches && items.len() > 1 {
            form.field(&path, "must not have more than 1 items");
        }
    }

    let is_cost_required = cost_tracking::mode().await? == "required";
    let value = |item: &Value, field: &str| item.get(field).cloned().unwrap_or_default();
    let needs_cost = |item: &Value| item.is_object() && is_cost_required && value(item, "batch_cost").is_null();
    let has_both_dates = |item: &Value| {
        item.is_object() && filled(&value(item, "manufacture_date")) && filled(&value(item, "expiry_date"))
    };

    for (key, item) in items {
        let path = |field: &str| format!("{PREFIX}.items.{key}.{field}");
        if needs_cost(item) {
            let cost = value(item, "unit_cost");
            if form.required(&path("unit_cost"), &cost) {
                form.number(&path("unit_cost"), &cost, zero, MAX_MONEY);
            }
        }
        if has_both_dates(item) {
            let (made, expires) = (value(item, "manufacture_date"), value(item, "expiry_date"));
            form.date(&path("expiry_date"), &expires);
            let is_after = match (date_of(&made), date_of(&expires)) {
                (Some(made), Some(expires)) => expires >= made,
                (Some(_), None) => false,
                (None, _) => true,
            };
            if !is_after {
                let made = path("manufacture_date");
                form.field(
                    &path("expiry_date"),
                    &format!("must be a date after or equal to {made}"),
                );
            }
        }
    }

    for (key, item) in items {
        let path = format!("{PREFIX}.items.{key}");
        if form.required(&path, item) && !item.is_object() && !item.is_array() {
            form.field(&path, "must be an array");
        }
    }
    let each = |field: &'static str| {
        items
            .iter()
            .map(move |(key, item)| (format!("{PREFIX}.items.{key}.{field}"), value(item, field), item))
    };
    for (path, quantity, _) in each("quantity") {
        if form.required(&path, &quantity) {
            form.number(&path, &quantity, (0.0001, "0.0001"), MAX_QUANTITY);
            if !has_four_decimals(&quantity) {
                form.field(&path, "must have 0-4 decimal places");
            }
        }
    }
    for (path, cost, item) in each("unit_cost") {
        if given(&cost) && !needs_cost(item) {
            form.number(&path, &cost, zero, MAX_MONEY);
        }
    }
    for (path, price, _) in each("sale_price") {
        if form.required(&path, &price) {
            form.number(&path, &price, (0.01, "0.01"), MAX_MONEY);
        }
    }
    for (path, cost, _) in each("batch_cost") {
        if given(&cost) {
            form.number(&path, &cost, zero, MAX_MONEY);
        }
    }
    for (path, date, _) in each("manufacture_date") {
        if given(&date) {
            form.date(&path, &date);
        }
    }
    for (path, date, item) in each("expiry_date") {
        let is_checked = if tracking.expiry {
            !has_both_dates(item) && form.required(&path, &date)
        } else {
            given(&date)
        };
        if is_checked {
            form.date(&path, &date);
        }
    }
    for (path, serials, _) in each("serial_numbers") {
        let is_checked = if tracking.serials {
            form.required(&path, &serials)
        } else {
            given(&serials)
        };
        if is_checked && !serials.is_array() && !serials.is_object() {
            form.field(&path, "must be an array");
        }
    }
    for (path, serials, _) in each("serial_numbers") {
        for (index, serial) in keyed(&serials) {
            let path = format!("{path}.{index}");
            if form.required(&path, &serial) {
                form.text(&path, &serial, 150);
            }
        }
    }

    Ok(())
}

async fn check_references(form: &mut Form, data: &Map<String, Value>) -> laravel::Result<()> {
    let path = format!("{PREFIX}.branch_id");
    if !form.has(&path) {
        let branch_id = data.get("branch_id").and_then(whole_number).unwrap_or_default();
        let branch_id = u64::try_from(branch_id).unwrap_or_default();
        if !context::current().can_access_branch(branch_id).await? {
            return Err(laravel::abort_with(403, "You do not have access to this branch."));
        }
        let branch = Branch::scoped()
            .await?
            .filter(Branch::id.eq(branch_id))
            .filter(Branch::is_active.eq(true));
        if !branch.exists().await? {
            form.add(&path, "Choose an active branch for the opening stock.");
        }
    }

    let supplier_id = data.get("supplier_id").unwrap_or(&Value::Null);
    if !form.has("data.supplier_id") && filled(supplier_id) {
        let supplier_id = whole_number(supplier_id)
            .and_then(|id| u64::try_from(id).ok())
            .unwrap_or_default();
        if !Supplier::scoped()
            .await?
            .filter(Supplier::id.eq(supplier_id))
            .exists()
            .await?
        {
            form.add("data.supplier_id", "Choose a supplier from this workspace.");
        }
    }

    Ok(())
}

async fn check_items(
    form: &mut Form,
    product: &Product,
    items: &[(String, Value)],
    tracking: Tracking,
) -> laravel::Result<()> {
    let base_unit = lazy::one_with_trashed(product.base_unit.try_loaded(), product.base_unit_id).await?;
    let is_whole = tracking.serials || base_unit.is_some_and(|unit| !unit.is_fractional);

    let mut seen = HashSet::new();
    for (key, item) in items.iter().filter(|(_, item)| item.is_object()) {
        let quantity_path = format!("{PREFIX}.items.{key}.quantity");
        let serials_path = format!("{PREFIX}.items.{key}.serial_numbers");
        let serials = match &item["serial_numbers"] {
            Value::Null => None,
            serials => Some(keyed(serials)),
        };

        if !form.has(&quantity_path) {
            let quantity = json::numeric(&item["quantity"]).unwrap_or_default();
            if is_whole && (quantity - php::round(quantity, 0)).abs() > WHOLE {
                form.add(&quantity_path, "Enter a whole number of units for this product.");
            }
            let is_one_each = serials
                .as_ref()
                .is_none_or(|serials| (serials.len() as f64 - quantity).abs() <= WHOLE);
            if tracking.serials && !is_one_each {
                form.add(
                    &serials_path,
                    "Enter exactly one serial number for each unit of opening stock.",
                );
            }
        }

        for (_, serial) in serials.into_iter().flatten() {
            if let Some(serial) = serial.as_str()
                && !seen.insert(serial.to_lowercase())
            {
                form.add(
                    &serials_path,
                    "Each serial number must be unique across the opening stock.",
                );
            }
        }
    }

    if tracking.serials && !seen.is_empty() {
        let is_known = ProductSerial::scoped_without(Without {
            branch: true,
            soft_deletes: true,
            ..Without::default()
        })
        .await?
        .filter(ProductSerial::product_id.eq(product.id))
        .filter(db::expr(db::raw!("LOWER(serial_number)")).is_in(seen.into_iter().collect::<Vec<_>>()))
        .exists()
        .await?;
        if is_known {
            form.add(
                &format!("{PREFIX}.items"),
                "One or more serial numbers already exist for this product.",
            );
        }
    }

    Ok(())
}

/// What `nullable` rules check: Laravel also skips a blank text.
fn given(value: &Value) -> bool {
    !value.is_null() && value.as_str().is_none_or(|text| !php::blank(Some(text)))
}

/// `filled($value)`.
fn filled(value: &Value) -> bool {
    match value {
        Value::Array(items) => !items.is_empty(),
        Value::Object(items) => !items.is_empty(),
        value => given(value),
    }
}

/// The number that `filter_var($value, FILTER_VALIDATE_INT)` accepts.
fn whole_number(value: &Value) -> Option<i64> {
    match value {
        Value::Bool(value) => value.then_some(1),
        Value::Number(number) => number.as_i64().or_else(|| {
            number
                .as_f64()
                .filter(|number| number.fract() == 0.0)
                .map(|number| number as i64)
        }),
        Value::String(text) => {
            let text = php::trim(text);
            let digits = text.strip_prefix(['+', '-']).unwrap_or(text);
            let is_plain = digits == "0" || !digits.starts_with('0');

            text.parse().ok().filter(|_| is_plain)
        }
        _ => None,
    }
}

/// `decimal:0,4`.
fn has_four_decimals(value: &Value) -> bool {
    let text = match value {
        Value::String(text) => text.clone(),
        Value::Number(number) => php::float_to_string(number.as_f64().unwrap_or_default()),
        _ => return false,
    };
    let unsigned = text.strip_prefix(['+', '-']).unwrap_or(&text);
    let (whole, decimals) = unsigned.split_once('.').unwrap_or((unsigned, ""));
    let is_digits = |text: &str| text.bytes().all(|byte| byte.is_ascii_digit());

    json::numeric(value).is_some() && is_digits(whole) && is_digits(decimals) && decimals.len() <= 4
}

/// A date with or without a time, as the form's date fields send it.
fn date_of(value: &Value) -> Option<DateTime> {
    let text = php::trim(value.as_str()?);

    text.parse()
        .ok()
        .or_else(|| text.parse::<Date>().ok().map(|date| date.at(0, 0, 0, 0)))
}
