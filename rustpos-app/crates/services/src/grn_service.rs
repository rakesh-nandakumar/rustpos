//! `App\Services\GrnService`: goods received notes (GRNs). A draft changes no stock; confirming it
//! receives the stock, prices the lots and bills the supplier.
//!
//! `header` and `lines` are PHP's `$header` and `$lines` arrays: what the form sent. Several rules
//! depend on whether a key was sent at all, so they stay JSON.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::model::{Fill, create, update};
use laravel::numeric::Decimal;
use laravel::time::civil::{Date, DateTime};
use laravel::validation::Sometimes;
use serde_json::{Value, json};

use crate::batch_service::{self, BatchData};
use crate::customer_credit_limit_service::CREDIT_LIMIT_EXCEEDED;
use crate::grn_discount_calculator::{self, FREE_GOODS_ITEM};
use crate::models::catalog::Product;
use crate::models::inventory::{Grn, GrnItem, StockBatch};
use crate::models::lookups::{GrnStatus, MovementType};
use crate::models::purchasing::{PurchaseOrder, Supplier};
use crate::models::{Branch, BranchStock};
use crate::stock_columns::{cost, price, quantity as units};
use crate::stock_exceptions::StockReferenceException;
use crate::support::json::{PhpJson, numeric, truthy};
use crate::support::pricing::PriceLevels;
use crate::support::{clock, exceptions, lazy, mixed, php, serial_input, shared};
use crate::tenancy::{Scoped, stamps};
use crate::{
    audit_log, cost_tracking, document_number_service, grn_payment_service, grn_prn_credit_service, price_settings,
    purchase_order_service, serial_service, stock_movement_service, supplier_pricing, supplier_service,
    unit_conversion_service,
};

/// Marks a lot that a draft made, so that the goods can be found at the till with their price.
const DRAFT_LOT: &str = "Draft GRN - quantity not yet confirmed";

/// How far two prices may differ and still count as equal.
const TOLERANCE: f64 = 0.0001;

/// The highest price that a line may have.
const MAX_PRICE: f64 = 9_999_999_999.99;

/// The calculated columns of a GRN.
#[derive(Clone, Debug, Fill)]
#[fills(Grn)]
struct Totals {
    discounts: Option<PhpJson>,
    expenses: Option<PhpJson>,
    gross_total: Option<Decimal>,
    free_discount_total: Option<Decimal>,
    line_discount_total: Option<Decimal>,
    bill_discount_total: Option<Decimal>,
    expense_total: Decimal,
    net_total: Option<Decimal>,
    total_cost: Option<Decimal>,
    free_goods_allocation: Option<String>,
}

/// The calculated columns of a line.
#[derive(Clone, Debug, Fill)]
#[fills(GrnItem)]
struct Amounts {
    quantity: Decimal,
    unit_cost: Option<Decimal>,
    batch_cost: Option<Decimal>,
    cost_override: Option<Decimal>,
    free_quantity: Decimal,
    discounts: Option<PhpJson>,
    gross_total: Option<Decimal>,
    free_discount_total: Option<Decimal>,
    line_discount_total: Option<Decimal>,
    bill_discount_total: Option<Decimal>,
    expense_total: Decimal,
    net_total: Option<Decimal>,
    calculated_unit_cost: Option<Decimal>,
    cost_total: Option<Decimal>,
    effective_unit_cost: Option<Decimal>,
    markup_percentage: Option<Decimal>,
    min_sale_price: Option<Decimal>,
    min_sale_price_entered: bool,
    /// Missing while costs are calculated: the line's own limit is kept then.
    discount_limit_price: Sometimes<Option<Decimal>>,
}

struct Pricing {
    totals: Totals,
    items: Vec<Amounts>,
}

/// Saves a new draft.
pub async fn create(header: &Value, lines: &[Value]) -> laravel::Result<Grn> {
    shared::transaction(async |_| {
        assert_supplier_products(mixed::id(&header["supplier_id"]), lines, false).await?;
        let Pricing { totals, items } = price_receipt(header, lines).await?;
        let reference = grn_number(&header["reference"], None).await?;
        let grn_date = grn_date(&header["grn_date"])?;
        let grn_number = document_number_service::next("grn").await?;
        let adjustment = supplier_adjustment_amount(header, totals.net_total.as_ref())?;

        let grn = create!(Grn {
            grn_number,
            branch_id: mixed::id(&header["branch_id"]),
            supplier_document_id: mixed::id(&header["supplier_document_id"]),
            supplier_id: mixed::id(&header["supplier_id"]),
            purchase_order_id: mixed::id(&header["purchase_order_id"]),
            reference: Some(reference.clone()),
            grn_date: Some(grn_date),
            note: text(&header["note"]),
            grn_status_id: GrnStatus::DRAFT as u16,
            payment_details: stored(&header["payment_details"]),
            prn_credit_details: Some(PhpJson(list(&header["prn_credit_details"]))),
            supplier_adjustment_reason: text(&header["supplier_adjustment_reason"]),
            supplier_adjustment_other_reason: other_reason(header),
            supplier_adjustment_amount: price(adjustment)?,
            ..totals
        })
        .await?;

        for (line, amounts) in lines.iter().zip(items) {
            create_line(&grn, line, amounts).await?;
        }

        audit_log::record(
            "grn.created",
            &grn,
            json!({
                "grn_number": grn.grn_number,
                "branch": branch_name(&grn).await?,
                "reference": reference,
                "items_count": lines.len(),
                "note": header["note"],
                "status": "draft",
            }),
        )
        .await?;

        Ok(grn)
    })
    .await
}

