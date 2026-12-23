//! `App\Services\BarcodeLabelService`: makes a printed barcode label, and reads one that is scanned.
//!
//! [`create`] settles what the terminal would otherwise ask the cashier: which lot, which serial and
//! how many. So neither side may guess. A label whose lot is sold out, deactivated or without a price
//! is refused with a reason, and never gets another price or another lot.

use laravel::db::{self, values};
use laravel::model::create;
use laravel::numeric::Decimal;
use serde::{Deserialize, Serialize};

use crate::models::catalog::Product;
use crate::models::inventory::{BarcodeLabel, ProductSerial, StockBatch};
use crate::support::{clock, exceptions, lazy, php};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, stamps};
use crate::{batch_service, cashier_max_discount, discount_limits, document_number_service, unit_conversion_service};

/// Every branch: a label names its branch itself.
const ANY_BRANCH: Without = Without {
    tenant: false,
    branch: true,
    soft_deletes: false,
};

/// A label as its form gives it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct LabelData {
    pub product_id: u64,
    pub branch_id: Option<u64>,
    pub stock_batch_id: Option<u64>,
    pub product_serial_id: Option<u64>,
    pub quantity: Option<f64>,
    pub unit_id: Option<u64>,
    pub label_name: Option<String>,
    pub note: Option<String>,
}

/// What a scan means to a terminal.
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(untagged)]
pub enum Scan {
    Line(ScannedLine),
    Refused(Refusal),
}

/// Everything the terminal needs to add the line without a question.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct ScannedLine {
    /// Always true.
    pub ok: bool,
    pub label_id: u64,
    pub code: String,
    pub product_id: u64,
    pub product_name: String,
    /// In the product's base unit.
    pub quantity: f64,
    pub serial_ids: Vec<u64>,
    pub lot: ScannedLot,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct ScannedLot {
    pub id: u64,
    pub internal_batch_number: Option<String>,
    /// For display: the sale takes the price from the lot again.
    pub sale_price: f64,
    pub limit_price: Option<f64>,
    pub max_discount: Option<f64>,
    pub expiry_date: Option<String>,
    pub available_quantity: f64,
}

/// Why a label can't be sold as printed, in words for the cashier.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Refusal {
    /// Always false.
    pub ok: bool,
    pub message: String,
}

/// Fails when a scan of the label couldn't mean exactly one thing.
pub async fn create(data: &LabelData) -> laravel::Result<BarcodeLabel> {
    let product = Product::scoped().await?.find(data.product_id).await?.ok_or_else(|| {
        exceptions::exception(
            "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
            format!(
                "No query results for model [{}] {}",
                Product::PHP_CLASS,
                data.product_id
            ),
        )
    })?;
    let serial_id = data.product_serial_id;
    let mut batch_id = data.stock_batch_id;
    assert_tracking_satisfied(&product, batch_id, serial_id).await?;

    // The lot of a serial is the one it was received on.
    if let Some(serial_id) = serial_id {
        let received_on: Option<u64> = ProductSerial::scoped_without(ANY_BRANCH)
            .await?
            .filter(ProductSerial::id.eq(serial_id))
            .value(ProductSerial::stock_batch_id)
            .await?
            .flatten();
        batch_id = received_on.or(batch_id);
    }

    let quantity = data.quantity.unwrap_or(1.0);
    if quantity <= 0.0 {
        return Err(exceptions::runtime("A label must carry a quantity greater than zero."));
    }
    if serial_id.is_some() && (quantity - 1.0).abs() > 0.0001 {
        return Err(exceptions::runtime(
            "A serial-numbered label always stands for exactly one item.",
        ));
    }

    let unit_id = data.unit_id.or(product.base_unit_id).filter(|id| *id != 0);
    if let Some(serial_id) = serial_id {
        claim_serial(serial_id).await?;
    }
    let code = document_number_service::next("barcode_label").await?;
    let base_quantity = match unit_id {
        Some(unit_id) => unit_conversion_service::to_base_unit(&product, unit_id, quantity).await?,
        None => quantity,
    };

    create!(BarcodeLabel {
        code,
        product_id: product.id,
        branch_id: data.branch_id,
        stock_batch_id: batch_id,
        product_serial_id: serial_id,
        quantity: php::decimal(quantity)?,
        unit_id,
        base_quantity: php::decimal(base_quantity)?,
        label_name: data.label_name.clone(),
        note: data.note.clone(),
        is_active: true,
    })
    .await
}

/// One item, one label. A deleted label lets go of its serial, because the unique index counts it.
async fn claim_serial(serial_id: u64) -> laravel::Result<()> {
    let existing = BarcodeLabel::scoped_without(ANY_BRANCH)
        .await?
        .filter(BarcodeLabel::product_serial_id.eq(serial_id))
        .first()
        .await?;
    if let Some(BarcodeLabel { code, .. }) = existing {
        return Err(exceptions::runtime(format!(
            "That serial number already has label {code}. Delete that label first if it was made by mistake."
        )));
    }

    BarcodeLabel::scoped_without(Without {
        soft_deletes: true,
        ..ANY_BRANCH
    })
    .await?
    .filter(BarcodeLabel::deleted_at.is_not_null())
    .filter(BarcodeLabel::product_serial_id.eq(serial_id))
    .update_values(stamps::touch(values! { product_serial_id: None::<u64> }))
    .await?;

    Ok(())
}

