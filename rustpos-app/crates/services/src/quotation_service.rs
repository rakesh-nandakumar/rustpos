//! `App\Services\QuotationService`: prices promised to a customer, which someone confirms and the
//! till then sells.
//!
//! A quotation has a revision that every change raises. Whoever acts on one names the revision they
//! saw, so nobody confirms or sells something else than what was on their screen.

use std::collections::HashSet;

use laravel::model::{Fill, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json};

use crate::form_rules::{Rules, any_time};
use crate::held_sale_service::{self, HeldSaleHeader};
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::inventory::StockBatch;
use crate::models::lookups::UnitOfMeasure;
use crate::models::sales::{HeldSale, Invoice, Quotation, QuotationItem};
use crate::pos::CheckoutRejected;
use crate::sale_catalogue::{self, accessible_branch};
use crate::stock_columns::{price, quantity};
use crate::support::json::values;
use crate::support::{clock, exceptions, lazy, mixed, php, shared};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, context};
use crate::{audit_log, document_number_service, invoice_cost_service, pos_settings, vat_settings};

const INVOICED: &str = "invoiced";

/// The columns that saving the form writes, whether the quotation is new or not.
#[derive(Clone, Debug, Fill)]
#[fills(Quotation)]
struct Columns {
    branch_id: u64,
    customer_id: Option<u64>,
    expires_at: Option<DateTime>,
    note: Option<String>,
    status: String,
    confirmed_by: Option<u64>,
    confirmed_at: Option<DateTime>,
    held_sale_id: Option<u64>,
    subtotal: Decimal,
    vat_total: Decimal,
    net_total: Decimal,
}

/// A line that is ready to be saved.
struct Line {
    product: Option<Product>,
    unit_id: Option<u64>,
    name: String,
    quantity: f64,
    reference_price: f64,
    unit_price: f64,
    vat_rate: f64,
    line_total: f64,
    vat_amount: f64,
}

/// Answers 403 unless the user may do `action` with quotations.
pub async fn authorize(action: &str) -> laravel::Result<()> {
    sale_catalogue::authorize(&format!("isms_quotations.{action}")).await
}

pub async fn unlisted_enabled() -> laravel::Result<bool> {
    pos_settings::unlisted_items_enabled().await
}

/// The newest price of a product at a branch, sold out or not.
pub async fn latest_price(product_id: u64, branch_id: u64) -> laravel::Result<Option<f64>> {
    authorize("access").await?;
    accessible_branch(branch_id).await?;
    active_product(product_id).await?;

    let price = StockBatch::everywhere()
        .await?
        .filter(StockBatch::product_id.eq(product_id))
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::sale_price.is_not_null())
        .order_by(StockBatch::created_at.desc())
        .order_by(StockBatch::id.desc())
        .value(StockBatch::sale_price)
        .await?;

    Ok(mixed::decimal(&price.flatten()))
}

