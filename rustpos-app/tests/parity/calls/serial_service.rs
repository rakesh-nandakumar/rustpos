use app::models::StockMovement;
use app::models::inventory::{ProductSerial, SerialRepairHistory};
use app::services::serial_service as service;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(run(method, args).await)
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    let serial = || args.model::<ProductSerial>(0, "serial");
    let id = |index, name| args.to::<u64>(index, name);

    Ok(match method {
        "createFromGrn" => {
            // PHP turns each number into a string.
            let numbers: Vec<String> = args.to::<Vec<Value>>(3, "serialNumbers").iter().map(text).collect();
            let batch_id = args.to(1, "stockBatchId");

            args::models(&service::create_from_grn(id(0, "productId"), batch_id, id(2, "branchId"), &numbers).await?)
        }
        "validateAvailable" => value!(service::validate_available(&serial().await?).await?),
        "assignToInvoice" => {
            value!(service::assign_to_invoice(&mut serial().await?, id(1, "invoiceId"), id(2, "customerId")).await?)
        }
        "returnSerial" => {
            value!(service::return_serial(&mut serial().await?, id(1, "returnId"), id(2, "branchId")).await?)
        }
        "restoreToStock" => value!(service::restore_to_stock(&mut serial().await?, id(1, "branchId")).await?),
        "receiveReturn" => {
            let is_damaged = args.to(3, "isDamaged");
            let (return_id, branch_id) = (id(1, "returnId"), id(2, "branchId"));

            value!(service::receive_return(&mut serial().await?, return_id, branch_id, is_damaged).await?)
        }
        "reverseSale" => value!(service::reverse_sale(&mut serial().await?, id(1, "branchId")).await?),
        "returnToSupplier" => {
            value!(service::return_to_supplier(&mut serial().await?, &args.text(1, "referenceNumber")).await?)
        }
        "reverseReturnToSupplier" => {
            let number = args.text(2, "referenceNumber");

            value!(service::reverse_return_to_supplier(&mut serial().await?, id(1, "branchId"), &number).await?)
        }
        "findSoldSerial" => {
            let found = service::find_sold_serial(id(0, "productId"), &args.text(1, "serialNumber")).await?;

            found.as_ref().map_or(Value::Null, args::model)
        }
        "transfer" => {
            value!(service::transfer(&args.to::<Vec<u64>>(0, "serialIds"), id(1, "toBranchId")).await?)
        }
        "markDamaged" => value!(service::mark_damaged(&mut serial().await?, &notes(args)).await?),
        "markLost" => value!(service::mark_lost(&mut serial().await?, &notes(args)).await?),
        "writeOff" => value!(service::write_off(&mut serial().await?, &args.text(1, "reason")).await?),
        "beginRepair" => args::model(&service::begin_repair(&mut serial().await?, &args.to(1, "data")).await?),
        "completeRepair" => {
            let mut repair = args.model::<SerialRepairHistory>(0, "repair").await?;
            let (outcome, notes) = (args.text(1, "outcome"), args.to::<Option<String>>(2, "notes"));

            value!(service::complete_repair(&mut repair, &outcome, notes.as_deref(), id(3, "branchId")).await?)
        }
        "linkToMovement" => {
            let movement = args.model::<StockMovement>(0, "movement").await?;

            value!(service::link_to_movement(&movement, &args.to::<Vec<u64>>(1, "serialIds")).await?)
        }
        _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
    })
}

fn notes(args: &Args) -> String {
    args.to::<Option<String>>(1, "notes").unwrap_or_default()
}

fn text(value: &Value) -> String {
    value.as_str().map_or_else(|| value.to_string(), str::to_owned)
}
