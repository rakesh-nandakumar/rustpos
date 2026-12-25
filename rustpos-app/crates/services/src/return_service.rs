//! `App\Services\ReturnService`: takes sold goods back and refunds them.
//!
//! Every returned line names one line of an invoice and can't give back more than is left of it.
//! Goods go back into stock, into the return box, or, for a reason that means damage, straight to
//! the damage records.

use std::collections::BTreeMap;

use laravel::model::{create, update};
use serde_json::{Value, json};

use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::inventory::{Damage, ProductSerial, StockBatch};
use crate::models::lookups::{MovementType, PaymentMethod, ReturnReason, Status};
use crate::models::returns::{CreditNote, RefundMethod, ReturnDoc, ReturnItem};
use crate::models::sales::{Invoice, InvoiceItem, PosSession};
use crate::returns::{open_invoices, returned_quantity};
use crate::stock_columns::{cost, price, quantity};
use crate::support::json::{encode, numeric, truthy};
use crate::support::{digest, exceptions, lazy, mixed, php, shared, text};
use crate::tenancy::scope::Without;
use crate::tenancy::soft_deletes::SoftDeletes;
use crate::tenancy::{Scoped, context};
use crate::{
    audit_log, batch_service, card_machine_service, cash_movement_service, credit_note_service, damage_service,
    document_number_service, invoice_cost_service, loyalty_service, pos_session_service, pos_settings, serial_service,
    stock_movement_service, unit_conversion_service,
};

/// Below this, an amount counts as nothing.
const NOTHING: f64 = 0.001;

/// Takes the goods of the lines back and refunds them. `device_till` is the till that this device
/// works on: a refund in cash or to a card belongs to its open shift, unless the header names one.
pub async fn create(header: &Value, lines: &[Value], device_till: Option<u64>) -> laravel::Result<ReturnDoc> {
    Ok(create_once(header, lines, device_till).await?.0)
}

/// [`create`], and whether the return is new: a request key that was used before gives back the
/// return that it made.
pub async fn create_once(
    header: &Value,
    lines: &[Value],
    device_till: Option<u64>,
) -> laravel::Result<(ReturnDoc, bool)> {
    assert_discount_allowed(lines).await?;
    if needs_note(lines).await? && php::trim(&mixed::text(&header["note"])).is_empty() {
        return refuse("A note describing the Other reason is required.");
    }

    let refund_method = mixed::text(&header["refund_method"]);
    if refund_method == RefundMethod::CREDIT_NOTE && !truthy(&header["customer_id"]) {
        return refuse(
            "A credit note has to belong to somebody. Name the customer on this return, or refund a tender instead.",
        );
    }

    shared::transaction(async |_| {
        // Locking the invoices first makes two returns of one sale wait for each other.
        let invoices = open_invoices()
            .await?
            .filter(Invoice::id.is_in(lines.iter().filter_map(|line| mixed::id(&line["invoice_id"]))))
            .order_by(Invoice::id)
            .lock_for_update()
            .get()
            .await?;
        let request = Request::new(header, lines)?;
        if let Some(earlier) = request.earlier_return().await? {
            return Ok((earlier, false));
        }

        let mut sold = Vec::with_capacity(lines.len());
        for line in lines {
            sold.push(sold_line(header, line, &invoices).await?);
        }
        // Read before this return's own lines exist.
        let mut refunded = BTreeMap::new();
        let mut returned = BTreeMap::new();
        for line in &sold {
            refunded.insert(line.invoice.id, refunded_on(line.invoice.id).await?);
            returned.insert(line.source.id, returned_quantity(&line.source).await?);
        }

        let mut return_doc = create!(ReturnDoc {
            return_number: document_number_service::next("return").await?,
            request_key: request.key.clone(),
            request_hash: request.key.is_some().then(|| request.hash.clone()),
            customer_id: mixed::id(&header["customer_id"]),
            branch_id: mixed::id(&header["branch_id"]),
            status_id: status_id(Status::CTX_RETURN, Status::RETURN_PENDING).await?,
            total: price(0.0)?,
            refund_method_id: RefundMethod::resolve_id(&refund_method).await?,
            refund_amount: price(0.0)?,
            note: optional_text(&header["note"]),
        })
        .await?;

        let mut total = 0.0;
        // In the order of the lines, as PHP adds them up.
        let mut value_by_invoice: Vec<(&Invoice, f64)> = Vec::new();
        for line in &sold {
            let value = Box::pin(book_line(line, header, &return_doc, &mut returned)).await?;
            total += value;
            match value_by_invoice
                .iter_mut()
                .find(|(invoice, _)| invoice.id == line.invoice.id)
            {
                Some((_, sum)) => *sum += value,
                None => value_by_invoice.push((line.invoice, value)),
            }
        }
        update!(return_doc { total: price(total)? }).await?;

        // Never more than was paid on each invoice, less what earlier returns gave back.
        let refundable = value_by_invoice.iter().fold(0.0, |sum, (invoice, value)| {
            let paid = php::float(invoice.paid_amount.clone());

            sum + value.min((paid - refunded[&invoice.id]).max(0.0))
        });
        let refund = Refund {
            method: &refund_method,
            amount: php::round(refundable, 2),
            is_due: refundable > NOTHING,
            header,
            device_till,
        };
        let mut recorded = json!({
            "reference": return_doc.return_number,
            "refund_method": refund_method,
            "total": php::float_to_string(total),
            "refund_amount": php::float_to_string(refund.amount),
        });
        Box::pin(refund.pay(&mut return_doc, &mut recorded)).await?;

        update!(return_doc {
            refund_amount: price(refund.amount)?,
            status_id: status_id(Status::CTX_RETURN, Status::RETURN_CREDITED).await?,
        })
        .await?;
        Box::pin(loyalty_service::clawback_for_return(&return_doc)).await?;
        audit_log::record("return.created", &return_doc, recorded).await?;

        Ok((return_doc, true))
    })
    .await
}

