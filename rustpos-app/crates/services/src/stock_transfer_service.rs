//! Stock transfers: `StockTransferResource::apply()`, `applyMany()`, `applyInwardExternal()` and
//! `reverse()`, and `CreateStockTransfer::handleInwardInternal()`. PHP keeps them in the screen.
//!
//! PHP fails to save any transfer: it writes `direction`, `received_at` and `received_by`, which the
//! table doesn't have, and its inward internal transfers call classes that don't exist. This does
//! what that code means to do. The row's own columns tell the direction
//! ([`StockTransfer::is_inward`]), and `created_at` and `created_by` who received it and when.

use data::models::catalog::Product;
use data::models::inventory::{ProductSerial, StockBatch, StockTransfer};
use data::models::lookups::{MovementType, Status};
use data::models::{Branch, StockMovement};
use data::services::{audit_log, document_number_service};
use data::support::{clock, exceptions, json::PhpJson, php, serial_input, shared};
use data::tenancy::{Scoped, context, stamps};
use laravel::db::values;
use laravel::model::{create, update};
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::stock_columns::quantity as units;
use crate::{batch_service, serial_service, stock_movement_service};

/// What the products of one transfer share: the head of its form.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct TransferData {
    pub from_branch_id: u64,
    pub to_branch_id: u64,
    pub to_external_name: Option<String>,
    pub from_external_name: Option<String>,
    pub reason_id: Option<u64>,
    pub note: Option<String>,
    pub items: Vec<TransferItem>,
}

/// One product of a transfer.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct TransferItem {
    pub product_id: u64,
    pub stock_batch_id: Option<u64>,
    /// As the form gives them. See [`serial_input::ids`].
    pub serial_ids: Value,
    /// The numbers of units that come from outside, with commas or new lines between them.
    pub serial_numbers: String,
    pub quantity: f64,
}

impl TransferItem {
    /// The serial numbers of an external receipt: `preg_split('/[\r\n,]+/', ..)`, trimmed.
    pub fn typed_serials(&self) -> Vec<String> {
        self.serial_numbers
            .split(['\r', '\n', ','])
            .map(|number| php::trim(number).to_owned())
            .filter(|number| !php::empty(Some(number)))
            .collect()
    }

    /// Serials count themselves, whatever quantity was entered.
    fn units(&self, serials: usize) -> f64 {
        match serials {
            0 => self.quantity,
            serials => serials as f64,
        }
    }
}

/// Moves stock from one branch to another, one record per product, all or none.
pub async fn send(data: &TransferData) -> laravel::Result<Vec<StockTransfer>> {
    shared::transaction(async |_| {
        let mut transfers = Vec::new();
        for item in &data.items {
            transfers.push(send_one(data, item, false).await?);
        }

        Ok(transfers)
    })
    .await
}

/// Sends stock out of the business.
///
/// PHP leaves the lot and the serials at the branch, but its deletion of such a transfer puts the
/// quantity back into the lot. Here they leave with the stock, so that the lots still add up.
pub async fn send_outside(data: &TransferData) -> laravel::Result<Vec<StockTransfer>> {
    shared::transaction(async |_| {
        let mut transfers = Vec::new();
        for item in &data.items {
            transfers.push(send_one(data, item, true).await?);
        }

        Ok(transfers)
    })
    .await
}

async fn send_one(data: &TransferData, item: &TransferItem, is_external: bool) -> laravel::Result<StockTransfer> {
    let serial_ids = serial_input::ids(&item.serial_ids);
    let quantity = item.units(serial_ids.len());

    let transfer = create!(StockTransfer {
        transfer_type: if is_external { "external" } else { "internal" },
        from_branch_id: data.from_branch_id,
        to_branch_id: (!is_external).then_some(data.to_branch_id),
        to_external_name: data.to_external_name.clone().filter(|_| is_external),
        product_id: item.product_id,
        reason_id: data.reason_id,
        quantity: units(quantity)?,
        stock_batch_id: item.stock_batch_id,
        serial_ids: stored(&serial_ids),
        note: data.note.clone(),
    })
    .await?;
    let number = number(&transfer);
    let note = data.note.as_deref();
    let out = Movement::of(&transfer, &number, note, item.stock_batch_id);
    out.record(data.from_branch_id, MovementType::TRANSFER_OUT, -quantity)
        .await?;

    if is_external {
        if let Some(stock_batch_id) = item.stock_batch_id {
            let mut batch = StockBatch::everywhere().await?.find_or_fail(stock_batch_id).await?;
            take(&mut batch, quantity).await?;
        }
        move_serials(&serial_ids, Some(data.from_branch_id), None).await?;

        return Ok(transfer);
    }

    out.record(data.to_branch_id, MovementType::TRANSFER_IN, quantity)
        .await?;
    if let Some(stock_batch_id) = item.stock_batch_id {
        let mut batch = StockBatch::everywhere().await?.find_or_fail(stock_batch_id).await?;
        batch_service::transfer_portion(&mut batch, quantity, data.to_branch_id).await?;
    }
    if !serial_ids.is_empty() {
        serial_service::transfer(&serial_ids, data.to_branch_id).await?;
    }

    Ok(transfer)
}