/// Saves the form as a draft: a new one, or the quotation `id`, which then has to be confirmed again.
pub async fn save(data: &Value, id: Option<u64>) -> laravel::Result<Quotation> {
    authorize(if id.is_some() { "edit" } else { "create" }).await?;
    authorize("access").await?;

    // PHP sends an empty form as an empty list.
    let mut data = if data.is_object() {
        data.clone()
    } else {
        Value::Object(Map::new())
    };
    data["items"] = with_unlisted_flags(&data["items"]).into();
    validate(&data, id.is_some()).await?;
    let rows = data["items"].as_array().map_or(&[][..], Vec::as_slice);

    let mut products = HashSet::new();
    let has_repeats = !rows
        .iter()
        .filter(|row| row["is_unlisted"] == false)
        .filter_map(|row| mixed::id(&row["product_id"]))
        .all(|id| products.insert(id));
    require(
        !has_repeats,
        "Each product can only be on the quotation once. Change its quantity instead.",
    )?;
    let has_unlisted = rows.iter().any(|row| row["is_unlisted"] == true);
    require(
        !has_unlisted || unlisted_enabled().await?,
        "Unlisted items are disabled for this workspace.",
    )?;

    shared::transaction(async |_| {
        let branch_id = mixed::id(&data["branch_id"]).unwrap_or_default();
        let saved = match id {
            Some(id) => {
                let quotation = locked(id).await?;
                assert_revision(&quotation, mixed::float(&data["revision"]) as i64)?;
                require(quotation.status != INVOICED, "An invoiced quotation cannot be edited.")?;
                release_held_sale(&quotation).await?;

                Some(quotation)
            }
            None => None,
        };
        accessible_branch(branch_id).await?;
        let customer_id = mixed::id(&data["customer_id"]);
        if let Some(customer_id) = customer_id {
            Customer::scoped()
                .await?
                .filter(Customer::is_active.eq(true))
                .find_or_fail(customer_id)
                .await?;
        }

        // A line keeps the reference price that it started with, unless it moves to another branch.
        let previous = match &saved {
            Some(quotation) if quotation.branch_id == branch_id => items_of(quotation).await?,
            _ => Vec::new(),
        };
        let vat_enabled = vat_settings::enabled().await?;
        let mut lines = Vec::with_capacity(rows.len());
        for row in rows {
            lines.push(line(row, &previous, branch_id, vat_enabled).await?);
        }

        let subtotal: f64 = lines.iter().map(|line| line.line_total).sum();
        let vat_total: f64 = lines.iter().map(|line| line.vat_amount).sum();
        let columns = Columns {
            branch_id,
            customer_id,
            expires_at: any_time(&data["expires_at"]),
            note: (!data["note"].is_null()).then(|| mixed::text(&data["note"])),
            status: "draft".into(),
            confirmed_by: None,
            confirmed_at: None,
            held_sale_id: None,
            subtotal: price(subtotal)?,
            vat_total: price(vat_total)?,
            net_total: price(subtotal + vat_total)?,
        };
        let is_new = saved.is_none();
        let quotation = match saved {
            Some(mut quotation) => {
                let revision = quotation.revision + 1;
                update!(quotation { revision, ..columns }).await?;
                QuotationItem::scoped()
                    .await?
                    .filter(QuotationItem::quotation_id.eq(quotation.id))
                    .delete()
                    .await?;

                quotation
            }
            None => {
                create!(Quotation {
                    quotation_number: document_number_service::next("quotation").await?,
                    revision: 1,
                    ..columns
                })
                .await?
            }
        };
        for line in lines {
            save_line(&quotation, line).await?;
        }
        audit_log::record(
            if is_new {
                "quotation.created"
            } else {
                "quotation.updated"
            },
            &quotation,
            json!({ "number": quotation.quotation_number }),
        )
        .await?;

        Ok(quotation)
    })
    .await
}

/// The rows as a list, each with `is_unlisted` as a boolean.
fn with_unlisted_flags(items: &Value) -> Vec<Value> {
    let rows = values(items).unwrap_or_default();

    rows.into_iter()
        .map(|row| {
            let mut row = row.as_object().cloned().unwrap_or_else(Map::new);
            let flag = row.get("is_unlisted").map(mixed::text).unwrap_or_default();
            let is_unlisted = matches!(
                php::trim(&flag).to_ascii_lowercase().as_str(),
                "1" | "true" | "on" | "yes"
            );
            row.insert("is_unlisted".into(), is_unlisted.into());

            row.into()
        })
        .collect()
}