/// The form hides the discount from a user who may not give one. This stops a made-up request.
async fn assert_discount_allowed(lines: &[Value]) -> laravel::Result<()> {
    let may_discount = match context::current().user() {
        Some(user) => user.has_permission_to("isms_returns.discount").await?,
        None => false,
    };
    if !may_discount && lines.iter().any(|line| mixed::float(&line["discount_value"]) > 0.0) {
        return refuse("You do not have permission to apply a discount on a return.");
    }

    Ok(())
}

async fn needs_note(lines: &[Value]) -> laravel::Result<bool> {
    let codes: Vec<String> = lines
        .iter()
        .map(|line| &line["return_reason_code"])
        .filter(|code| truthy(code))
        .map(mixed::text)
        .collect();

    ReturnReason::scoped()
        .await?
        .filter(text::is_in("return_reasons.code", &codes)?)
        .filter(ReturnReason::requires_note.eq(true))
        .exists()
        .await
}

/// What the caller asked for, which a request key ties to one return.
struct Request {
    key: Option<String>,
    hash: String,
}

impl Request {
    fn new(header: &Value, lines: &[Value]) -> laravel::Result<Self> {
        let hash = digest::sha256(&encode(&json!([header, lines])));
        let key = match &header["request_key"] {
            Value::Null => None,
            Value::String(key) if is_request_key(key) => Some(key.clone()),
            _ => return refuse("Invalid return request key."),
        };

        Ok(Self { key, hash })
    }

    async fn earlier_return(&self) -> laravel::Result<Option<ReturnDoc>> {
        let Some(key) = &self.key else {
            return Ok(None);
        };
        let earlier = ReturnDoc::with_trashed()
            .await?
            .filter(text::eq("returns.request_key", key)?)
            .first()
            .await?;
        let Some(earlier) = earlier else {
            return Ok(None);
        };
        let status: Option<Status> = lazy::one(None, earlier.status_id).await?;
        let is_cancelled = status.is_some_and(|status| status.code == Status::RETURN_CANCELLED);
        if earlier.deleted_at.is_some() || is_cancelled || earlier.request_hash.as_ref() != Some(&self.hash) {
            return refuse("This return request was already used. Start a new return.");
        }

        Ok(Some(earlier))
    }
}