/// Adds a line to a new draft, with an empty lot that holds its prices.
///
/// The lot gets its own number when it's made. A line has none.
async fn create_line(grn: &Grn, line: &Value, amounts: Amounts) -> laravel::Result<()> {
    let limit = match &amounts.discount_limit_price {
        Sometimes::Present(limit) => limit.clone(),
        Sometimes::Missing => line_price(&line["discount_limit_price"])?,
    };
    let cost_total = amounts.cost_total.clone();
    let mut item = create!(GrnItem {
        grn_id: grn.id,
        product_id: mixed::id(&line["product_id"]),
        unit_id: mixed::id(&line["unit_id"]),
        expiry_date: day(&line["expiry_date"])?,
        manufacture_date: day(&line["manufacture_date"])?,
        serial_numbers: stored(&line["serial_numbers"]),
        sale_price: line_price(&line["sale_price"])?,
        discount_limit_price: limit,
        ..amounts
    })
    .await?;
    if line["sale_price"].is_null() {
        return Ok(());
    }

    let product = lazy::one_with_trashed(None, item.product_id).await?;
    let quantity = mixed::float(&line["quantity"]);
    let base_quantity = base_quantity(product.as_ref(), mixed::id(&line["unit_id"]), quantity).await?;
    let Some(product) = product else {
        return Err(exceptions::exception(
            "ErrorException",
            "Attempt to read property \"is_batch_tracked\" on null",
        ));
    };

    let is_tracked = product.tracks_batches().await?;
    let lot = BatchData {
        manufacture_date: item.manufacture_date.filter(|_| is_tracked),
        expiry_date: item.expiry_date.filter(|_| is_tracked),
        batch_cost: base_cost(cost_total.as_ref(), base_quantity),
        sale_price: Some(mixed::float(&line["sale_price"])),
        discount_limit_price: blank_to_null(&line["discount_limit_price"]).map(mixed::float),
        min_sale_price: Some(&line["min_sale_price"])
            .filter(|minimum| !minimum.is_null())
            .map(mixed::float),
        notes: is_tracked.then(|| DRAFT_LOT.to_owned()),
        ..lot_of(grn, &item)
    };
    let batch = receive_lot(&lot, is_tracked).await?;
    update!(item {
        stock_batch_id: Some(batch.id)
    })
    .await
    .map(|_| ())
}

/// Replaces a draft's header and lines. It moves no stock.
pub async fn update_draft(grn: &Grn, header: &Value, lines: &[Value], expenses: &Value) -> laravel::Result<Grn> {
    shared::transaction(async |_| {
        let mut grn = locked(grn.id).await?;
        if !grn.is_draft() {
            return Err(exceptions::invalid_argument("Only draft GRNs can be edited."));
        }

        let supplier_id = header
            .get("supplier_id")
            .map_or(grn.supplier_id, |supplier_id| mixed::id(supplier_id));
        assert_supplier_products(supplier_id, lines, false).await?;

        let mut priced = json!({
            "discounts": grn.discounts.as_ref().map_or_else(|| json!([]), |discounts| discounts.0.clone()),
            "free_goods_allocation": grn.free_goods_allocation,
            "expenses": expenses,
        });
        if let (Some(priced), Some(header)) = (priced.as_object_mut(), header.as_object()) {
            priced.extend(header.clone());
        }
        let Pricing { mut totals, items } = price_receipt(&priced, lines).await?;
        totals.expenses = Some(PhpJson(list(expenses)));
        let adjustment = supplier_adjustment_amount(header, totals.net_total.as_ref())?;
        save_draft_header(&mut grn, header, supplier_id, totals, adjustment).await?;

        save_draft_lines(&grn, lines, items).await?;
        for item in items_of(&grn).await? {
            refresh_draft_lot(&grn, item).await?;
        }

        audit_log::record(
            "grn.updated",
            &grn,
            json!({ "grn_number": grn.grn_number, "items_count": lines.len() }),
        )
        .await?;

        Grn::scoped().await?.find_or_fail(grn.id).await
    })
    .await
}

/// Writes the fields that `header` has. The others keep their value.
async fn save_draft_header(
    grn: &mut Grn,
    header: &Value,
    supplier_id: Option<u64>,
    totals: Totals,
    adjustment: f64,
) -> laravel::Result<()> {
    // A GRN always has a number: when the form clears it, it keeps the one it has.
    let reference = match header.get("reference") {
        Some(typed) if !mixed::blank(typed) => Some(grn_number(typed, Some(grn.id)).await?),
        _ => None,
    };
    let branch_id = match &header["branch_id"] {
        Value::Null => grn.branch_id,
        branch_id => mixed::id(branch_id),
    };
    let moved = supplier_id != grn.supplier_id || branch_id != grn.branch_id;

    let mut changes = grn
        .update()
        .fill(totals)
        .supplier_adjustment_other_reason(other_reason(header))
        .supplier_adjustment_amount(price(adjustment)?);
    if let Some(branch_id) = header.get("branch_id") {
        changes = changes.branch_id(mixed::id(branch_id));
    }
    if header.get("supplier_id").is_some() {
        changes = changes.supplier_id(supplier_id);
    }
    if let Some(purchase_order_id) = header.get("purchase_order_id") {
        changes = changes.purchase_order_id(mixed::id(purchase_order_id));
    }
    if let Some(note) = header.get("note") {
        changes = changes.note(text(note));
    }
    if let Some(reason) = header.get("supplier_adjustment_reason") {
        changes = changes.supplier_adjustment_reason(text(reason));
    }
    if let Some(reference) = reference {
        changes = changes.reference(Some(reference));
    }
    if let Some(date) = header.get("grn_date") {
        changes = changes.grn_date(Some(grn_date(date)?));
    }
    if let Some(details) = header.get("payment_details") {
        changes = changes.payment_details(stored(details));
    }
    if let Some(details) = header.get("prn_credit_details") {
        changes = changes.prn_credit_details(stored(details));
    } else if moved {
        // The credits chosen belong to the old supplier and branch.
        changes = changes.prn_credit_details(Some(PhpJson(json!([]))));
    }

    changes.await.map(|_| ())
}

/// Updates the lines that are still there, adds the new ones and deletes the rest.
async fn save_draft_lines(grn: &Grn, lines: &[Value], items: Vec<Amounts>) -> laravel::Result<()> {
    let mut originals: HashMap<u64, GrnItem> = items_of(grn).await?.into_iter().map(|item| (item.id, item)).collect();
    let mut kept = Vec::with_capacity(lines.len());
    for (line, amounts) in lines.iter().zip(items) {
        let product_id = mixed::id(&line["product_id"]);
        // Only the same product keeps its unit. Any other gets the base unit of its own.
        let original = mixed::id(&line["source_item_id"])
            .filter(|id| originals.get(id).is_some_and(|item| item.product_id == product_id))
            .and_then(|id| originals.remove(&id));

        let Some(mut item) = original else {
            let limit = match &amounts.discount_limit_price {
                Sometimes::Present(limit) => limit.clone(),
                Sometimes::Missing => line_price(empty_to_null(&line["discount_limit_price"]))?,
            };
            let item = create!(GrnItem {
                grn_id: grn.id,
                product_id,
                expiry_date: day(&line["expiry_date"])?,
                manufacture_date: day(&line["manufacture_date"])?,
                serial_numbers: stored(&line["serial_numbers"]),
                sale_price: line_price(empty_to_null(&line["sale_price"]))?,
                discount_limit_price: limit,
                ..amounts
            })
            .await?;
            kept.push(item.id);
            continue;
        };

        let mut changes = item.update();
        if let Some(date) = line.get("expiry_date") {
            changes = changes.expiry_date(day(date)?);
        }
        if let Some(date) = line.get("manufacture_date") {
            changes = changes.manufacture_date(day(date)?);
        }
        if let Some(serials) = line.get("serial_numbers") {
            changes = changes.serial_numbers(stored(serials));
        }
        if let Some(selling) = line.get("sale_price") {
            changes = changes.sale_price(line_price(empty_to_null(selling))?);
        }
        if let Some(limit) = line.get("discount_limit_price") {
            changes = changes.discount_limit_price(line_price(empty_to_null(limit))?);
        }
        changes.fill(amounts).await?;
        kept.push(item.id);
    }

    GrnItem::scoped()
        .await?
        .filter(GrnItem::grn_id.eq(grn.id))
        .filter(!GrnItem::id.is_in(kept))
        .delete()
        .await?;

    Ok(())
}