async fn validate(data: &Value, is_edit: bool) -> laravel::Result<()> {
    let mut rules = Rules::new(data);
    rules.field("branch_id").required().integer();
    rules.field("customer_id").nullable().integer();
    rules
        .field("expires_at")
        .nullable()
        .check("must be a valid date", |value| any_time(value).is_some());
    rules.field("note").nullable().text().max(2000.0);
    if is_edit {
        rules.field("revision").required().integer();
    } else {
        rules.field("revision").nullable().integer();
    }
    rules.field("items").required().array().max_items(200);

    // Laravel checks one field in every row before the next field.
    let rows = data["items"].as_array().map_or(&[][..], Vec::as_slice);
    let is_unlisted = |index: usize| rows[index]["is_unlisted"] == true;
    for index in 0..rows.len() {
        let path = format!("items.{index}.id");
        rules.field(&path).label(&path).nullable().integer();
    }
    for index in (0..rows.len()).filter(|index| !is_unlisted(*index)) {
        let path = format!("items.{index}.product_id");
        rules
            .field(&path)
            .label(&path)
            .required_message("Choose a product for every line, or remove the empty line.")
            .required()
            .integer();
    }
    for index in (0..rows.len()).filter(|index| is_unlisted(*index)) {
        let path = format!("items.{index}.product_name");
        rules
            .field(&path)
            .label(&path)
            .required_message("Give every unlisted item a name.")
            .required()
            .text()
            .max(255.0);
    }
    for index in (0..rows.len()).filter(|index| is_unlisted(*index)) {
        let path = format!("items.{index}.unit_id");
        rules.field(&path).label(&path).nullable().integer();
        let unit_id = &rows[index]["unit_id"];
        // PHP's `exists` rule looks at the whole table, those of other workspaces included.
        if !mixed::blank(unit_id) && !rules.has(&path) {
            let id = mixed::id(unit_id).unwrap_or_default();
            if !UnitOfMeasure::unscoped()
                .filter(UnitOfMeasure::id.eq(id))
                .exists()
                .await?
            {
                rules.add(&path, format!("The selected {path} is invalid."));
            }
        }
    }
    for index in 0..rows.len() {
        let path = format!("items.{index}.quantity");
        let field = rules.field(&path).label(&path).required().numeric();
        field.min(0.0001).max(1_000_000.0).decimals(4);
    }
    for index in 0..rows.len() {
        let path = format!("items.{index}.unit_price");
        let field = rules.field(&path).label(&path).required().numeric();
        field.min(0.0).max(99_999_999.99).decimals(2);
    }

    rules.finish()
}

async fn line(row: &Value, previous: &[QuotationItem], branch_id: u64, vat_enabled: bool) -> laravel::Result<Line> {
    let quantity = mixed::float(&row["quantity"]);
    let unit_price = mixed::float(&row["unit_price"]);
    let line_total = php::round(quantity * unit_price, 2);
    if row["is_unlisted"] == true {
        return Ok(Line {
            product: None,
            unit_id: mixed::id(&row["unit_id"]),
            name: php::trim(&mixed::text(&row["product_name"])).to_owned(),
            quantity,
            reference_price: unit_price,
            unit_price,
            vat_rate: 0.0,
            line_total,
            vat_amount: 0.0,
        });
    }

    let product = active_product(mixed::id(&row["product_id"]).unwrap_or_default()).await?;
    let old = mixed::id(&row["id"]).and_then(|id| previous.iter().find(|item| item.id == id));
    let reference = match old.filter(|item| item.product_id == Some(product.id)) {
        Some(item) => php::float(item.reference_price.clone()),
        None => latest_price(product.id, branch_id).await?.unwrap_or(unit_price),
    };
    require(
        !product.tracks_serials().await? || (quantity - php::round(quantity, 0)).abs() < 0.00001,
        format!(
            "{}: serial-tracked products require a whole-number quantity.",
            product.name
        ),
    )?;
    let vat_rate = if vat_enabled {
        php::float(product.vat_rate.clone())
    } else {
        0.0
    };

    Ok(Line {
        unit_id: None,
        name: product.name.clone(),
        product: Some(product),
        quantity,
        reference_price: reference.max(unit_price),
        unit_price,
        vat_rate,
        line_total,
        vat_amount: php::round(line_total * vat_rate / 100.0, 2),
    })
}