/// `/^[a-zA-Z0-9-]{1,64}$/`.
pub(crate) fn is_request_key(key: &str) -> bool {
    (1..=64).contains(&key.len()) && key.bytes().all(|byte| byte.is_ascii_alphanumeric() || byte == b'-')
}

/// A line of the request with the sale that it returns goods of.
struct SoldLine<'a> {
    data: &'a Value,
    invoice: &'a Invoice,
    source: InvoiceItem,
}

async fn sold_line<'a>(header: &Value, line: &'a Value, invoices: &'a [Invoice]) -> laravel::Result<SoldLine<'a>> {
    const UNAVAILABLE: &str = "The source invoice is unavailable at this branch.";

    let id = mixed::id(&line["invoice_id"]);
    let Some(invoice) = invoices.iter().find(|invoice| Some(invoice.id) == id) else {
        return refuse(UNAVAILABLE);
    };
    let is_elsewhere = !header["branch_id"].is_null()
        && mixed::id(&header["branch_id"]).unwrap_or(0) != invoice.branch_id.unwrap_or(0);
    if is_elsewhere
        || !context::current()
            .can_access_branch(invoice.branch_id.unwrap_or(0))
            .await?
    {
        return refuse(UNAVAILABLE);
    }
    if !numeric(&line["quantity"]).is_some_and(|quantity| quantity.is_finite() && quantity > 0.0) {
        return refuse("Return quantity must be greater than zero.");
    }

    let names_line = truthy(&line["invoice_item_id"]);
    let mut sources = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .filter(match mixed::id(&line["product_id"]) {
            Some(product_id) => InvoiceItem::product_id.eq(product_id),
            None => InvoiceItem::product_id.is_null(),
        });
    if names_line {
        sources = sources.filter(InvoiceItem::id.eq(mixed::id(&line["invoice_item_id"]).unwrap_or(0)));
    }
    let mut sources = sources.get().await?;
    let (Some(source), true) = (sources.pop(), sources.is_empty()) else {
        return refuse(if names_line {
            "The selected line does not belong to the stated invoice."
        } else {
            "Choose the exact original invoice line for this return."
        });
    };
    if source.voucher_id.is_some() {
        return refuse(
            "A gift voucher cannot be returned. Void the bill that sold it instead, while the voucher is unused.",
        );
    }
    if !mixed::blank(&line["unit_id"]) && mixed::id(&line["unit_id"]) != source.unit_id {
        return refuse("Return quantities must use the original invoice unit.");
    }

    Ok(SoldLine {
        data: line,
        invoice,
        source,
    })
}

/// What earlier returns of the invoice were worth.
async fn refunded_on(invoice_id: u64) -> laravel::Result<f64> {
    let refunded = ReturnItem::scoped()
        .await?
        .filter(ReturnItem::from_active_return().await?)
        .filter(ReturnItem::invoice_id.eq(invoice_id))
        .sum(ReturnItem::grand_total)
        .await?;

    Ok(refunded.map_or(0.0, php::float))
}

/// Where the goods of a line go.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Destination {
    Stock,
    Damage,
    ReturnBox,
    /// Refunded, and gone.
    Nowhere,
}