/// Receives stock from another branch. What comes from a lot becomes a lot of its own.
pub async fn receive(data: &TransferData) -> laravel::Result<Vec<StockTransfer>> {
    shared::transaction(async |_| {
        let mut transfers = Vec::new();
        for item in &data.items {
            let serial_ids = serial_input::ids(&item.serial_ids);
            let quantity = item.units(serial_ids.len());
            let mut transfer = create!(StockTransfer {
                transfer_type: "internal",
                from_branch_id: data.from_branch_id,
                to_branch_id: data.to_branch_id,
                product_id: item.product_id,
                reason_id: data.reason_id,
                quantity: units(quantity)?,
                stock_batch_id: item.stock_batch_id,
                serial_ids: stored(&serial_ids),
                note: data.note.clone(),
            })
            .await?;
            let number = number(&transfer);

            let source = match item.stock_batch_id {
                Some(id) => StockBatch::everywhere().await?.find(id).await?,
                None => None,
            };
            let mut received = None;
            if let Some(mut source) = source {
                take(&mut source, quantity).await?;
                let lot = new_lot(&source, data.to_branch_id, quantity, "Received via inward transfer").await?;
                received = Some(lot.id);
            }
            update!(transfer {
                destination_stock_batch_id: received
            })
            .await?;

            let note = data.note.as_deref();
            Movement::of(&transfer, &number, note, received.or(item.stock_batch_id))
                .record(data.to_branch_id, MovementType::TRANSFER_IN, quantity)
                .await?;
            Movement::of(&transfer, &number, note, item.stock_batch_id)
                .record(data.from_branch_id, MovementType::TRANSFER_OUT, -quantity)
                .await?;
            move_serials(&serial_ids, Some(data.from_branch_id), Some(data.to_branch_id)).await?;

            audit_log::record(
                "stock_transfer.inward_internal",
                &transfer,
                json!({
                    "from": data.from_branch_id,
                    "to": data.to_branch_id,
                    "product": item.product_id,
                    "quantity": quantity,
                    "note": data.note,
                }),
            )
            .await?;
            transfers.push(transfer);
        }

        Ok(transfers)
    })
    .await
}

/// Receives stock from outside the business. The lot that a line names is only the model for the
/// new one: its dates, cost and prices.
pub async fn receive_from_outside(data: &TransferData) -> laravel::Result<Vec<StockTransfer>> {
    shared::transaction(async |_| {
        let mut transfers = Vec::new();
        for item in &data.items {
            if !serial_input::ids(&item.serial_ids).is_empty() {
                return Err(exceptions::invalid_argument(
                    "For an external serial receipt, enter serial numbers instead of selecting existing serials.",
                ));
            }
            let mut serial_ids = Vec::new();
            let status = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE).await?;
            for number in item.typed_serials() {
                let serial = create!(ProductSerial {
                    product_id: item.product_id,
                    branch_id: data.to_branch_id,
                    serial_number: number,
                    status_id: status.ok_or_else(|| exceptions::runtime("The serial statuses aren't seeded."))?,
                    created_by: context::current().user_id(),
                })
                .await?;
                serial_ids.push(serial.id);
            }
            let quantity = item.units(serial_ids.len());

            let mut transfer = create!(StockTransfer {
                transfer_type: "external",
                to_branch_id: data.to_branch_id,
                from_external_name: data.from_external_name.clone(),
                product_id: item.product_id,
                reason_id: data.reason_id,
                quantity: units(quantity)?,
                stock_batch_id: item.stock_batch_id,
                serial_ids: stored(&serial_ids),
                note: data.note.clone(),
            })
            .await?;
            let number = number(&transfer);

            let model = match item.stock_batch_id {
                Some(id) => StockBatch::scoped().await?.find(id).await?,
                None => None,
            };
            let mut received = None;
            if let Some(model) = model {
                let notes = "Received via inward external transfer";
                received = Some(new_lot(&model, data.to_branch_id, quantity, notes).await?.id);
            }
            update!(transfer {
                destination_stock_batch_id: received
            })
            .await?;

            let lot = received.or(item.stock_batch_id);
            Movement::of(&transfer, &number, data.note.as_deref(), lot)
                .record(data.to_branch_id, MovementType::TRANSFER_IN, quantity)
                .await?;
            transfers.push(transfer);
        }

        Ok(transfers)
    })
    .await
}

