//! `App\Services\ReturnGrnService`: goods that go back to a supplier on a purchase return (PRN).
//!
//! Like a GRN, a draft changes no stock. Confirming it takes the stock out of the exact lot that each
//! line names, marks its serials as returned and credits the supplier. Deleting it is a change of
//! status, which takes all of that back.

use laravel::db::values;
use laravel::model::{create, update};
use serde_json::{Value, json};

use crate::models::Branch;
use crate::models::catalog::Product;
use crate::models::inventory::{GrnPrnCredit, ProductSerial, ReturnGrn, ReturnGrnItem, StockBatch};
use crate::models::lookups::{MovementType, ReturnGrnStatus};
use crate::models::purchasing::Supplier;
use crate::stock_columns::{cost, price, quantity as units};
use crate::stock_exceptions::StockReferenceException;
use crate::support::json::{PhpJson, truthy};
use crate::support::{clock, exceptions, lazy, mixed, php, serial_input, shared};
use crate::tenancy::{Scoped, stamps};
use crate::{
    audit_log, batch_service, document_number_service, serial_service, stock_movement_service, supplier_service,
    unit_conversion_service,
};

/// How far a quantity may be off and still count as equal.
const TOLERANCE: f64 = 0.0001;

/// Saves a new draft. `header` and `lines` are PHP's arrays.
///
/// The supplier is optional: without one, the return only takes stock out, and nobody is credited.
pub async fn create(header: &Value, lines: &[Value]) -> laravel::Result<ReturnGrn> {
    shared::transaction(async |_| {
        let mut prn = create!(ReturnGrn {
            return_grn_number: document_number_service::next("return_grn").await?,
            branch_id: mixed::id(&header["branch_id"]),
            supplier_id: mixed::id(&header["supplier_id"]),
            reference: text(&header["reference"]),
            reason: text(&header["reason"]),
            note: text(&header["note"]),
            total_cost: price(0.0)?,
            return_grn_status_id: ReturnGrnStatus::DRAFT as u16,
        })
        .await?;

        let mut total_cost = 0.0;
        for line in lines {
            let quantity = mixed::float(&line["quantity"]);
            let unit_cost = Some(&line["unit_cost"])
                .filter(|cost| !cost.is_null())
                .map(mixed::float);
            let line_total = unit_cost.map_or(0.0, |cost| php::round(cost * quantity, 2));
            total_cost += line_total;

            create!(ReturnGrnItem {
                return_grn_id: prn.id,
                product_id: mixed::id(&line["product_id"]),
                unit_id: mixed::id(&line["unit_id"]),
                source_grn_item_id: mixed::id(&line["source_grn_item_id"]),
                stock_batch_id: mixed::id(&line["stock_batch_id"]),
                serial_numbers: entered_serials(&line["serial_numbers"]),
                quantity: units(quantity)?,
                unit_cost: unit_cost.map(cost).transpose()?,
                total_cost: price(line_total)?,
            })
            .await?;
        }

        let total_cost = php::round(total_cost, 2);
        update!(prn {
            total_cost: price(total_cost)?
        })
        .await?;

        audit_log::record(
            "return_grn.created",
            &prn,
            json!({
                "return_grn_number": prn.return_grn_number,
                "branch": branch_name(&prn).await?,
                "reference": header["reference"],
                "reason": header["reason"],
                "items_count": lines.len(),
                "total_cost": php::float_to_string(total_cost),
                "status": "draft",
            }),
        )
        .await?;

        Ok(prn)
    })
    .await
}