/// Records one returned line and moves its goods. Gives back what the line is worth.
async fn book_line(
    line: &SoldLine<'_>,
    header: &Value,
    return_doc: &ReturnDoc,
    returned: &mut BTreeMap<u64, f64>,
) -> laravel::Result<f64> {
    let SoldLine { data, invoice, source } = line;
    let reason = match &data["return_reason_code"] {
        Value::Null => None,
        code => ReturnReason::find_by_code(&mixed::text(code)).await?,
    };
    let destination = if reason.as_ref().is_some_and(|reason| reason.triggers_damage) {
        Destination::Damage
    } else if truthy(&data["is_in_return_box"]) {
        Destination::ReturnBox
    } else if data["is_add_back_to_stock"].is_null() || truthy(&data["is_add_back_to_stock"]) {
        Destination::Stock
    } else {
        Destination::Nowhere
    };
    let note = mixed::text(&data["reason_note"]);
    let note = php::trim(&note);
    if matches!(destination, Destination::ReturnBox | Destination::Nowhere) && note.is_empty() {
        return refuse("Explain why the goods are not being added back to stock.");
    }
    if note.chars().count() > 500 {
        return refuse("The reason for not adding goods back to stock must be at most 500 characters.");
    }

    let amount = mixed::float(&data["quantity"]);
    let unit_price = mixed::float(&data["unit_price"]);
    let line_total = amount * unit_price;
    let (value, discount) = if data["paid_total"].is_null() {
        let discount = discount_of(line_total, amount, data);

        (line_total - discount, discount)
    } else {
        // What these goods were paid on the sale, which the server worked out. The rest of the list
        // price is the discount that they were sold at.
        let paid = php::round(mixed::float(&data["paid_total"]).max(0.0), 2);

        (paid, php::round((line_total - paid).max(0.0), 2))
    };

    let sold = php::float(source.quantity.clone());
    let already_returned = returned[&source.id];
    let returnable = php::round(sold - already_returned, 4).max(0.0);
    if amount > returnable + 0.000001 {
        return refuse(format!(
            "Cannot return {} unit(s) — only {} remain returnable on this line.",
            short_number(amount),
            short_number(returnable)
        ));
    }
    returned.insert(source.id, already_returned + amount);

    let revenue = match &source.original_net_sales {
        Some(revenue) => php::float(revenue.clone()),
        None => {
            let revenues = invoice_cost_service::net_sales(invoice).await?;

            revenues.get(&source.id).copied().unwrap_or(0.0)
        }
    };
    let share = amount / sold.max(0.000001);
    let sold_cost = source.cogs_total.clone().map(php::float);
    let is_restocked = destination == Destination::Stock;
    let item = create!(ReturnItem {
        return_id: return_doc.id,
        net_sales_reversal: cost(revenue * share)?,
        verified_cogs_reversal: sold_cost
            .map(|sold_cost| cost(if is_restocked { sold_cost * share } else { 0.0 }))
            .transpose()?,
        assumed_cogs_reversal: cost(if sold_cost.is_none() && is_restocked {
            revenue * share
        } else {
            0.0
        })?,
        invoice_id: invoice.id,
        invoice_item_id: source.id,
        product_id: mixed::id(&data["product_id"]),
        unit_id: source.unit_id,
        stock_batch_id: source.stock_batch_id,
        product_serial_id: source.product_serial_id,
        return_reason_id: reason.map(|reason| reason.id),
        quantity: quantity(amount)?,
        unit_price: price(unit_price)?,
        line_total: price(line_total)?,
        discount_type: optional_text(&data["discount_type"]),
        discount_value: price(mixed::float(&data["discount_value"]))?,
        discount_amount: price(discount)?,
        grand_total: price(value)?,
        is_add_back_to_stock: is_restocked,
        is_in_return_box: destination == Destination::ReturnBox,
        reason_note: (!note.is_empty()).then(|| note.to_owned()),
    })
    .await?;

    let branch_id = match mixed::id(&header["branch_id"]).or(return_doc.branch_id) {
        Some(branch_id) => Some(branch_id),
        None => invoice.branch_id,
    };
    move_goods(
        &item,
        data,
        destination,
        branch_id,
        sold_cost.map(|cost| cost * share),
        return_doc,
    )
    .await?;

    Ok(value)
}