/// Reads a scanned code. The lot, its price and its stock are those of now, not of when the label was
/// printed.
pub async fn resolve(code: &str, branch_id: u64) -> laravel::Result<Scan> {
    let label = BarcodeLabel::scoped_without(ANY_BRANCH)
        .await?
        .filter(BarcodeLabel::code.eq(php::trim(code)))
        .with(BarcodeLabel::product)
        .first()
        .await?;

    let Some(label) = label.filter(|label| label.is_active) else {
        return Ok(refuse(
            "That label is not on file. It may have been deleted or printed on another system.",
        ));
    };
    if label.branch_id.is_some_and(|id| id != branch_id) {
        return Ok(refuse("This label was printed for another branch."));
    }
    let Some(product) = label.product.as_ref().filter(|product| product.is_active) else {
        return Ok(refuse("The product on this label is no longer active."));
    };
    let Some(lot) = sellable_lot_for(&label, branch_id).await? else {
        return Ok(refuse(
            "The lot on this label has no sellable stock with a price at this branch.",
        ));
    };

    let mut serial_ids = Vec::new();
    if label.product_serial_id.is_some() {
        let serial = lazy::one(label.serial.try_loaded(), label.product_serial_id).await?;
        let serial = match serial {
            Some(serial) if serial.is_available().await? && serial.branch_id == Some(branch_id) => serial,
            _ => {
                return Ok(refuse(
                    "The serial on this label is no longer available at this branch.",
                ));
            }
        };
        serial_ids.push(serial.id);
    }

    let limit_price = if discount_limits::enabled().await? {
        discount_limits::for_lot(&lot).await?.limit
    } else {
        None
    };
    let max_discount = cashier_max_discount::for_lots(std::slice::from_ref(&lot))
        .await?
        .remove(&lot.id);

    Ok(Scan::Line(ScannedLine {
        ok: true,
        label_id: label.id,
        product_id: product.id,
        product_name: label.display_name(),
        quantity: php::round(php::float(label.base_quantity.clone()), 4),
        serial_ids,
        code: label.code,
        lot: ScannedLot {
            id: lot.id,
            internal_batch_number: Some(lot.internal_batch_number),
            sale_price: lot.sale_price.map_or(0.0, php::float),
            limit_price,
            max_discount,
            expiry_date: lot.expiry_date.map(|date| date.to_string()),
            available_quantity: php::float(lot.available_quantity),
        },
    }))
}

fn refuse(message: &str) -> Scan {
    Scan::Refused(Refusal {
        ok: false,
        message: message.to_owned(),
    })
}

/// Counts that the labels went to a printer.
pub async fn mark_printed(labels: &[BarcodeLabel]) -> laravel::Result<()> {
    if labels.is_empty() {
        return Ok(());
    }
    let ids: Vec<u64> = labels.iter().map(|label| label.id).collect();

    BarcodeLabel::scoped_without(ANY_BRANCH)
        .await?
        .filter(BarcodeLabel::id.is_in(ids))
        .update_values(stamps::touch(values! {
            printed_count: db::raw!("printed_count + 1"),
            last_printed_at: clock::now(),
        }))
        .await?;

    Ok(())
}

/// The lot that a scan sells from. A label for a lot sells that one or nothing. Without a lot, it's
/// the product's one lot at the branch. Either way it must have stock and a price.
async fn sellable_lot_for(label: &BarcodeLabel, branch_id: u64) -> laravel::Result<Option<StockBatch>> {
    let sellable = StockBatch::everywhere()
        .await?
        .filter(StockBatch::branch_id.eq(branch_id))
        .filter(StockBatch::active().await?)
        .filter(StockBatch::available_quantity.gt(Decimal::from(0)))
        .filter(StockBatch::sale_price.is_not_null());
    if let Some(batch_id) = label.stock_batch_id {
        return sellable.filter(StockBatch::id.eq(batch_id)).first().await;
    }

    let unified = batch_service::unified_batch_for(label.product_id, branch_id).await?;
    let unified = unified.filter(|lot| php::float(lot.available_quantity.clone()) > 0.0 && lot.sale_price.is_some());

    // Old data may have more than one lot, where the newest is the one that is empty or unpriced.
    match unified {
        Some(lot) => Ok(Some(lot)),
        None => {
            sellable
                .filter(StockBatch::product_id.eq(label.product_id))
                .first()
                .await
        }
    }
}

/// The label must answer every question that the product's tracking asks on a scan.
async fn assert_tracking_satisfied(
    product: &Product,
    batch_id: Option<u64>,
    serial_id: Option<u64>,
) -> laravel::Result<()> {
    if batch_id.is_none() && serial_id.is_none() && product.tracks_batches().await? {
        return Err(exceptions::runtime(
            "This product is batch-tracked — pick the lot the label is for.",
        ));
    }
    if serial_id.is_none() && product.tracks_serials().await? {
        return Err(exceptions::runtime(
            "This product is serial-tracked — pick the serial number the label is for.",
        ));
    }

    if let Some(serial_id) = serial_id {
        let serial = ProductSerial::scoped_without(ANY_BRANCH).await?.find(serial_id).await?;
        if serial.is_none_or(|serial| serial.product_id != product.id) {
            return Err(exceptions::runtime(
                "That serial number does not belong to this product.",
            ));
        }
    }
    if let Some(batch_id) = batch_id {
        let lot = StockBatch::everywhere().await?.find(batch_id).await?;
        if lot.is_none_or(|lot| lot.product_id != product.id) {
            return Err(exceptions::runtime("That lot does not belong to this product."));
        }
    }

    Ok(())
}