/// Sends a draft's goods back to the supplier.
pub async fn confirm(prn: &mut ReturnGrn, confirmed_by_user_id: u64) -> laravel::Result<()> {
    assert_draft(prn)?;

    shared::transaction(async |_| {
        *prn = locked(prn.id).await?;
        assert_draft(prn)?;
        let branch = branch_name(prn).await?;
        let items = items_of(prn).await?;

        let mut summaries = Vec::with_capacity(items.len());
        let mut total_cost = 0.0;
        for item in &items {
            let line = Line::of(prn, item, branch.as_deref()).await?;
            summaries.push(send_back(&line).await?);
            total_cost += line.worth();
        }

        let total_cost = php::round(total_cost, 2);
        if let Some(supplier_id) = prn.supplier_id
            && total_cost > 0.0
        {
            let supplier = Supplier::scoped().await?.find_or_fail(supplier_id).await?;
            let note = format!("PRN {} sent to supplier", prn.return_grn_number);
            supplier_service::credit(&supplier, total_cost, &*prn, Some(&note)).await?;
        }

        let credit_eligible = prn.supplier_id.is_some() && total_cost > 0.0;
        update!(prn {
            return_grn_status_id: ReturnGrnStatus::CONFIRMED as u16,
            confirmed_by: Some(confirmed_by_user_id),
            confirmed_at: Some(clock::now()),
            total_cost: price(total_cost)?,
            credit_eligible,
        })
        .await?;

        audit_log::record(
            "return_grn.confirmed",
            &*prn,
            json!({
                "return_grn_number": prn.return_grn_number,
                "branch": branch,
                "items_count": items.len(),
                "items": summaries,
                "total_cost": php::float_to_string(total_cost),
            }),
        )
        .await?;

        Ok(())
    })
    .await
}