/// `sold_cost` is what the returned goods had cost, for as far as that is known.
async fn move_goods(
    item: &ReturnItem,
    data: &Value,
    destination: Destination,
    branch_id: Option<u64>,
    sold_cost: Option<f64>,
    return_doc: &ReturnDoc,
) -> laravel::Result<()> {
    let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
    // The unit as the line had it: the model fills in the product's own for a line without one.
    let amount = mixed::float(&data["quantity"]);
    let base_quantity = match (&product, item.unit_id) {
        (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(product, unit_id, amount).await?,
        _ => amount,
    };
    let unit_cost = sold_cost.map(|cost| cost / base_quantity.max(0.000001));

    match (destination, item.product_id, branch_id) {
        // Damaged goods come in and are written off at once, so the bin card shows both.
        (Destination::Damage, Some(product_id), _) => {
            if let Some(branch_id) = branch_id {
                receive(item, product_id, branch_id, base_quantity, unit_cost, return_doc).await?;
            }
            Box::pin(damage_service::record_from_return(item, branch_id.unwrap_or(0))).await?;
        }
        (Destination::Stock, Some(product_id), Some(branch_id)) => {
            receive(item, product_id, branch_id, base_quantity, unit_cost, return_doc).await?;
            if let Some(lot_id) = item.stock_batch_id {
                let mut lot = StockBatch::scoped().await?.find_or_fail(lot_id).await?;
                batch_service::restock(&mut lot, base_quantity, unit_cost).await?;
            }
            if let Some(mut serial) = serial_of(item).await? {
                serial_service::receive_return(&mut serial, return_doc.id, branch_id, false).await?;
            }
        }
        _ => {
            let is_in_box = destination == Destination::ReturnBox;
            if let (true, Some(branch_id)) = (is_in_box, branch_id)
                && let Some(mut serial) = serial_of(item).await?
            {
                serial_service::return_serial(&mut serial, return_doc.id, branch_id).await?;
            }
            let action = if is_in_box {
                "return_item.held_in_return_box"
            } else {
                "return_item.silent_writeoff"
            };
            audit_log::record(
                action,
                item,
                json!({ "quantity": mixed::text(&data["quantity"]), "product_id": data["product_id"] }),
            )
            .await?;
        }
    }

    Ok(())
}

async fn receive(
    item: &ReturnItem,
    product_id: u64,
    branch_id: u64,
    base_quantity: f64,
    unit_cost: Option<f64>,
    return_doc: &ReturnDoc,
) -> laravel::Result<()> {
    stock_movement_service::record(
        branch_id,
        product_id,
        MovementType::RETURN_IN,
        base_quantity,
        unit_cost,
        Some(ReturnItem::PHP_CLASS),
        Some(item.id),
        Some(&return_doc.return_number),
        None,
        None,
        None,
        item.stock_batch_id,
        false,
    )
    .await?;

    Ok(())
}

/// The serial of a returned line. A sold one has no branch, and the sale it came from has already
/// shown that the user may touch it.
async fn serial_of(item: &ReturnItem) -> laravel::Result<Option<ProductSerial>> {
    let Some(id) = item.product_serial_id else {
        return Ok(None);
    };

    ProductSerial::scoped_without(Without {
        branch: true,
        soft_deletes: true,
        ..Without::default()
    })
    .await?
    .find(id)
    .await
}

fn discount_of(line_total: f64, amount: f64, line: &Value) -> f64 {
    let value = mixed::float(&line["discount_value"]);
    if value <= 0.0 {
        return 0.0;
    }

    match line["discount_type"].as_str() {
        Some("percentage") => php::round(line_total * (value / 100.0), 2),
        // For each unit, so a part of the line gives back a part of the discount.
        Some("fixed") => line_total.min(value * amount),
        _ => 0.0,
    }
}

/// The money that goes back to the customer.
struct Refund<'a> {
    method: &'a str,
    amount: f64,
    is_due: bool,
    header: &'a Value,
    device_till: Option<u64>,
}