/// Puts both ends back as they were, before the transfer is deleted.
pub async fn reverse(transfer: &StockTransfer) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let number = number(transfer);
        let quantity = php::float(transfer.quantity.clone());
        let from_branch_id = transfer.from_branch_id.unwrap_or_default();
        let to_branch_id = transfer.to_branch_id.unwrap_or_default();
        let serial_ids = transfer
            .serial_ids
            .as_ref()
            .map(|serials| serial_input::ids(serials))
            .unwrap_or_default();
        let received = transfer.destination_stock_batch_id.or(transfer.stock_batch_id);
        let note = Some("Transfer deletion reversal");
        let movement = |lot| Movement::of(transfer, &number, note, lot);

        if transfer.is_external() && transfer.is_inward() {
            movement(received)
                .record(to_branch_id, MovementType::TRANSFER_REVERSAL, -quantity)
                .await?;
            if let Some(mut lot) = lot(transfer.destination_stock_batch_id).await? {
                batch_service::consume(&mut lot, quantity).await?;
            }
            move_serials(&serial_ids, Some(to_branch_id), None).await?;
        } else if transfer.from_branch_id.is_some() {
            movement(transfer.stock_batch_id)
                .record(from_branch_id, MovementType::TRANSFER_REVERSAL, quantity)
                .await?;
        }

        if !transfer.is_external() {
            let lot_there = if transfer.is_inward() {
                received
            } else {
                transfer.stock_batch_id
            };
            movement(lot_there)
                .record(to_branch_id, MovementType::TRANSFER_REVERSAL, -quantity)
                .await?;

            if transfer.stock_batch_id.is_some() {
                let there = match transfer.destination_stock_batch_id {
                    Some(id) => lot(Some(id)).await?,
                    None => match lot(transfer.stock_batch_id).await? {
                        Some(source) => batch_service::find_counterpart(&source, to_branch_id).await?,
                        None => None,
                    },
                };
                if let Some(mut there) = there {
                    batch_service::transfer_portion(&mut there, quantity, from_branch_id).await?;
                }
            }
            if !serial_ids.is_empty() {
                serial_service::transfer(&serial_ids, from_branch_id).await?;
            }
        } else if !transfer.is_inward() {
            if let Some(mut source) = lot(transfer.stock_batch_id).await? {
                batch_service::put_back(&mut source, quantity).await?;
            }
            move_serials(&serial_ids, None, transfer.from_branch_id).await?;
        }

        audit_log::record(
            "stock_transfer.deleted",
            transfer,
            json!({
                "transfer_type": transfer.transfer_type,
                "from_branch_id": transfer.from_branch_id,
                "to_branch_id": transfer.to_branch_id,
                "to_external_name": transfer.to_external_name,
                "product_id": transfer.product_id,
                "quantity_reversed": php::float_to_string(quantity),
            }),
        )
        .await?;

        Ok(())
    })
    .await
}

/// `AuditLog::record('stock_transfer.created' or 'stock_transfer.inward_external', ..)`, after the
/// transfers are saved.
pub async fn audit(transfers: &[StockTransfer]) -> laravel::Result<()> {
    for transfer in transfers {
        let product = match transfer.product_id {
            Some(id) => Product::with_trashed()
                .await?
                .find(id)
                .await?
                .map(|product| product.name),
            None => None,
        };
        let from = branch_name(transfer.from_branch_id).await?;
        let to = branch_name(transfer.to_branch_id).await?;
        let quantity = transfer.quantity.with_scale(4).to_string();
        let (action, context) = if transfer.is_external() && transfer.is_inward() {
            let context = json!({
                "from": transfer.from_external_name,
                "to": to,
                "product": product,
                "quantity": quantity,
                "note": transfer.note,
            });
            ("stock_transfer.inward_external", context)
        } else {
            let context = json!({
                "direction": "outward",
                "transfer_type": transfer.transfer_type,
                "from": from,
                "to": if transfer.is_internal() { to } else { transfer.to_external_name.clone() },
                "product": product,
                "quantity": quantity,
                "note": transfer.note,
            });
            ("stock_transfer.created", context)
        };
        audit_log::record(action, transfer, context).await?;
    }

    Ok(())
}