/// Deletes a return, and takes its stock and its credit back if it was confirmed. The row stays, with
/// the status Deleted.
pub async fn delete(prn: &mut ReturnGrn, deleted_by_user_id: u64) -> laravel::Result<()> {
    assert_not_deleted(prn)?;

    shared::transaction(async |_| {
        *prn = locked(prn.id).await?;
        assert_not_deleted(prn)?;
        let used_credit = GrnPrnCredit::scoped()
            .await?
            .filter(GrnPrnCredit::return_grn_id.eq(prn.id))
            .filter(GrnPrnCredit::released_at.is_null())
            .lock_for_update()
            .first()
            .await?;
        if used_credit.is_some() {
            return Err(exceptions::invalid_argument(
                "This PRN has credit applied to a GRN. Delete the linked GRN before deleting the PRN.",
            ));
        }

        let stock_reversed = prn.is_confirmed();
        let branch = branch_name(prn).await?;
        let items = items_of(prn).await?;
        if stock_reversed {
            let mut total_cost = 0.0;
            for item in &items {
                let line = Line::of(prn, item, branch.as_deref()).await?;
                take_back(&line).await?;
                total_cost += line.worth();
            }

            let total_cost = php::round(total_cost, 2);
            if let Some(supplier_id) = prn.supplier_id
                && total_cost > 0.0
            {
                let supplier = Supplier::scoped().await?.find_or_fail(supplier_id).await?;
                let note = format!("Reversal of PRN {} deletion", prn.return_grn_number);
                supplier_service::debit(&supplier, total_cost, &*prn, Some(&note)).await?;
            }
        }

        let status = ReturnGrnStatus::scoped().await?.find(prn.return_grn_status_id).await?;
        audit_log::record_with(
            "return_grn.deleted",
            &*prn,
            json!({
                "return_grn_number": prn.return_grn_number,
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
        prn.update_values(stamps::touch(values! {
            return_grn_status_id: ReturnGrnStatus::DELETED as u16,
            deleted_by: deleted_by_user_id,
            deleted_at: clock::now(),
        }))
        .await?;

        Ok(())
    })
    .await
}

/// A line of a return, in the product's base unit.
struct Line<'a> {
    prn: &'a ReturnGrn,
    item: &'a ReturnGrnItem,
    branch_name: Option<&'a str>,
    product_name: String,
    base_quantity: f64,
    serials: Vec<String>,
}

impl<'a> Line<'a> {
    async fn of(prn: &'a ReturnGrn, item: &'a ReturnGrnItem, branch_name: Option<&'a str>) -> laravel::Result<Self> {
        let product: Option<Product> = lazy::one_with_trashed(None, item.product_id).await?;
        let quantity = php::float(item.quantity.clone());
        let base_quantity = match (&product, item.unit_id) {
            (Some(product), Some(unit_id)) => unit_conversion_service::to_base_unit(product, unit_id, quantity).await?,
            _ => quantity,
        };
        let product_name = product.map_or_else(
            || {
                format!(
                    "Product#{}",
                    item.product_id.map_or_else(String::new, |id| id.to_string())
                )
            },
            |product| product.name,
        );

        Ok(Self {
            prn,
            item,
            branch_name,
            product_name,
            base_quantity,
            serials: serial_input::numbers(&json!(item.serial_numbers)),
        })
    }

    fn quantity(&self) -> f64 {
        php::float(self.item.quantity.clone())
    }

    /// What the supplier credits for the line, before rounding.
    fn worth(&self) -> f64 {
        mixed::decimal(&self.item.unit_cost).unwrap_or(0.0) * self.quantity()
    }

    async fn serial(&self, number: &str) -> laravel::Result<Option<ProductSerial>> {
        ProductSerial::scoped()
            .await?
            .filter(ProductSerial::product_id.eq(self.item.product_id.unwrap_or_default()))
            .filter(ProductSerial::serial_number.eq(number))
            .first()
            .await
    }

    /// Records a change of the branch's stock for this line.
    async fn move_stock(
        &self,
        kind: &str,
        quantity: f64,
        note: Option<&str>,
        stock_batch_id: Option<u64>,
    ) -> laravel::Result<()> {
        stock_movement_service::record(
            self.prn.branch_id.unwrap_or_default(),
            self.item.product_id.unwrap_or_default(),
            kind,
            quantity,
            mixed::decimal(&self.item.unit_cost),
            Some(ReturnGrn::PHP_CLASS),
            Some(self.prn.id),
            Some(&self.prn.return_grn_number),
            note,
            Some(&self.product_name),
            self.branch_name,
            stock_batch_id,
            false,
        )
        .await
        .map(|_| ())
    }

    fn wrong_serial(&self, message: String) -> laravel::Error {
        StockReferenceException::serial(self.item.product_id, message).into()
    }
}

/// Takes a line's stock out, and returns its part of the audit entry.
async fn send_back(line: &Line<'_>) -> laravel::Result<Value> {
    let name = &line.product_name;
    if line.base_quantity <= 0.0 {
        return Err(exceptions::invalid_argument(format!(
            "Line for {name} has no quantity to return."
        )));
    }
    if !line.serials.is_empty() {
        send_serials_back(line).await?;

        return Ok(json!({ "product": name, "qty": line.quantity(), "serials": line.serials }));
    }

    let Some(stock_batch_id) = line.item.stock_batch_id else {
        let message = format!("PRN line for {name} has no lot selected — pick the consignment being returned.");
        return Err(StockReferenceException::lot(line.item.product_id, message).into());
    };
    let mut batch = StockBatch::scoped().await?.find_or_fail(stock_batch_id).await?;
    let available = php::float(batch.available_quantity.clone());
    if available + TOLERANCE < line.base_quantity {
        return Err(exceptions::runtime(format!(
            "Cannot return {} of {name}: only {} available in batch {}.",
            php::float_to_string(line.base_quantity),
            php::number_format_with(available, 4, ".", ""),
            batch.internal_batch_number
        )));
    }
    line.move_stock(MovementType::RETURN_OUT, -line.base_quantity, None, Some(batch.id))
        .await?;
    batch_service::consume(&mut batch, line.base_quantity).await?;

    Ok(json!({ "product": name, "qty": line.quantity() }))
}

/// Every unit of a line with serials leaves on its own, out of its own lot.
async fn send_serials_back(line: &Line<'_>) -> laravel::Result<()> {
    let count = line.serials.len();
    if (count as f64 - line.base_quantity).abs() > TOLERANCE {
        return Err(line.wrong_serial(format!(
            "Product {}: expected {} serial number(s) but received {count}",
            line.product_name,
            php::float_to_string(line.base_quantity)
        )));
    }

    let unit = line.base_quantity / count as f64;
    for number in &line.serials {
        let Some(mut serial) = line.serial(number).await? else {
            return Err(line.wrong_serial(format!("Serial #{number} is not on file")));
        };
        serial_service::validate_available(&serial).await?;
        if serial.branch_id != line.prn.branch_id {
            return Err(line.wrong_serial(format!("Serial #{number} is not in this branch")));
        }
        let Some(stock_batch_id) = serial.stock_batch_id else {
            let message = format!("Serial #{number} has no lot on file");
            return Err(StockReferenceException::lot(line.item.product_id, message).into());
        };

        line.move_stock(MovementType::RETURN_OUT, -unit, None, Some(stock_batch_id))
            .await?;
        let mut batch = StockBatch::scoped().await?.find_or_fail(stock_batch_id).await?;
        batch_service::consume(&mut batch, unit).await?;
        serial_service::return_to_supplier(&mut serial, &line.prn.return_grn_number).await?;
    }

    Ok(())
}

/// Puts a line's stock back into its lot, or into the lots of its serials.
async fn take_back(line: &Line<'_>) -> laravel::Result<()> {
    let number = &line.prn.return_grn_number;
    let note = format!("Reversal of PRN {number} deletion");
    if line.serials.is_empty() {
        let kind = MovementType::RETURN_OUT_REVERSAL;
        line.move_stock(kind, line.base_quantity, Some(&note), line.item.stock_batch_id)
            .await?;

        return restock(line.item.stock_batch_id, line.base_quantity).await;
    }

    let unit = line.base_quantity / line.serials.len() as f64;
    for serial_number in &line.serials {
        let Some(mut serial) = line.serial(serial_number).await? else {
            continue;
        };
        let kind = MovementType::RETURN_OUT_REVERSAL;
        line.move_stock(kind, unit, Some(&note), serial.stock_batch_id).await?;
        restock(serial.stock_batch_id, unit).await?;
        let branch_id = line.prn.branch_id.unwrap_or_default();
        serial_service::reverse_return_to_supplier(&mut serial, branch_id, number).await?;
    }

    Ok(())
}

async fn restock(stock_batch_id: Option<u64>, quantity: f64) -> laravel::Result<()> {
    let Some(stock_batch_id) = stock_batch_id else {
        return Ok(());
    };
    let mut batch = StockBatch::scoped().await?.find_or_fail(stock_batch_id).await?;

    batch_service::restock(&mut batch, quantity, None).await
}

async fn locked(prn_id: u64) -> laravel::Result<ReturnGrn> {
    ReturnGrn::scoped().await?.lock_for_update().find_or_fail(prn_id).await
}

async fn items_of(prn: &ReturnGrn) -> laravel::Result<Vec<ReturnGrnItem>> {
    ReturnGrnItem::scoped()
        .await?
        .filter(ReturnGrnItem::return_grn_id.eq(prn.id))
        .order_by(ReturnGrnItem::id.asc())
        .get()
        .await
}

async fn branch_name(prn: &ReturnGrn) -> laravel::Result<Option<String>> {
    let branch: Option<Branch> = lazy::one_with_trashed(None, prn.branch_id).await?;

    Ok(branch.map(|branch| branch.name))
}

fn assert_draft(prn: &ReturnGrn) -> laravel::Result<()> {
    if prn.is_draft() {
        Ok(())
    } else {
        Err(exceptions::invalid_argument("Only draft PRNs can be confirmed."))
    }
}

fn assert_not_deleted(prn: &ReturnGrn) -> laravel::Result<()> {
    if prn.is_deleted() {
        Err(exceptions::invalid_argument("PRN is already deleted."))
    } else {
        Ok(())
    }
}

/// The serials of the form, which are one text with commas.
fn entered_serials(serials: &Value) -> Option<PhpJson> {
    if !truthy(serials) {
        return None;
    }
    let serials = mixed::text(serials);
    let numbers: Vec<&str> = serials
        .split(',')
        .map(php::trim)
        .filter(|number| !php::empty(Some(number)))
        .collect();

    Some(PhpJson(json!(numbers)))
}

fn text(value: &Value) -> Option<String> {
    (!value.is_null()).then(|| mixed::text(value))
}