/// Gives a draft's line its empty lot, or the lot it has its new prices.
async fn refresh_draft_lot(grn: &Grn, mut item: GrnItem) -> laravel::Result<()> {
    let Some(product) = lazy::one_with_trashed::<Product>(None, item.product_id).await? else {
        return Ok(());
    };
    let Some(sale_price) = mixed::decimal(&item.sale_price) else {
        return Ok(());
    };

    let quantity = php::float(item.quantity.clone());
    let base_quantity = base_quantity(Some(&product), item.unit_id, quantity).await?;
    let is_tracked = product.tracks_batches().await?;
    let lot = BatchData {
        manufacture_date: item.manufacture_date.filter(|_| is_tracked),
        expiry_date: item.expiry_date.filter(|_| is_tracked),
        // PHP takes the price of one unit for the line's total here. Confirming works it out again.
        batch_cost: base_cost(item.batch_cost.as_ref(), base_quantity),
        sale_price: Some(sale_price),
        discount_limit_price: mixed::decimal(&item.discount_limit_price),
        min_sale_price: entered_minimum_of(&item),
        notes: Some(DRAFT_LOT.to_owned()),
        ..lot_of(grn, &item)
    };

    if let Some(mut batch) = draft_lot_of(&item).await? {
        batch_service::update_from_grn(&mut batch, &lot).await?;

        return Ok(());
    }
    let batch = receive_lot(&lot, is_tracked).await?;
    update!(item {
        stock_batch_id: Some(batch.id)
    })
    .await
    .map(|_| ())
}

/// Receives a draft's goods: the stock movements, and the lots that own the stock's prices.
///
/// Every line makes one lot, with or without serials. It holds the selling price, how low a cashier
/// may go, and what a unit really cost. A line without a selling price is refused, since the till
/// can't sell from a lot that has none.
pub async fn confirm(grn: &mut Grn, confirmed_by_user_id: u64) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *grn = locked(grn.id).await?;
        if !grn.is_draft() {
            return Err(exceptions::invalid_argument("Only draft GRNs can be confirmed."));
        }
        assert_receivable(grn).await?;

        let mut items = items_of(grn).await?;
        let branch = branch_name(grn).await?;

        // Everything is worked out again: neither the ledger nor the value of the stock ever comes
        // from totals that a draft saved.
        let header = json!({
            "discounts": grn.discounts,
            "free_goods_allocation": grn.free_goods_allocation,
            "expenses": grn.expenses,
        });
        let lines: Vec<Value> = items.iter().map(line_of).collect();
        let pricing = price_receipt(&header, &lines).await?;
        let mut priced = grn.clone();
        priced.net_total = pricing.totals.net_total.clone();
        priced.expense_total = pricing.totals.expense_total.clone();
        priced.total_cost = pricing.totals.total_cost.clone();

        // PHP leaves the supplier out here, so an adjustment above 0 is always refused.
        let adjustment = json!({
            "supplier_adjustment_amount": php::float(grn.supplier_adjustment_amount.clone()),
            "supplier_adjustment_reason": grn.supplier_adjustment_reason,
            "supplier_adjustment_other_reason": grn.supplier_adjustment_other_reason,
        });
        supplier_adjustment_amount(&adjustment, priced.total_cost.as_ref())?;
        let supplier_payable = priced.supplier_payable_cents() as f64 / 100.0;
        let credits = grn_prn_credit_service::apply(&priced).await?;
        let payments = grn_payment_service::allocations_for_confirmation(&priced, credits.cents).await?;
        let settled = grn_payment_service::settled_amount(&payments);

        let mut received = BTreeMap::new();
        let mut summaries = Vec::with_capacity(items.len());
        for (item, amounts) in items.iter_mut().zip(pricing.items) {
            let line = receive_line(grn, item, amounts, branch.as_deref()).await?;
            *received.entry(item.product_id.unwrap_or_default()).or_insert(0.0) += line.base_quantity;
            summaries.push(line.summary);
        }

        if let Some(supplier_id) = grn.supplier_id
            && supplier_payable > 0.0
        {
            bill_supplier(grn, supplier_id, supplier_payable, settled).await?;
        }
        if let Some(purchase_order_id) = grn.purchase_order_id {
            let mut order = PurchaseOrder::scoped().await?.find_or_fail(purchase_order_id).await?;
            purchase_order_service::apply_grn_receipt(&mut order, &received).await?;
        }

        let prn_credit_details = credits.details.map(PhpJson).or(grn.prn_credit_details.clone());
        update!(grn {
            prn_credit_details,
            grn_status_id: GrnStatus::CONFIRMED as u16,
            confirmed_by: Some(confirmed_by_user_id),
            confirmed_at: Some(clock::now()),
            ..pricing.totals
        })
        .await?;
        Box::pin(grn_payment_service::create_for_confirmed_grn(grn, &payments)).await?;

        audit_log::record(
            "grn.confirmed",
            &*grn,
            json!({
                "grn_number": grn.grn_number,
                "branch": branch,
                "items_count": items.len(),
                "items": summaries,
                "discounts": grn.discounts,
                "expenses": grn.expenses,
                "free_goods_allocation": grn.free_goods_allocation,
                "net_total": fixed(&grn.net_total, 2),
                "supplier_debit": supplier_payable,
                "supplier_adjustment_reason": grn.supplier_adjustment_reason,
                "supplier_adjustment_other_reason": grn.supplier_adjustment_other_reason,
                "supplier_adjustment_amount": fixed(&Some(grn.supplier_adjustment_amount.clone()), 2),
                "supplier_payable": supplier_payable,
            }),
        )
        .await?;

        Ok(())
    })
    .await
}