async fn branch_name(id: Option<u64>) -> laravel::Result<Option<String>> {
    Ok(match id {
        Some(id) => Branch::with_trashed().await?.find(id).await?.map(|branch| branch.name),
        None => None,
    })
}

/// `TRF-2026-00012`, by the transfer's own id.
fn number(transfer: &StockTransfer) -> String {
    let year = transfer.created_at.unwrap_or_else(clock::now).year();

    format!("TRF-{year}-{:05}", transfer.id)
}

fn stored(serial_ids: &[u64]) -> Option<PhpJson> {
    (!serial_ids.is_empty()).then(|| PhpJson::from(json!(serial_ids)))
}

/// A lot at any branch: the user is usually at only one end of the transfer.
async fn lot(id: Option<u64>) -> laravel::Result<Option<StockBatch>> {
    match id {
        Some(id) => StockBatch::everywhere().await?.find(id).await,
        None => Ok(None),
    }
}

/// Takes the units out of a lot, which must have them.
async fn take(batch: &mut StockBatch, quantity: f64) -> laravel::Result<()> {
    batch_service::check_transfer(batch, quantity)?;

    batch_service::consume(batch, quantity).await
}

async fn new_lot(from: &StockBatch, branch_id: u64, quantity: f64, notes: &str) -> laravel::Result<StockBatch> {
    let number = document_number_service::next("batch").await?;
    let received = units(quantity)?;

    create!(StockBatch {
        branch_id,
        product_id: from.product_id,
        internal_batch_number: number,
        manufacture_date: from.manufacture_date,
        expiry_date: from.expiry_date,
        received_quantity: received.clone(),
        available_quantity: received,
        reserved_quantity: Decimal::from(0),
        damaged_quantity: Decimal::from(0),
        batch_cost: from.batch_cost.clone(),
        sale_price: from.sale_price.clone(),
        discount_limit_price: from.discount_limit_price.clone(),
        min_sale_price: from.min_sale_price.clone(),
        grn_item_id: from.grn_item_id,
        grn_id: from.grn_id,
        status_id: from.status_id,
        notes,
        created_by: context::current().user_id(),
    })
    .await
}

/// Moves the serials that are at one end to the other. `None` is outside the business. The user may
/// be at neither, so the branch scope is off.
async fn move_serials(serial_ids: &[u64], from: Option<u64>, to: Option<u64>) -> laravel::Result<()> {
    if serial_ids.is_empty() {
        return Ok(());
    }
    ProductSerial::everywhere()
        .await?
        .filter(ProductSerial::id.is_in(serial_ids.to_vec()))
        .filter(match from {
            Some(from) => ProductSerial::branch_id.eq(from),
            None => ProductSerial::branch_id.is_null(),
        })
        .update_values(stamps::touch(values! {
            branch_id: to,
            updated_by: context::current().user_id(),
        }))
        .await?;

    Ok(())
}

/// What the movements of one transfer have in common.
struct Movement<'a> {
    transfer: &'a StockTransfer,
    number: &'a str,
    note: Option<&'a str>,
    stock_batch_id: Option<u64>,
}

impl<'a> Movement<'a> {
    fn of(transfer: &'a StockTransfer, number: &'a str, note: Option<&'a str>, stock_batch_id: Option<u64>) -> Self {
        Self {
            transfer,
            number,
            note,
            stock_batch_id,
        }
    }

    async fn record(&self, branch_id: u64, code: &str, change: f64) -> laravel::Result<StockMovement> {
        stock_movement_service::record(
            branch_id,
            self.transfer.product_id.unwrap_or_default(),
            code,
            change,
            None,
            Some(StockTransfer::PHP_CLASS),
            Some(self.transfer.id),
            Some(self.number),
            self.note,
            None,
            None,
            self.stock_batch_id,
            false,
        )
        .await
    }
}