async fn save_line(quotation: &Quotation, line: Line) -> laravel::Result<()> {
    let product = line.product.as_ref();

    create!(QuotationItem {
        quotation_id: quotation.id,
        product_id: product.map(|product| product.id),
        is_unlisted: product.is_none(),
        unit_id: line.unit_id,
        product_name: line.name,
        product_sku: product.map(|product| product.sku.clone()),
        product_barcode: product.and_then(|product| product.barcode.clone()),
        quantity: quantity(line.quantity)?,
        reference_price: price(line.reference_price)?,
        unit_price: price(line.unit_price)?,
        vat_rate: price(line.vat_rate)?,
        vat_amount: price(line.vat_amount)?,
        line_total: price(line.line_total)?,
    })
    .await?;

    Ok(())
}

/// Approves a draft. `confirmed` is the tick that the user has to give.
pub async fn confirm(id: u64, confirmed: bool, revision: i64) -> laravel::Result<Quotation> {
    authorize("confirm").await?;

    shared::transaction(async |_| {
        let mut quotation = locked(id).await?;
        accessible_branch(quotation.branch_id).await?;
        assert_revision(&quotation, revision)?;
        require(confirmed, "Please confirm that you want to approve this quotation.")?;
        require(quotation.status == "draft", "Only draft quotations can be confirmed.")?;
        assert_not_expired(&quotation)?;

        let revision = quotation.revision + 1;
        update!(quotation {
            status: "confirmed",
            confirmed_by: context::current().user_id(),
            confirmed_at: Some(clock::now()),
            revision,
        })
        .await?;
        audit_log::record("quotation.confirmed", &quotation, json!([])).await?;

        Ok(quotation)
    })
    .await
}

/// Puts a confirmed quotation among the held sales of its branch's tills. `cost_confirmed` accepts
/// the [`cost_warnings`]. Sending it again replaces the held sale.
pub async fn send_to_pos(id: u64, revision: i64, cost_confirmed: bool) -> laravel::Result<Quotation> {
    authorize("invoice").await?;

    shared::transaction(async |_| {
        let mut quotation = locked(id).await?;
        accessible_branch(quotation.branch_id).await?;
        assert_revision(&quotation, revision)?;
        require(
            ["confirmed", Quotation::STATUS_SENT_TO_POS].contains(&quotation.status.as_str())
                && quotation.invoiced_at.is_none(),
            "Only confirmed quotations that have not been invoiced can be sent to the POS.",
        )?;
        assert_not_expired(&quotation)?;
        if let Some(customer_id) = quotation.customer_id {
            let is_active = Customer::scoped()
                .await?
                .filter(Customer::is_active.eq(true))
                .filter(Customer::id.eq(customer_id))
                .exists()
                .await?;
            require(
                is_active,
                "The quotation's customer is no longer active. Edit the quotation first.",
            )?;
        }
        let items = items_of(&quotation).await?;
        require(
            !items.iter().any(|item| item.is_unlisted) || unlisted_enabled().await?,
            "This quotation has unlisted items, and unlisted items are disabled for this workspace. Edit the \
             quotation first.",
        )?;
        let warnings = cost_warnings(&quotation).await?;
        require(
            warnings.is_empty() || cost_confirmed,
            format!(
                "{} Explicit approval of these warnings is required.",
                warnings.join(" ")
            ),
        )?;

        release_held_sale(&quotation).await?;
        let vat_enabled = vat_settings::enabled().await?;
        let lines: Vec<Value> = items
            .iter()
            .map(|item| {
                json!({
                    "product_id": item.product_id.filter(|_| !item.is_unlisted),
                    "is_unlisted": item.is_unlisted,
                    "unit_id": item.unit_id.filter(|_| item.is_unlisted),
                    "product_name": item.product_name,
                    "quantity": php::float(item.quantity.clone()),
                    "unit_price": php::float(item.unit_price.clone()),
                    "vat_rate": if vat_enabled { php::float(item.vat_rate.clone()) } else { 0.0 },
                })
            })
            .collect();
        let header = HeldSaleHeader {
            branch_id: quotation.branch_id,
            customer_id: quotation.customer_id,
            note: Some(format!("Quotation {}", quotation.quotation_number)),
            ..HeldSaleHeader::default()
        };
        let held = held_sale_service::hold(&header, &lines).await?;

        let revision = quotation.revision + 1;
        update!(quotation {
            status: Quotation::STATUS_SENT_TO_POS,
            held_sale_id: Some(held.id),
            sent_to_pos_at: Some(clock::now()),
            revision,
        })
        .await?;
        audit_log::record(
            "quotation.sent_to_pos",
            &quotation,
            json!({
                "held_sale": held.reference,
                "cost_warnings_approved": cost_confirmed,
                "cost_warnings": warnings,
            }),
        )
        .await?;

        Ok(quotation)
    })
    .await
}