/// Goods can only be received against an order that somebody has confirmed: a draft may hold
/// quantities that nobody reviewed yet.
async fn assert_receivable(grn: &Grn) -> laravel::Result<()> {
    let Some(order) = lazy::one::<PurchaseOrder>(None, grn.purchase_order_id).await? else {
        return Ok(());
    };
    if order.is_receivable().await? {
        return Ok(());
    }
    let status = order
        .current_status()
        .await?
        .map(|status| status.name)
        .unwrap_or_default();

    Err(exceptions::invalid_argument(format!(
        "Purchase order {} is {status} and cannot be received — only a confirmed, sent or partially received order can \
         be received via GRN.",
        order.po_number
    )))
}

struct ReceivedLine {
    base_quantity: f64,
    /// The line's part of the audit entry.
    summary: Value,
}

async fn receive_line(
    grn: &Grn,
    item: &mut GrnItem,
    amounts: Amounts,
    branch_name: Option<&str>,
) -> laravel::Result<ReceivedLine> {
    let branch_id = grn.branch_id.unwrap_or_default();
    let product_id = item.product_id.unwrap_or_default();
    BranchStock::everywhere()
        .await?
        .filter(BranchStock::branch_id.eq(branch_id))
        .filter(BranchStock::product_id.eq(product_id))
        .lock_for_update()
        .first()
        .await?;

    let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
    let product = product.as_ref();
    let name = product.map_or_else(|| format!("Product#{product_id}"), |product| product.name.clone());
    let quantity = php::float(amounts.quantity.clone());
    let base_quantity = base_quantity(product, item.unit_id, quantity).await?;

    let entered_cost = amounts
        .batch_cost
        .clone()
        .or(amounts.unit_cost.clone())
        .or(amounts.cost_override.clone())
        .map(php::float);
    let purchase_cost = cost_tracking::validate_receipt(&json!(entered_cost)).await?;
    let unit_cost = base_cost(amounts.cost_total.as_ref(), base_quantity).filter(|_| purchase_cost.is_some());

    let Some(sale_price) = mixed::decimal(&item.sale_price).filter(|price| *price > 0.0) else {
        let message =
            format!("Product {name}: no sale price on file — set a selling price on this GRN line before confirming.");
        return Err(StockReferenceException::lot(item.product_id, message).into());
    };
    update!(item { ..amounts }).await?;

    let (tracks_batches, tracks_serials, tracks_expiry) = match product {
        Some(product) => (
            product.tracks_batches().await?,
            product.tracks_serials().await?,
            product.tracks_expiry().await?,
        ),
        None => (false, false, false),
    };
    let lot = BatchData {
        manufacture_date: item.manufacture_date.filter(|_| tracks_batches),
        expiry_date: item.expiry_date.filter(|_| tracks_batches),
        received_quantity: base_quantity,
        batch_cost: unit_cost,
        sale_price: Some(sale_price),
        discount_limit_price: mixed::decimal(&item.discount_limit_price),
        // Only a minimum that somebody entered goes on the lot. Any other is worked out from the
        // lot's cost of the day.
        min_sale_price: entered_minimum_of(item),
        ..lot_of(grn, item)
    };
    let batch = match draft_lot_of(item).await? {
        Some(mut batch) => batch_service::update_from_grn(&mut batch, &lot).await?,
        None => receive_lot(&lot, tracks_batches).await?,
    };
    update!(item {
        stock_batch_id: Some(batch.id)
    })
    .await?;

    let serial_ids = receive_serials(item, &name, base_quantity, batch.id, branch_id, tracks_serials).await?;
    // The till picks what expires first, so it needs a date on every receipt of such a product.
    if tracks_batches && tracks_expiry && item.expiry_date.is_none() {
        let message = format!(
            "Product {name}: expected an expiry date but received none — set the expiry date on this GRN line before \
             confirming."
        );
        return Err(StockReferenceException::expiry(item.product_id, message).into());
    }

    let movement = stock_movement_service::record(
        branch_id,
        product_id,
        MovementType::PURCHASE,
        base_quantity,
        unit_cost,
        Some(Grn::PHP_CLASS),
        Some(grn.id),
        Some(&grn.grn_number),
        None,
        Some(&name),
        branch_name,
        Some(batch.id),
        false,
    )
    .await?;
    if !serial_ids.is_empty() {
        serial_service::link_to_movement(&movement, &serial_ids).await?;
    }

    // What this receipt charged and sells for is where the product's next GRN starts.
    if price_settings::cost_calculated().await? {
        let charged = mixed::decimal(&item.batch_cost).or(mixed::decimal(&item.unit_cost));
        supplier_pricing::record_receipt(product_id, charged, Some(sale_price)).await?;
    }

    Ok(ReceivedLine {
        base_quantity,
        summary: json!({
            "product": name,
            "qty": quantity,
            "batch": batch.internal_batch_number,
            "sale_price": sale_price,
            "free_quantity": php::float(item.free_quantity.clone()),
            "discounts": item.discounts,
            "net_total": fixed(&item.net_total, 2),
            "bill_discount_total": fixed(&item.bill_discount_total, 2),
            "cost_price": fixed(&item.effective_unit_cost, 6),
            "cost_price_entered": item.cost_override.is_some(),
            "min_sale_price": fixed(&item.min_sale_price, 2),
            "min_sale_price_entered": item.min_sale_price_entered,
            "discount_limit_price": fixed(&item.discount_limit_price, 2),
        }),
    })
}

/// Creates the line's serials: one for each unit, or none at all. A product that is tracked by
/// serials always needs them.
async fn receive_serials(
    item: &GrnItem,
    product_name: &str,
    base_quantity: f64,
    stock_batch_id: u64,
    branch_id: u64,
    is_required: bool,
) -> laravel::Result<Vec<u64>> {
    let numbers = serial_input::numbers(&json!(item.serial_numbers));
    if numbers.is_empty() && !is_required {
        return Ok(Vec::new());
    }
    if numbers.is_empty() || (numbers.len() as f64 - base_quantity).abs() > TOLERANCE {
        let message = format!(
            "Product {product_name}: expected {} serial number(s) but received {}",
            php::float_to_string(base_quantity),
            numbers.len()
        );
        return Err(StockReferenceException::serial(item.product_id, message).into());
    }

    let product_id = item.product_id.unwrap_or_default();
    let serials = serial_service::create_from_grn(product_id, Some(stock_batch_id), branch_id, &numbers).await?;

    Ok(serials.iter().map(|serial| serial.id).collect())
}

