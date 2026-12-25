//! `CreateStockTransfer`: one transfer per product, for all four kinds, and what the line editor
//! (`resources/js/stock-transfer-editor.js`) asks the server.

use std::collections::{BTreeMap, HashSet};

use admin::prelude::*;
use laravel::db::col;
use laravel::model::Relation;

use super::{StockTransferResource, can_transfer, only_branch};
use crate::models::catalog::{Product, ProductUnit};
use crate::models::inventory::{ProductSerial, StockBatch};
use crate::models::lookups::Status;
use crate::panels::app::concerns::stock_shortfall;
use crate::services::stock_exceptions::InsufficientStockException;
use crate::services::stock_transfer_service::{self, TransferData, TransferItem};
use crate::support::{exceptions, php, serial_input, text};
use crate::tenancy::context;

pub struct CreateStockTransfer;

#[async_trait]
impl Page for CreateStockTransfer {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&StockTransferResource)
    }

    fn max_content_width(&self) -> Option<&'static str> {
        Some("full")
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let direction = data["direction"].filled_text().unwrap_or_else(|| "outward".into());
        let kind = data["transfer_type"].filled_text().unwrap_or_else(|| "internal".into());
        laravel::abort_unless(can_transfer(&direction, &kind).await?, 403)?;

        let current = context::current();
        let mut transfer = TransferData {
            from_branch_id: data["from_branch_id"].id().unwrap_or_default(),
            to_branch_id: data["to_branch_id"].id().unwrap_or_default(),
            to_external_name: data["to_external_name"].filled_text(),
            from_external_name: data["from_external_name"].filled_text(),
            reason_id: data["reason_id"].id(),
            note: data["note"].filled_text(),
            items: items(&data["items"]),
        };
        let (is_inward, is_external) = (direction == "inward", kind == "external");
        if is_inward && transfer.to_branch_id == 0 {
            transfer.to_branch_id = current.branch_id().await?.unwrap_or_default();
        }
        if !is_inward && transfer.from_branch_id == 0 {
            transfer.from_branch_id = only_branch().await?.unwrap_or_default();
        }
        let source = match is_inward && is_external {
            true => transfer.to_branch_id,
            false => transfer.from_branch_id,
        };
        assert_accessible(source).await?;
        // Without a source branch, a lot is looked for at the branch that the user works at.
        let lots_at = match is_inward && is_external {
            true => current.branch_id().await?.unwrap_or_default(),
            false => transfer.from_branch_id,
        };
        validate(&transfer.items, lots_at, is_inward && is_external).await?;

        let transfers = match (is_inward, is_external) {
            (false, false) => stock_transfer_service::send(&transfer).await,
            (false, true) => stock_transfer_service::send_outside(&transfer).await,
            (true, false) => stock_transfer_service::receive(&transfer).await,
            (true, true) => stock_transfer_service::receive_from_outside(&transfer).await,
        };
        let transfers = match transfers {
            Ok(transfers) => transfers,
            Err(error) => {
                if let Some(shortage) = error.downcast_ref::<InsufficientStockException>() {
                    return Err(stock_shortfall(shortage, "data.items").await?);
                }
                if exceptions::is(&error, "InvalidArgumentException") {
                    return Err(exceptions::invalid("data.items", error.to_string()));
                }

                return Err(error);
            }
        };
        // A receipt from another branch writes its own entry.
        if !is_inward || is_external {
            stock_transfer_service::audit(&transfers).await?;
        }

        Ok(transfers.into_iter().next().map(Record::new))
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        let argument = |index: usize| arguments.get(index).unwrap_or(&Value::Null);
        laravel::abort_unless(StockTransferResource.can_create().await?, 403)?;

        match method {
            "stockTransferCatalogue" => cx.answer(catalogue().await?),
            "stockTransferProducts" => cx.answer(products(argument(0), argument(1).id()).await?),
            "stockTransferScan" => cx.answer(scan(&argument(0).text()).await?),
            method => {
                return Err(exceptions::runtime(format!(
                    "Public method [{method}] not found on component"
                )));
            }
        }

        Ok(())
    }
}