/// The quotation that a till is about to sell, whatever branch the user is in. `lock` keeps it from
/// being sold twice.
pub async fn for_till(id: u64, branch_id: u64, lock: bool) -> laravel::Result<Quotation> {
    let mut query = everywhere().await?.with(Quotation::items);
    if lock {
        query = query.lock_for_update();
    }
    let refuse = |message: String| Err(CheckoutRejected::because(CheckoutRejected::VALIDATION, message).into());

    let Some(quotation) = query
        .find(id)
        .await?
        .filter(|quotation| quotation.branch_id == branch_id)
    else {
        return refuse("This quotation belongs to another branch, so it cannot be sold at this till.".into());
    };
    if quotation.status == INVOICED || quotation.invoiced_at.is_some() {
        return refuse(format!(
            "Quotation {} has already been invoiced.",
            quotation.quotation_number
        ));
    }
    if quotation.status != Quotation::STATUS_SENT_TO_POS {
        return refuse(format!(
            "Quotation {} was changed after it was sent to the POS. Send it to the POS again, or clear the cart.",
            quotation.quotation_number
        ));
    }

    Ok(quotation)
}

pub async fn mark_invoiced(quotation: &mut Quotation, invoice: &Invoice) -> laravel::Result<()> {
    let revision = quotation.revision + 1;
    update!(quotation {
        status: INVOICED,
        converted_invoice_id: Some(invoice.id),
        invoiced_at: Some(clock::now()),
        revision,
    })
    .await?;
    audit_log::record(
        "quotation.invoiced",
        &*quotation,
        json!({ "invoice_id": invoice.id, "invoice": invoice.invoice_number, "channel": "pos" }),
    )
    .await?;

    Ok(())
}

/// The quotation behind a held sale, if it has one that is still for sale.
pub async fn for_held_sale(held: &HeldSale) -> laravel::Result<Option<Quotation>> {
    everywhere()
        .await?
        .with(Quotation::items)
        .filter(Quotation::held_sale_id.eq(held.id))
        .filter(Quotation::branch_id.eq(held.branch_id))
        .filter(Quotation::status.eq(Quotation::STATUS_SENT_TO_POS))
        .first()
        .await
}

pub fn assert_not_expired(quotation: &Quotation) -> laravel::Result<()> {
    require(
        !quotation.is_expired(),
        "This quotation has expired. Edit its expiry and have it confirmed again before sending it to the POS.",
    )
}

pub fn assert_revision(quotation: &Quotation, revision: i64) -> laravel::Result<()> {
    require(
        i64::from(quotation.revision) == revision,
        "This quotation changed. Reload it and review the latest version.",
    )
}