/// Adds the receipt to what we owe the supplier, within their credit limit.
///
/// What is paid on receipt lowers the exposure. A cheque does only once it's cleared.
async fn bill_supplier(grn: &Grn, supplier_id: u64, payable: f64, settled: f64) -> laravel::Result<()> {
    let supplier = Supplier::scoped().await?.find_or_fail(supplier_id).await?;
    let exposure = payable - settled;
    if supplier_service::is_over_limit(&supplier, exposure) {
        let owed = php::float(supplier.outstanding_balance.clone()) + exposure;

        return Err(exceptions::exception(
            CREDIT_LIMIT_EXCEEDED,
            format!(
                "Receiving this GRN would take {} to Rs. {} owed, over their credit limit of Rs. {}.",
                supplier.name,
                php::number_format(owed, 2),
                php::number_format(php::float(supplier.credit_limit.clone()), 2),
            ),
        ));
    }

    let note = format!("GRN {} received", grn.grn_number);
    supplier_service::debit(&supplier, payable, grn, Some(&note)).await?;

    Ok(())
}

/// Deletes a GRN, and takes its stock and its bill back if it was confirmed. The row stays, with
/// the status Deleted.
pub async fn delete(grn: &mut Grn, deleted_by_user_id: u64) -> laravel::Result<()> {
    shared::transaction(async |_| {
        *grn = locked(grn.id).await?;
        if grn.is_deleted() {
            return Err(exceptions::invalid_argument("GRN is already deleted."));
        }

        let stock_reversed = grn.is_confirmed();
        if stock_reversed {
            grn_prn_credit_service::release(grn).await?;
        }
        let items = items_of(grn).await?;
        let branch = branch_name(grn).await?;
        if stock_reversed {
            let owed = reverse_lines(grn, &items, branch.as_deref()).await?;
            if let Some(supplier_id) = grn.supplier_id
                && owed > 0.0
            {
                let supplier = Supplier::scoped().await?.find_or_fail(supplier_id).await?;
                let note = format!("Reversal of GRN {} deletion", grn.grn_number);
                supplier_service::credit(&supplier, owed, &*grn, Some(&note)).await?;
            }
        }

        let status = GrnStatus::scoped().await?.find(grn.grn_status_id).await?;
        audit_log::record_with(
            "grn.deleted",
            &*grn,
            json!({
                "grn_number": grn.grn_number,
                "branch": branch,
                "previous_status": status.map_or_else(|| "unknown".to_owned(), |status| status.name),
                "items_count": items.len(),
                "stock_reversed": stock_reversed,
            }),
            Some(deleted_by_user_id),
            None,
        )
        .await?;

        // PHP saves this without events, so nobody becomes the row's last editor.
        grn.update_values(stamps::touch(laravel::db::values! {
            grn_status_id: GrnStatus::DELETED as u16,
            deleted_by: deleted_by_user_id,
            deleted_at: clock::now(),
        }))
        .await?;

        Ok(())
    })
    .await
}

/// Takes a confirmed receipt's stock back, and returns what we owed for it.
async fn reverse_lines(grn: &Grn, items: &[GrnItem], branch_name: Option<&str>) -> laravel::Result<f64> {
    // GRNs from before the totals were stored are worth what their lines say.
    let has_totals = grn.total_cost.is_some();
    let mut owed = if has_totals {
        grn.supplier_payable_cents() as f64 / 100.0
    } else {
        0.0
    };
    let note = format!("Admin deletion reversal of GRN {}", grn.grn_number);

    for item in items {
        let product_id = item.product_id.unwrap_or_default();
        let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
        let quantity = php::float(item.quantity.clone());
        let base_quantity = base_quantity(product.as_ref(), item.unit_id, quantity).await?;
        // Before a line had a cost of its own, its stock was worth what was owed for it.
        let stock_value = mixed::decimal(&item.cost_total).or(mixed::decimal(&item.net_total));

        if let Some(mut batch) = lazy::one::<StockBatch>(None, item.stock_batch_id).await? {
            if has_totals {
                batch_service::reverse_receipt(&mut batch, base_quantity, stock_value).await?;
            } else {
                batch_service::consume(&mut batch, base_quantity).await?;
            }
        }

        let unit_cost = if item.bill_discount_total.is_some() {
            stock_value.map(|value| php::round(value / base_quantity, 6))
        } else {
            mixed::decimal(&item.unit_cost)
        };
        let name = product.map_or_else(|| format!("Product#{product_id}"), |product| product.name);
        stock_movement_service::record(
            grn.branch_id.unwrap_or_default(),
            product_id,
            MovementType::GRN_REVERSAL,
            -base_quantity,
            unit_cost,
            Some(Grn::PHP_CLASS),
            Some(grn.id),
            Some(&grn.grn_number),
            Some(&note),
            Some(&name),
            branch_name,
            item.stock_batch_id,
            false,
        )
        .await?;

        if !has_totals && let Some(unit_cost) = mixed::decimal(&item.unit_cost) {
            owed += unit_cost * quantity;
        }
    }

    Ok(owed)
}

/// Why a product can't be received from a supplier. `owner` is `None` when it has no supplier.
pub fn wrong_supplier_message(product: &str, owner: Option<&str>, supplier: &str) -> String {
    match owner {
        None => format!(
            "\"{product}\" has no supplier set, so it cannot be received from {supplier}. Add it under Suppliers → \
             {supplier} → Add products first."
        ),
        Some(owner) => format!(
            "\"{product}\" is bought from {owner}, not {supplier}. Choose {owner} for this GRN, or add the goods from \
             {supplier} as a separate product."
        ),
    }
}

/// A product has one supplier, and no other supplier's GRN can receive it. The same goods from
/// another supplier are a product of their own.
///
/// With `own_only`, as the GRN screen asks, a product without a supplier is refused too.
pub async fn assert_supplier_products(
    supplier_id: Option<u64>,
    lines: &[Value],
    own_only: bool,
) -> laravel::Result<()> {
    let product_ids: Vec<Option<u64>> = lines.iter().map(|line| mixed::id(&line["product_id"])).collect();
    let wanted: HashSet<u64> = product_ids.iter().copied().flatten().collect();
    let Some(supplier_id) = supplier_id.filter(|_| !wanted.is_empty()) else {
        return Ok(());
    };

    let mut foreign = Product::supplier_id.is_not_null() & Product::supplier_id.ne(supplier_id);
    if own_only {
        foreign = foreign | Product::supplier_id.is_null();
    }
    let others = Product::with_trashed()
        .await?
        .filter(Product::id.is_in(wanted.into_iter().collect::<Vec<_>>()))
        .filter(foreign)
        .order_by(Product::id.asc())
        .get()
        .await?;
    let Some(first) = others.first() else {
        return Ok(());
    };

    let supplier: Option<Supplier> = lazy::one_with_trashed(None, supplier_id).await?;
    let supplier = supplier.map(|supplier| supplier.name).unwrap_or_default();
    let owner = match first.supplier_id {
        Some(owner_id) => {
            let owner: Option<Supplier> = lazy::one_with_trashed(None, owner_id).await?;

            Some(owner.map_or_else(|| "another supplier".to_owned(), |owner| owner.name))
        }
        None => None,
    };
    let index = product_ids
        .iter()
        .position(|id| *id == Some(first.id))
        .unwrap_or_default();
    let mut message = wrong_supplier_message(&first.name, owner.as_deref(), &supplier);
    if others.len() > 1 {
        message += &format!(" {} more line(s) have the same problem.", others.len() - 1);
    }

    Err(exceptions::invalid(format!("items.{index}.product_id"), message))
}