impl Refund<'_> {
    async fn pay(&self, return_doc: &mut ReturnDoc, recorded: &mut Value) -> laravel::Result<()> {
        if !self.is_due {
            return Ok(());
        }

        match self.method {
            RefundMethod::CREDIT_NOTE => {
                if pos_settings::walkin_only().await? {
                    return refuse(
                        "Credit notes are disabled while this tenant is in walk-in-only mode. Refund as cash instead.",
                    );
                }
                let note = credit_note_service::issue_for_return(return_doc, self.amount).await?;
                recorded["cn"] = note.cn_number.into();
            }
            PaymentMethod::CASH => {
                let Some(shift) = self.open_shift(return_doc).await? else {
                    return refuse(
                        "A cash refund needs an open till session so the money leaving the drawer can be reconciled. \
                         Open a till for this branch, or refund as a credit note instead.",
                    );
                };
                cash_movement_service::record_refund_cash(return_doc, &shift, self.amount).await?;
            }
            PaymentMethod::CARD => {
                let machine_id = &self.header["card_machine_id"];
                let branch_id = self.branch_id(return_doc);
                if let Some(machine) = card_machine_service::machine_for_payment(machine_id, branch_id, true).await? {
                    update!(return_doc {
                        card_machine_id: machine.id
                    })
                    .await?;
                    let shift_id = self.shift_id().await?;
                    card_machine_service::record_refund(return_doc, &machine, self.amount, shift_id).await?;
                    recorded["card_machine"] = machine.name.into();
                }
            }
            // Any other way returns the money as it came, outside the drawer.
            _ => {}
        }

        Ok(())
    }

    fn branch_id(&self, return_doc: &ReturnDoc) -> Option<u64> {
        mixed::id(&self.header["branch_id"]).or(return_doc.branch_id)
    }

    async fn shift_id(&self) -> laravel::Result<Option<u64>> {
        if !self.header["pos_session_id"].is_null() {
            return Ok(mixed::id(&self.header["pos_session_id"]));
        }
        let shift = pos_session_service::active_session_for_device(self.device_till).await?;

        Ok(shift.map(|shift| shift.id))
    }

    /// The shift whose drawer pays, locked. Cash that no shift owns could never be reconciled.
    async fn open_shift(&self, return_doc: &ReturnDoc) -> laravel::Result<Option<PosSession>> {
        let (Some(branch_id), Some(shift_id)) = (self.branch_id(return_doc), self.shift_id().await?) else {
            return Ok(None);
        };

        PosSession::scoped()
            .await?
            .filter(PosSession::branch_id.eq(branch_id))
            .filter(PosSession::id.eq(shift_id))
            .filter(PosSession::cashier_closed_at.is_null())
            .filter(PosSession::in_status(Status::SESSION_OPEN, false).await?)
            .lock_for_update()
            .first()
            .await
    }
}

/// Undoes a return and marks it as deleted: its goods leave again, its credit note is void and its
/// points come back. It refuses when the credit note was already spent.
pub async fn delete(return_doc: &mut ReturnDoc) -> laravel::Result<()> {
    if return_doc.deleted_at.is_some() {
        return Err(exceptions::invalid_argument("Return is already deleted."));
    }

    shared::transaction(async |_| {
        let credit_note = CreditNote::scoped()
            .await?
            .filter(CreditNote::return_id.eq(return_doc.id))
            .filter(CreditNote::status_id.ne(status_id(Status::CTX_CREDIT_NOTE, Status::VOID).await?))
            .first()
            .await?;
        if let Some(credit_note) = &credit_note {
            let status: Option<Status> = lazy::one(None, credit_note.status_id).await?;
            if status.is_some_and(|status| status.code == Status::CLAIMED) {
                return refuse(
                    "Cannot delete return: the associated credit note has already been claimed. Reverse the claim first.",
                );
            }
        }

        let items = ReturnItem::scoped()
            .await?
            .filter(ReturnItem::return_id.eq(return_doc.id))
            .get()
            .await?;
        let branch: Option<Branch> = lazy::one_with_trashed(None, return_doc.branch_id).await?;
        for item in &items {
            if let (Some(product_id), Some(branch_id)) = (item.product_id, return_doc.branch_id) {
                let branch_name = branch.as_ref().map(|branch| branch.name.as_str());
                take_out_again(item, return_doc, product_id, branch_id, branch_name).await?;
            }
        }

        if let Some(credit_note) = &credit_note {
            let reason = format!("Return {} deleted.", return_doc.return_number);
            Box::pin(credit_note_service::void_and_reclaim(credit_note, &reason)).await?;
        }
        Box::pin(loyalty_service::restore_clawback(return_doc)).await?;
        // A machine that paid out the refund counts that money again.
        card_machine_service::reverse_refund(return_doc).await?;

        let customer: Option<Customer> = lazy::one_with_trashed(None, return_doc.customer_id).await?;
        audit_log::record(
            "return.deleted",
            &*return_doc,
            json!({
                "return_number": return_doc.return_number,
                "customer": customer.map(|customer| customer.business_name),
                "total": return_doc.total.round(2).to_string(),
                "cn_voided": credit_note.map(|credit_note| credit_note.cn_number),
            }),
        )
        .await?;

        return_doc.trash().await
    })
    .await
}

