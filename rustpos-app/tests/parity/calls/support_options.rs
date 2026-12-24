//! `App\Support`: reasons, quantities, timezones and stored pictures.

use app::models::lookups::UnitOfMeasure;
use app::support::locale::timezone_options;
use app::support::{quantity, reason_options as reasons, stored_image};
use serde_json::Value;

use super::json;
use super::settings::object;
use crate::args::Args;

pub async fn reason_options(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let text = |index, name| args.get(index, name).as_str();
    // The scenarios use the reasons of a recall, or none at all.
    let options = |index| {
        if args.get(index, "options").is_null() {
            &[]
        } else {
            reasons::batch_recall()
        }
    };

    let list = match method {
        "isOther" => return json(Ok(reasons::is_other(text(0, "reason")))),
        "combine" => return json(Ok(reasons::combine(text(0, "reason"), text(1, "detail"), options(2)))),
        "split" => return json(Ok(reasons::split(text(0, "stored"), options(1)))),
        "tillVariance" => reasons::till_variance(),
        "cardMachineVariance" => reasons::card_machine_variance(),
        "cardMachineAdjustment" => reasons::card_machine_adjustment(),
        "creditNoteVoid" => reasons::credit_note_void(),
        "purchaseOrderCancel" => reasons::purchase_order_cancel(),
        "salesOrderCancel" => reasons::sales_order_cancel(),
        "batchDeactivate" => reasons::batch_deactivate(),
        "batchRecall" => reasons::batch_recall(),
        "serialWriteOff" => reasons::serial_write_off(),
        "voucherVoid" => reasons::voucher_void(),
        "supplierReturn" => reasons::supplier_return(),
        _ => return None,
    };

    json(Ok(object(list.iter().copied())))
}

pub async fn quantity(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let index = usize::from(method == "format");
    let unit = match args.optional_model::<UnitOfMeasure>(index, "unit").await {
        Ok(unit) => unit,
        Err(error) => return Some(Err(error)),
    };

    match method {
        "format" => json(Ok(quantity::format(args.float(0, "quantity"), unit.as_ref()))),
        "unitLabel" => json(Ok(quantity::unit_label(unit.as_ref()))),
        _ => None,
    }
}

pub async fn timezones(method: &str, _args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "grouped" => json(
            timezone_options::grouped()
                .map(|groups| object(groups.into_iter().map(|(region, zones)| (region, object(zones))))),
        ),
        _ => None,
    }
}

/// `Product::resolveStoredImage()`, from the `HasStoredImage` trait.
pub async fn stored_image(value: &Value) -> Option<laravel::Result<Value>> {
    json(stored_image::resolve(value.as_str()).await)
}