/// The prices entered on a line must be in order before anything is saved: Minimum Selling Price,
/// then Cashier Discount Limit, then Selling Price.
///
/// [`assert_pricing`] also checks a minimum that comes from the cost, once the cost is known.
pub fn assert_price_levels(lines: &[Value]) -> laravel::Result<()> {
    for (index, line) in lines.iter().enumerate() {
        let row = format!("Line {}", index + 1);
        let refuse = |field: &str, problem: &str| {
            Err(exceptions::invalid(
                format!("items.{index}.{field}"),
                format!("{row}: {problem}"),
            ))
        };
        let limit = blank_to_null(&line["discount_limit_price"]);
        let minimum = entered_minimum(line);
        let selling = blank_to_null(&line["sale_price"]).and_then(numeric);

        for (field, value, name) in [
            ("discount_limit_price", limit, "cashier discount limit"),
            ("min_sale_price", minimum, "minimum selling price"),
        ] {
            let is_amount = |value: &Value| {
                numeric(value).is_some_and(|value| value.is_finite() && (0.0..=MAX_PRICE).contains(&value))
            };
            if value.is_some_and(|value| !is_amount(value)) {
                return refuse(field, &format!("the {name} must be a valid amount."));
            }
        }

        let (limit, minimum) = (limit.map(mixed::float), minimum.map(mixed::float));
        let is_above = |price: Option<f64>, ceiling: Option<f64>| matches!((price, ceiling), (Some(price), Some(ceiling)) if price > ceiling + TOLERANCE);
        if is_above(limit, selling) {
            return refuse(
                "discount_limit_price",
                "the cashier discount limit cannot be above the selling price.",
            );
        }
        if is_above(minimum, selling) {
            return refuse(
                "min_sale_price",
                "the minimum selling price cannot be above the selling price.",
            );
        }
        if matches!((limit, minimum), (Some(limit), Some(minimum)) if limit < minimum - TOLERANCE) {
            return refuse(
                "discount_limit_price",
                "the cashier discount limit cannot be below the minimum selling price.",
            );
        }
    }

    Ok(())
}

/// Refuses what saving these lines would refuse, without saving anything, so that a form can show
/// the problem.
pub async fn assert_pricing(header: &Value, lines: &[Value]) -> laravel::Result<()> {
    price_receipt(header, lines).await.map(|_| ())
}

/// `price()`: works out every amount of a receipt.
async fn price_receipt(header: &Value, lines: &[Value]) -> laravel::Result<Pricing> {
    // With entered costs, free goods stay on their own item and lines have no price levels.
    let is_calculated = price_settings::cost_calculated().await?;
    let free_goods = if is_calculated {
        header["free_goods_allocation"].as_str()
    } else {
        Some(FREE_GOODS_ITEM)
    };
    // They keep a Last Price where the workspace has one.
    let has_last_prices = !is_calculated && price_settings::last_prices().await?;
    if is_calculated || has_last_prices {
        assert_price_levels(lines)?;
    }

    let has_costs = cost_tracking::enabled().await?;
    if !has_costs && (truthy(&header["discounts"]) || lines.iter().any(|line| truthy(&line["discounts"]))) {
        return Err(exceptions::invalid(
            "discounts",
            "Supplier discounts require purchase cost tracking to be enabled.",
        ));
    }
    let mut lines = lines.to_vec();
    for line in lines.iter_mut().filter_map(Value::as_object_mut) {
        // Nobody can type over a calculated Cost Price.
        line.insert("cost_override".to_owned(), Value::Null);
        if !has_costs {
            line.insert("unit_cost".to_owned(), Value::Null);
            line.insert("batch_cost".to_owned(), Value::Null);
        }
    }

    let expenses = list(&header["expenses"]);
    let calculation = grn_discount_calculator::calculate(&lines, &header["discounts"], free_goods, &expenses)?;

    let product_ids: Vec<u64> = lines.iter().filter_map(|line| mixed::id(&line["product_id"])).collect();
    let products: HashMap<u64, Product> = Product::with_trashed()
        .await?
        .filter(Product::id.is_in(product_ids))
        .get()
        .await?
        .into_iter()
        .map(|product| (product.id, product))
        .collect();

    let mut items = Vec::with_capacity(lines.len());
    for (index, (item, line)) in calculation.items.into_iter().zip(&lines).enumerate() {
        let mut amounts = amounts_of(item)?;
        if is_calculated {
            let product = mixed::id(&line["product_id"]).and_then(|id| products.get(&id));
            price_levels(&mut amounts, index, line, product).await?;
        } else {
            // Without a Last Price, the till uses the Selling Price.
            let limit = blank_to_null(&line["discount_limit_price"]).and_then(numeric);
            let limit = limit.filter(|_| has_last_prices).map(price).transpose()?;
            amounts.discount_limit_price = Sometimes::Present(limit);
        }
        items.push(amounts);
    }

    let header = calculation.header;
    let totals = Totals {
        discounts: Some(PhpJson(Value::from(header.discounts))),
        expenses: Some(PhpJson(header.expenses)),
        gross_total: header.gross_total.map(price).transpose()?,
        free_discount_total: Some(price(header.free_discount_total)?),
        line_discount_total: Some(price(header.line_discount_total)?),
        bill_discount_total: Some(price(header.bill_discount_total)?),
        expense_total: price(header.expense_total)?,
        net_total: header.net_total.map(price).transpose()?,
        total_cost: header.total_cost.map(price).transpose()?,
        free_goods_allocation: Some(header.free_goods_allocation.to_owned()),
    };

    Ok(Pricing { totals, items })
}