/// Undoes what [`move_goods`] did with one line.
async fn take_out_again(
    item: &ReturnItem,
    return_doc: &ReturnDoc,
    product_id: u64,
    branch_id: u64,
    branch_name: Option<&str>,
) -> laravel::Result<()> {
    let product: Option<Product> = lazy::one_with_trashed(None, product_id).await?;
    let amount = php::float(item.quantity.clone());
    let base_quantity = match (&product, item.unit_id) {
        (Some(product), Some(unit_id)) => {
            // PHP reads the product without its base unit here, so even that one is looked up among
            // the product's units.
            let product = Product {
                base_unit_id: None,
                ..product.clone()
            };

            unit_conversion_service::to_base_unit(&product, unit_id, amount).await?
        }
        _ => amount,
    };
    let product_name = product.map_or_else(|| format!("Product#{product_id}"), |product| product.name);
    let number = &return_doc.return_number;
    let record = async |movement_type: &str, change: f64, note: String| {
        stock_movement_service::record(
            branch_id,
            product_id,
            movement_type,
            change,
            None,
            Some(ReturnDoc::PHP_CLASS),
            Some(return_doc.id),
            Some(number),
            Some(&note),
            Some(&product_name),
            branch_name,
            None,
            false,
        )
        .await
    };
    let reversal = || format!("Return deletion reversal of {number}");

    let damage = Damage::scoped()
        .await?
        .filter(Damage::source_type.eq("return_item"))
        .filter(Damage::source_id.eq(item.id))
        .first()
        .await?;
    let lot: Option<StockBatch> = lazy::one(None, item.stock_batch_id).await?;
    let is_serial_moved = if let Some(mut damage) = damage {
        record(MovementType::RETURN_REVERSAL, -base_quantity, reversal()).await?;
        let note = format!("Damage reversal for deleted return {number}");
        record(MovementType::DAMAGE_REVERSAL, base_quantity, note).await?;
        damage.trash().await?;
        if let Some(mut lot) = lot {
            batch_service::reverse_damaged_return(&mut lot, base_quantity).await?;
        }

        true
    } else if item.is_add_back_to_stock {
        record(MovementType::RETURN_REVERSAL, -base_quantity, reversal()).await?;
        if let Some(mut lot) = lot {
            batch_service::consume(&mut lot, base_quantity).await?;
        }

        true
    } else {
        // Goods in the return box never entered the stock, but their serial was marked.
        item.is_in_return_box
    };
    if is_serial_moved && let Some(mut serial) = serial_of(item).await? {
        let invoice: Option<Invoice> = lazy::one(None, item.invoice_id).await?;
        let customer_id = invoice.and_then(|invoice| invoice.customer_id).unwrap_or(0);
        serial_service::assign_to_invoice(&mut serial, item.invoice_id.unwrap_or(0), customer_id).await?;
    }

    Ok(())
}

/// `rtrim(rtrim(number_format($value, 2), '0'), '.')`.
fn short_number(value: f64) -> String {
    php::number_format(value, 2)
        .trim_end_matches('0')
        .trim_end_matches('.')
        .to_owned()
}

fn optional_text(value: &Value) -> Option<String> {
    (!value.is_null()).then(|| mixed::text(value))
}

async fn status_id(context: &str, code: &str) -> laravel::Result<u64> {
    Status::id_of(context, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no {context} status \"{code}\".")))
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