fn items(rows: &Value) -> Vec<TransferItem> {
    let rows = admin::value::entries(rows);
    let rows = rows.into_iter().map(|(_, row)| TransferItem {
        product_id: row["product_id"].id().unwrap_or_default(),
        stock_batch_id: row["stock_batch_id"].id(),
        serial_ids: row["serial_ids"].clone(),
        serial_numbers: row["serial_numbers"].text(),
        quantity: row["quantity"].float(),
    });

    rows.collect()
}

async fn assert_accessible(branch_id: u64) -> laravel::Result<()> {
    match context::current().can_access_branch(branch_id).await? {
        true => Ok(()),
        false => Err(laravel::abort_with(403, "You do not have access to the source branch.")),
    }
}

async fn validate(items: &[TransferItem], branch_id: u64, from_outside: bool) -> laravel::Result<()> {
    if items.is_empty() {
        return Err(exceptions::invalid(
            "data.items",
            "Add at least one product to the stock transfer.",
        ));
    }
    let mut seen = HashSet::new();
    let mut picked = items.iter().map(|item| item.product_id).filter(|id| *id != 0);
    if !picked.all(|id| seen.insert(id)) {
        return Err(exceptions::invalid(
            "data.items",
            "Add each product only once. Change its quantity or serial selection instead.",
        ));
    }

    for (index, item) in items.iter().enumerate() {
        let refuse =
            |field: &str, message: &str| Err(exceptions::invalid(format!("data.items.{index}.{field}"), message));
        let product = Product::scoped()
            .await?
            .filter(Product::is_active.eq(true))
            .find(item.product_id)
            .await?;
        let Some(product) = product else {
            return refuse("product_id", "Choose an active product.");
        };

        if from_outside && product.is_serial_tracked {
            let numbers = item.typed_serials();
            let different: HashSet<&String> = numbers.iter().collect();
            if numbers.is_empty() || different.len() != numbers.len() {
                return refuse("serial_numbers", "Enter a unique serial number for each received unit.");
            }
            let known = ProductSerial::scoped()
                .await?
                .filter(ProductSerial::product_id.eq(item.product_id))
                .filter(ProductSerial::serial_number.is_in(numbers));
            if known.exists().await? {
                return refuse("serial_numbers", "A serial number already exists for this product.");
            }
            continue;
        }

        let serial_ids = serial_input::ids(&item.serial_ids);
        if !serial_ids.is_empty() {
            let available = available_serials(item.product_id, branch_id)
                .await?
                .filter(ProductSerial::id.is_in(serial_ids.clone()))
                .count()
                .await?;
            if available != serial_ids.len() as u64 {
                return refuse(
                    "serial_ids",
                    "Every picked serial must be available at the source branch.",
                );
            }
            continue;
        }

        let lot = StockBatch::everywhere()
            .await?
            .filter(StockBatch::not_deactivated().await?)
            .filter(StockBatch::id.eq(item.stock_batch_id.unwrap_or_default()))
            .filter(StockBatch::product_id.eq(item.product_id))
            .filter(StockBatch::branch_id.eq(branch_id));
        if !lot.exists().await? {
            return refuse("stock_batch_id", "Choose an active lot at the source branch.");
        }
        if !(0.01..=1_000_000.0).contains(&item.quantity) {
            return refuse("quantity", "Quantity must be between 0.01 and 1,000,000.");
        }
    }

    Ok(())
}

async fn available_serials(product_id: u64, branch_id: u64) -> laravel::Result<Builder<ProductSerial>> {
    let status = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE).await?;

    Ok(ProductSerial::everywhere()
        .await?
        .filter(ProductSerial::product_id.eq(product_id))
        .filter(ProductSerial::branch_id.eq(branch_id))
        .filter(ProductSerial::status_id.eq(status.unwrap_or_default())))
}