/// The line's columns, with no price levels yet.
fn amounts_of(item: grn_discount_calculator::Item) -> laravel::Result<Amounts> {
    Ok(Amounts {
        quantity: units(item.quantity)?,
        unit_cost: item.unit_cost.map(price).transpose()?,
        batch_cost: item.batch_cost.map(price).transpose()?,
        cost_override: item.cost_override.map(cost).transpose()?,
        free_quantity: units(item.free_quantity)?,
        discounts: Some(PhpJson(Value::from(item.discounts))),
        gross_total: item.gross_total.map(price).transpose()?,
        free_discount_total: item.free_discount_total.map(price).transpose()?,
        line_discount_total: item.line_discount_total.map(price).transpose()?,
        bill_discount_total: Some(price(item.bill_discount_total)?),
        expense_total: price(item.expense_total)?,
        net_total: Some(price(item.net_total)?),
        calculated_unit_cost: Some(cost(item.calculated_unit_cost)?),
        cost_total: Some(cost(item.cost_total)?),
        effective_unit_cost: Some(cost(item.effective_unit_cost)?),
        markup_percentage: None,
        min_sale_price: None,
        min_sale_price_entered: false,
        discount_limit_price: Sometimes::Missing,
    })
}

/// Gives a line its markup and its minimum, entered or worked out from its cost, and checks that
/// its prices are in order.
async fn price_levels(
    amounts: &mut Amounts,
    index: usize,
    line: &Value,
    product: Option<&Product>,
) -> laravel::Result<()> {
    // Selling prices are for the base unit, whatever unit the goods came in.
    let factor = base_quantity(product, mixed::id(&line["unit_id"]), 1.0).await?;
    let unit_cost = mixed::decimal(&amounts.effective_unit_cost)
        .filter(|_| factor > 0.0)
        .map(|cost| cost / factor);
    let markup = product.and_then(|product| product.markup_percentage.clone());
    let markup_percentage = markup.clone().map(php::float);

    let entered = entered_minimum(line).map(|minimum| php::round(mixed::float(minimum), 2));
    let minimum = entered.or_else(|| PriceLevels::minimum_price(unit_cost, markup_percentage));
    let source = match (entered, markup_percentage) {
        (Some(_), _) => String::new(),
        (None, None) => " (the Cost Price: the product has no markup)".to_owned(),
        (None, Some(markup)) => {
            let markup = php::number_format_with(markup, 2, ".", "");

            format!(
                " (Cost Price + {}% markup)",
                markup.trim_end_matches('0').trim_end_matches('.')
            )
        }
    };
    amounts.markup_percentage = markup;
    amounts.min_sale_price_entered = entered.is_some();
    amounts.min_sale_price = minimum.map(price).transpose()?;

    assert_levels_in_order(index, line, minimum, &source)
}

/// Checks the line's prices against the minimum it will have. `source` says in the message how that
/// was worked out, and is empty when it was entered.
fn assert_levels_in_order(index: usize, line: &Value, minimum: Option<f64>, source: &str) -> laravel::Result<()> {
    let selling = blank_to_null(&line["sale_price"]).and_then(numeric);
    let (Some(selling), Some(minimum)) = (selling, minimum) else {
        return Ok(());
    };
    let row = index + 1;
    let money = |amount: f64| php::number_format(amount, 2);

    if selling < minimum - TOLERANCE {
        return Err(exceptions::invalid(
            format!("items.{index}.sale_price"),
            format!(
                "Line {row}: the selling price of {} is below the minimum selling price of {}{source}. Raise the \
                 selling price, or enter a lower minimum selling price.",
                money(selling),
                money(minimum)
            ),
        ));
    }
    let limit = blank_to_null(&line["discount_limit_price"]).and_then(numeric);
    if let Some(limit) = limit.filter(|limit| *limit < minimum - TOLERANCE) {
        return Err(exceptions::invalid(
            format!("items.{index}.discount_limit_price"),
            format!(
                "Line {row}: the cashier discount limit of {} is below the minimum selling price of {}{source}.",
                money(limit),
                money(minimum)
            ),
        ));
    }

    Ok(())
}

/// What the supplier takes off the bill, for a stated reason.
fn supplier_adjustment_amount(header: &Value, net_total: Option<&Decimal>) -> laravel::Result<f64> {
    let value = match &header["supplier_adjustment_amount"] {
        Value::Null => Some(0.0),
        value => numeric(value),
    };
    let has_cents = |value: f64| (value * 100.0 - php::round(value * 100.0, 0)).abs() <= TOLERANCE;
    let Some(value) = value.filter(|value| *value >= 0.0 && has_cents(*value)) else {
        return Err(exceptions::invalid(
            "supplier_adjustment_amount",
            "Enter a valid adjustment amount with no more than two decimal places.",
        ));
    };

    let amount = php::round(value, 2);
    if amount > 0.0 {
        let reason = header["supplier_adjustment_reason"].as_str();
        if !matches!(reason, Some("shortage" | "return" | "damage" | "other")) {
            return Err(exceptions::invalid(
                "supplier_adjustment_reason",
                "Choose a reason for the supplier adjustment.",
            ));
        }
        if reason == Some("other") && mixed::blank(&header["supplier_adjustment_other_reason"]) {
            return Err(exceptions::invalid(
                "supplier_adjustment_other_reason",
                "Specify the other adjustment reason.",
            ));
        }
        if mixed::blank(&header["supplier_id"]) {
            return Err(exceptions::invalid(
                "supplier_adjustment_amount",
                "Choose a supplier before adding an adjustment.",
            ));
        }
    }
    if net_total.is_some_and(|net_total| amount > php::float(net_total.clone())) {
        return Err(exceptions::invalid(
            "supplier_adjustment_amount",
            "The supplier adjustment cannot exceed the GRN amount.",
        ));
    }

    Ok(amount)
}

/// The GRN Number: what was typed, or else the next one. No two GRNs of the workspace share one,
/// deleted ones included, since stock and ledger entries still name them.
async fn grn_number(typed: &Value, except_id: Option<u64>) -> laravel::Result<String> {
    let typed = mixed::text(typed);
    let number = php::trim(&typed);
    if number.is_empty() {
        loop {
            let number = document_number_service::next("grn_reference").await?;
            if !is_taken(&number, except_id).await? {
                return Ok(number);
            }
        }
    }

    if number.chars().count() > 100 {
        return Err(exceptions::invalid(
            "reference",
            "The GRN number can be at most 100 characters.",
        ));
    }
    if is_taken(number, except_id).await? {
        return Err(exceptions::invalid(
            "reference",
            format!("GRN number {number} is already used by another GRN. Leave it blank for the next free number."),
        ));
    }

    Ok(number.to_owned())
}