/// What the seller should know before they sell at the quoted prices: goods that are gone or short,
/// and prices below cost.
pub async fn cost_warnings(quotation: &Quotation) -> laravel::Result<Vec<String>> {
    authorize("invoice").await?;
    accessible_branch(quotation.branch_id).await?;

    let mut warnings = Vec::new();
    for item in items_of(quotation).await? {
        if item.is_unlisted {
            continue;
        }
        let name = &item.product_name;
        let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
        let Some(product) = product.filter(|product| product.is_active && product.deleted_at.is_none()) else {
            warnings.push(format!("{name}: product is no longer available; edit the quotation."));
            continue;
        };
        let lots = StockBatch::everywhere()
            .await?
            .filter(StockBatch::branch_id.eq(quotation.branch_id))
            .filter(StockBatch::product_id.eq(product.id))
            .filter(StockBatch::active().await?)
            .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
            .get()
            .await?;
        let Some(first) = lots.first() else {
            warnings.push(format!(
                "{name}: out of stock at this branch; the sale will take its stock negative and its profit cannot be \
                 verified."
            ));
            continue;
        };

        let available: f64 = lots.iter().map(|lot| php::float(lot.available_quantity.clone())).sum();
        if available + 0.00001 < php::float(item.quantity.clone()) {
            let available = php::number_format_with(available, 4, ".", "");
            warnings.push(format!(
                "{name}: only {} in stock; the sale will take its stock negative.",
                available.trim_end_matches('0').trim_end_matches('.')
            ));
        }
        let costs: Vec<Option<f64>> = lots.iter().map(|lot| mixed::decimal(&lot.batch_cost)).collect();
        if costs.iter().any(|cost| cost.is_none_or(|cost| cost < 0.0)) {
            warnings.push(format!(
                "{name}: cost is unknown for some stock; profit cannot be verified."
            ));
        }
        let (cost, kind) = if product.tracks_batches().await? {
            let highest = costs.into_iter().flatten().reduce(f64::max);

            (highest.unwrap_or(0.0), "lot cost (up to ")
        } else {
            let cost = invoice_cost_service::unit_cost(first).await?;

            (cost.unwrap_or(0.0), "average cost (")
        };
        let unit_price = php::float(item.unit_price.clone());
        if cost > unit_price + 0.00001 {
            warnings.push(format!(
                "{name}: quoted price {} is below current {kind}{}). Selling may make a loss.",
                php::number_format(unit_price, 2),
                php::number_format(cost, 2)
            ));
        }
    }

    Ok(warnings)
}

/// Throws away the held sale that an earlier trip to the till left.
async fn release_held_sale(quotation: &Quotation) -> laravel::Result<()> {
    let Some(held_sale_id) = quotation.held_sale_id else {
        return Ok(());
    };
    let held = HeldSale::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(HeldSale::id.eq(held_sale_id))
    .filter(HeldSale::status.eq("held"))
    .first()
    .await?;

    match held {
        Some(mut held) => held_sale_service::discard(&mut held, None).await,
        None => Ok(()),
    }
}

async fn active_product(id: u64) -> laravel::Result<Product> {
    Product::scoped()
        .await?
        .filter(Product::is_active.eq(true))
        .find_or_fail(id)
        .await
}

async fn locked(id: u64) -> laravel::Result<Quotation> {
    Quotation::scoped().await?.lock_for_update().find_or_fail(id).await
}

/// The quotations of every branch.
async fn everywhere() -> laravel::Result<laravel::db::Builder<Quotation>> {
    Quotation::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await
}

async fn items_of(quotation: &Quotation) -> laravel::Result<Vec<QuotationItem>> {
    QuotationItem::scoped()
        .await?
        .filter(QuotationItem::quotation_id.eq(quotation.id))
        .get()
        .await
}

fn require(condition: bool, message: impl Into<String>) -> laravel::Result<()> {
    if condition {
        Ok(())
    } else {
        Err(exceptions::invalid("quotation", message))
    }
}