/// Every active product with the barcodes of its packs, for the search that runs in the browser.
async fn catalogue() -> laravel::Result<Value> {
    let products = Product::scoped()
        .await?
        .filter(Product::is_active.eq(true))
        .order_by(Product::name.asc())
        .get()
        .await?;

    let mut codes: BTreeMap<u64, Vec<Value>> = BTreeMap::new();
    for chunk in products.chunks(1000) {
        let packs = ProductUnit::scoped()
            .await?
            .filter(ProductUnit::product_id.is_in(chunk.iter().map(|product| product.id).collect::<Vec<_>>()))
            .filter(ProductUnit::barcode.is_not_null())
            .filter(col("conversion_factor").gt(0))
            .get()
            .await?;
        for pack in packs {
            let code = json!({ "code": pack.barcode, "factor": php::float(pack.conversion_factor) });
            codes.entry(pack.product_id).or_default().push(code);
        }
    }

    let rows = products.into_iter().map(|product| {
        json!({
            "id": product.id,
            "name": product.name,
            "sku": product.sku,
            "barcode": product.barcode,
            "codes": codes.remove(&product.id).unwrap_or_default(),
        })
    });

    Ok(rows.collect())
}

/// The products of the form's rows, with their lots and serials at the source branch.
async fn products(ids: &Value, branch_id: Option<u64>) -> laravel::Result<Value> {
    if let Some(branch_id) = branch_id {
        assert_accessible(branch_id).await?;
    }
    let branch_id = match branch_id {
        Some(branch_id) => branch_id,
        None => context::current().branch_id().await?.unwrap_or_default(),
    };
    let mut ids = serial_input::ids(ids);
    ids.truncate(500);

    let products = Product::scoped()
        .await?
        .filter(Product::id.is_in(ids))
        .order_by(Product::name.asc())
        .get()
        .await?;
    let mut rows = Vec::new();
    for product in products {
        let lots = StockBatch::everywhere()
            .await?
            .filter(StockBatch::not_deactivated().await?)
            .filter(StockBatch::product_id.eq(product.id))
            .filter(StockBatch::branch_id.eq(branch_id))
            .order_by(StockBatch::created_at.desc())
            .get()
            .await?;
        let lots: Vec<Value> = lots
            .into_iter()
            .map(|lot| {
                let available = php::number_format(php::float(lot.available_quantity), 4);
                json!({ "id": lot.id, "label": format!("{} — {available}", lot.internal_batch_number) })
            })
            .collect();
        let serials = available_serials(product.id, branch_id)
            .await?
            .order_by(ProductSerial::serial_number.asc())
            .get()
            .await?;
        let serials: Vec<Value> = serials
            .into_iter()
            .map(|serial| json!({ "id": serial.id, "serial_number": serial.serial_number }))
            .collect();
        rows.push(json!({
            "id": product.id,
            "name": product.name,
            "sku": product.sku,
            "serial_tracked": product.is_serial_tracked,
            "lots": lots,
            "serials": serials,
        }));
    }

    Ok(rows.into())
}

/// A code that the catalogue in the browser doesn't have.
async fn scan(code: &str) -> laravel::Result<Value> {
    let code: String = php::trim(code).chars().take(100).collect();
    let mut quantity = 1.0;
    let mut product = None;
    if !code.is_empty() {
        for column in ["products.barcode", "products.sku"] {
            if product.is_none() {
                product = Product::scoped()
                    .await?
                    .filter(text::eq(column, &code)?)
                    .first()
                    .await?;
            }
        }
        if product.is_none() {
            let pack = ProductUnit::scoped()
                .await?
                .filter(text::eq("product_units.barcode", &code)?)
                .filter(ProductUnit::product.exists_where(Product::visible().await?))
                .first()
                .await?;
            if let Some(pack) = pack {
                product = Product::scoped().await?.find(pack.product_id).await?;
                quantity = php::float(pack.conversion_factor);
            }
        }
    }

    Ok(match product {
        None => json!({ "ok": false, "message": format!("No product has the barcode or code \"{code}\".") }),
        Some(product) if !product.is_active => {
            json!({ "ok": false, "message": format!("{} is switched off and cannot be transferred.", product.name) })
        }
        Some(product) => json!({ "ok": true, "product_id": product.id, "quantity": quantity }),
    })
}