async fn is_taken(number: &str, except_id: Option<u64>) -> laravel::Result<bool> {
    let mut grns = Grn::everywhere().await?.filter(Grn::reference.eq(number));
    if let Some(id) = except_id {
        grns = grns.filter(Grn::id.ne(id));
    }

    grns.exists().await
}

/// The day the goods came in: today if none is given, and never a later one.
fn grn_date(date: &Value) -> laravel::Result<Date> {
    if mixed::blank(date) {
        return Ok(clock::today());
    }
    let Some(day) = parse_day(&mixed::text(date)) else {
        return Err(exceptions::invalid("grn_date", "The GRN date is not a valid date."));
    };
    if day > clock::today() {
        return Err(exceptions::invalid(
            "grn_date",
            "The GRN date cannot be in the future: use today or an earlier day.",
        ));
    }

    Ok(day)
}

fn parse_day(text: &str) -> Option<Date> {
    let text = php::trim(text);

    text.parse::<DateTime>()
        .map(|at| at.date())
        .or_else(|_| text.parse::<Date>())
        .ok()
}

/// A date of a line. An empty one is none.
fn day(date: &Value) -> laravel::Result<Option<Date>> {
    let text = mixed::text(date);
    if text.is_empty() {
        return Ok(None);
    }

    match parse_day(&text) {
        Some(day) => Ok(Some(day)),
        None => Err(exceptions::exception(
            "Carbon\\Exceptions\\InvalidFormatException",
            format!("Could not parse '{text}'"),
        )),
    }
}

/// The Minimum Selling Price that somebody entered on a line. A saved line says whether its minimum
/// was entered or worked out; one that a form sends only has a minimum when it was entered.
fn entered_minimum(line: &Value) -> Option<&Value> {
    if line
        .get("min_sale_price_entered")
        .is_some_and(|entered| !truthy(entered))
    {
        return None;
    }

    blank_to_null(&line["min_sale_price"])
}

fn entered_minimum_of(item: &GrnItem) -> Option<f64> {
    mixed::decimal(&item.min_sale_price).filter(|_| item.min_sale_price_entered)
}

/// A saved line as pricing reads it.
fn line_of(item: &GrnItem) -> Value {
    json!({
        "product_id": item.product_id,
        "unit_id": item.unit_id,
        "quantity": php::float(item.quantity.clone()),
        "free_quantity": php::float(item.free_quantity.clone()),
        "unit_cost": mixed::decimal(&item.unit_cost),
        "batch_cost": mixed::decimal(&item.batch_cost),
        "discounts": item.discounts,
        "sale_price": mixed::decimal(&item.sale_price),
        "discount_limit_price": mixed::decimal(&item.discount_limit_price),
        "min_sale_price": mixed::decimal(&item.min_sale_price),
        "min_sale_price_entered": item.min_sale_price_entered,
    })
}

async fn locked(grn_id: u64) -> laravel::Result<Grn> {
    Grn::scoped().await?.lock_for_update().find_or_fail(grn_id).await
}

async fn items_of(grn: &Grn) -> laravel::Result<Vec<GrnItem>> {
    GrnItem::scoped()
        .await?
        .filter(GrnItem::grn_id.eq(grn.id))
        .order_by(GrnItem::id.asc())
        .get()
        .await
}

async fn branch_name(grn: &Grn) -> laravel::Result<Option<String>> {
    let branch: Option<Branch> = lazy::one_with_trashed(None, grn.branch_id).await?;

    Ok(branch.map(|branch| branch.name))
}

async fn base_quantity(product: Option<&Product>, unit_id: Option<u64>, quantity: f64) -> laravel::Result<f64> {
    match (product, unit_id) {
        (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(product, unit_id, quantity).await,
        _ => Ok(quantity),
    }
}

/// What one base unit cost, or `None` when the line has no total or no quantity.
fn base_cost(total: Option<&Decimal>, base_quantity: f64) -> Option<f64> {
    total
        .filter(|_| base_quantity > 0.0)
        .map(|total| php::round(php::float(total.clone()) / base_quantity, 6))
}

/// The columns that tie a lot to its line.
fn lot_of(grn: &Grn, item: &GrnItem) -> BatchData {
    BatchData {
        branch_id: grn.branch_id.unwrap_or_default(),
        product_id: item.product_id.unwrap_or_default(),
        grn_item_id: Some(item.id),
        grn_id: Some(grn.id),
        ..BatchData::default()
    }
}

/// The line's lot, if it's still the empty one that the draft made.
async fn draft_lot_of(item: &GrnItem) -> laravel::Result<Option<StockBatch>> {
    let batch: Option<StockBatch> = lazy::one(None, item.stock_batch_id).await?;

    Ok(batch.filter(|batch| batch.notes.as_deref() == Some(DRAFT_LOT)))
}

/// A product tracked by batches gets a lot for each receipt. Any other has one pool, which takes
/// the prices of its newest receipt.
async fn receive_lot(lot: &BatchData, is_tracked: bool) -> laravel::Result<StockBatch> {
    if is_tracked {
        batch_service::create_from_grn(lot).await
    } else {
        batch_service::upsert_unified_from_grn(lot).await
    }
}

fn other_reason(header: &Value) -> Option<String> {
    if header["supplier_adjustment_reason"] == "other" {
        text(&header["supplier_adjustment_other_reason"])
    } else {
        None
    }
}

fn blank_to_null(value: &Value) -> Option<&Value> {
    let is_blank = match value {
        Value::Null => true,
        Value::String(text) => php::trim(text).is_empty(),
        _ => false,
    };

    (!is_blank).then_some(value)
}

fn empty_to_null(value: &Value) -> &Value {
    if value == "" { &Value::Null } else { value }
}

/// A price as a line's column holds it.
fn line_price(value: &Value) -> laravel::Result<Option<Decimal>> {
    match blank_to_null(value) {
        None => Ok(None),
        Some(value) => {
            numeric(value).map(price).transpose()?.map(Some).ok_or_else(|| {
                exceptions::invalid_argument(format!("Incorrect decimal value: '{}'", mixed::text(value)))
            })
        }
    }
}

fn text(value: &Value) -> Option<String> {
    (!value.is_null()).then(|| mixed::text(value))
}

fn stored(value: &Value) -> Option<PhpJson> {
    (!value.is_null()).then(|| PhpJson(value.clone()))
}

/// `$value ?? []`.
fn list(value: &Value) -> Value {
    if value.is_null() { json!([]) } else { value.clone() }
}

/// A decimal column as PHP's cast writes it, such as `"12.50"`.
fn fixed(value: &Option<Decimal>, places: usize) -> Option<String> {
    mixed::decimal(value).map(|value| php::number_format_with(value, places, ".", ""))
}
