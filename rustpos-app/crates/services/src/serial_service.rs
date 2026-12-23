//! `App\Services\SerialService`: the units of `product_serials`, one row per serial number. Every
//! change also adds a row to the serial's history.

use data::models::StockMovement;
use data::models::inventory::{ProductSerial, SerialOwnershipHistory, SerialRepairHistory};
use data::models::lookups::Status;
use data::support::{clock, exceptions, shared};
use data::tenancy::{Scoped, context, stamps};
use laravel::db::{col, values};
use laravel::model::{create, update};
use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};

use crate::stock_exceptions::StockReferenceException;

/// PHP's `$data` array of a repair.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct RepairData {
    pub branch_id: Option<u64>,
    pub description: String,
    pub started_at: Date,
    pub repaired_by: Option<String>,
    pub notes: Option<String>,
}

/// Creates the serials of a GRN line. Blank numbers are left out.
pub async fn create_from_grn(
    product_id: u64,
    stock_batch_id: Option<u64>,
    branch_id: u64,
    serial_numbers: &[String],
) -> laravel::Result<Vec<ProductSerial>> {
    let status = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE).await?;
    let mut created = Vec::new();
    for number in serial_numbers {
        let number = number.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']);
        if number.is_empty() {
            continue;
        }
        let serial = create!(ProductSerial {
            product_id,
            stock_batch_id,
            branch_id,
            serial_number: number,
            status_id: known(status)?,
            created_by: context::current().user_id(),
        })
        .await?;
        log(&serial, "received", Owner::default(), None).await?;
        created.push(serial);
    }

    Ok(created)
}

/// Fails with a [`StockReferenceException`] unless the serial can be sold.
pub async fn validate_available(serial: &ProductSerial) -> laravel::Result<()> {
    if serial.is_available().await? {
        return Ok(());
    }
    let status = serial.status_code().await?.unwrap_or_default();
    let message = format!(
        "Serial #{} is not available (current status: {status})",
        serial.serial_number
    );

    Err(StockReferenceException::serial(Some(serial.product_id), message).into())
}

/// Marks a serial as sold on an invoice.
pub async fn assign_to_invoice(serial: &mut ProductSerial, invoice_id: u64, customer_id: u64) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(Status::SERIAL_SOLD).await?,
        current_customer_id: Some(customer_id),
        branch_id: None,
        updated_by: context::current().user_id(),
    })
    .await?;
    let owner = Owner {
        customer_id: Some(customer_id),
        invoice_id: Some(invoice_id),
        return_id: None,
    };

    log(serial, "sold", owner, None).await
}

/// Keeps a returned serial at the branch, outside the available stock.
pub async fn return_serial(serial: &mut ProductSerial, return_id: u64, branch_id: u64) -> laravel::Result<()> {
    bring_back(serial, Status::SERIAL_RETURNED, branch_id).await?;

    log(serial, "returned", Owner::returned(return_id), None).await
}

/// Puts a returned serial back into the available stock.
pub async fn restore_to_stock(serial: &mut ProductSerial, branch_id: u64) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(Status::SERIAL_AVAILABLE).await?,
        branch_id: Some(branch_id),
        updated_by: context::current().user_id(),
    })
    .await?;

    log(serial, "restocked", Owner::default(), None).await
}

/// Takes back a sold serial on a customer's return: into the available stock, or as damaged.
pub async fn receive_return(
    serial: &mut ProductSerial,
    return_id: u64,
    branch_id: u64,
    is_damaged: bool,
) -> laravel::Result<()> {
    let (status, event) = if is_damaged {
        (Status::SERIAL_DAMAGED, "returned_damaged")
    } else {
        (Status::SERIAL_AVAILABLE, "returned")
    };
    bring_back(serial, status, branch_id).await?;

    log(serial, event, Owner::returned(return_id), None).await
}

/// Undoes a sale when its invoice is deleted.
pub async fn reverse_sale(serial: &mut ProductSerial, branch_id: u64) -> laravel::Result<()> {
    bring_back(serial, Status::SERIAL_AVAILABLE, branch_id).await?;

    log(serial, "sale_reversed", Owner::default(), None).await
}

/// Sends a serial back to its supplier. It belongs to no branch then, so nobody can sell it.
pub async fn return_to_supplier(serial: &mut ProductSerial, reference_number: &str) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(Status::SERIAL_RETURNED_TO_SUPPLIER).await?,
        branch_id: None,
        notes: format!("Returned to supplier via {reference_number}"),
        updated_by: context::current().user_id(),
    })
    .await?;

    log(
        serial,
        "returned_to_supplier",
        Owner::default(),
        Some(&format!("PRN {reference_number}")),
    )
    .await
}

/// Undoes [`return_to_supplier`] when the return is deleted.
pub async fn reverse_return_to_supplier(
    serial: &mut ProductSerial,
    branch_id: u64,
    reference_number: &str,
) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(Status::SERIAL_AVAILABLE).await?,
        branch_id: Some(branch_id),
        notes: None,
        updated_by: context::current().user_id(),
    })
    .await?;
    let notes = format!("PRN {reference_number} deleted");

    log(serial, "return_to_supplier_reversed", Owner::default(), Some(&notes)).await
}

/// The sold serial with this number, which a customer brings back.
///
/// A sold serial belongs to no branch, so the branch scope hides it from a user who is limited to a
/// branch. That's PHP's behaviour too.
pub async fn find_sold_serial(product_id: u64, serial_number: &str) -> laravel::Result<Option<ProductSerial>> {
    let sold = Status::id_of(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_SOLD).await?;

    ProductSerial::scoped()
        .await?
        .filter(ProductSerial::product_id.eq(product_id))
        .filter(ProductSerial::serial_number.eq(serial_number))
        .filter(col("status_id").eq(sold))
        .first()
        .await
}

/// Moves serials to another branch, for a stock transfer.
pub async fn transfer(serial_ids: &[u64], to_branch_id: u64) -> laravel::Result<()> {
    ProductSerial::scoped()
        .await?
        .filter(ProductSerial::id.is_in(serial_ids.to_vec()))
        .update_values(stamps::touch(values! {
            branch_id: to_branch_id,
            updated_by: context::current().user_id(),
        }))
        .await?;

    Ok(())
}

pub async fn mark_damaged(serial: &mut ProductSerial, notes: &str) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(Status::SERIAL_DAMAGED).await?,
        notes,
        updated_by: context::current().user_id(),
    })
    .await?;

    log(serial, "damaged", Owner::default(), Some(notes)).await
}

pub async fn mark_lost(serial: &mut ProductSerial, notes: &str) -> laravel::Result<()> {
    remove(serial, Status::SERIAL_LOST, notes).await?;

    log(serial, "lost", Owner::default(), Some(notes)).await
}

/// Writes a serial off for good.
pub async fn write_off(serial: &mut ProductSerial, reason: &str) -> laravel::Result<()> {
    remove(serial, Status::SERIAL_WRITTEN_OFF, reason).await?;

    log(serial, "written_off", Owner::default(), Some(reason)).await
}

/// Sends a serial into repair.
pub async fn begin_repair(serial: &mut ProductSerial, data: &RepairData) -> laravel::Result<SerialRepairHistory> {
    update!(serial {
        status_id: status_id(Status::SERIAL_UNDER_REPAIR).await?,
        updated_by: context::current().user_id(),
    })
    .await?;
    log(serial, "under_repair", Owner::default(), Some(&data.description)).await?;

    create!(SerialRepairHistory {
        product_serial_id: serial.id,
        branch_id: data.branch_id,
        description: &data.description,
        started_at: data.started_at,
        repaired_by: data.repaired_by.clone(),
        notes: data.notes.clone(),
        created_by: context::current().user_id(),
    })
    .await
}

/// Ends a repair. `outcome` is `repaired`, `unrepairable` or `returned_to_customer`.
pub async fn complete_repair(
    repair: &mut SerialRepairHistory,
    outcome: &str,
    notes: Option<&str>,
    branch_id: u64,
) -> laravel::Result<()> {
    update!(repair {
        completed_at: clock::today(),
        outcome,
        notes: notes.map(str::to_owned),
    })
    .await?;

    let Some(mut serial) = ProductSerial::scoped().await?.find(repair.product_serial_id).await? else {
        return Err(exceptions::exception(
            "Error",
            "Call to a member function update() on null",
        ));
    };
    let status = match outcome {
        "repaired" => Status::SERIAL_AVAILABLE,
        "unrepairable" => Status::SERIAL_DAMAGED,
        _ => Status::SERIAL_RETURNED,
    };
    update!(serial {
        status_id: status_id(status).await?,
        branch_id: (outcome != "returned_to_customer").then_some(branch_id),
        updated_by: context::current().user_id(),
    })
    .await?;

    log(&serial, &format!("repair_{outcome}"), Owner::default(), notes).await
}

/// Records which serials a stock movement moved.
pub async fn link_to_movement(movement: &StockMovement, serial_ids: &[u64]) -> laravel::Result<()> {
    for serial_id in serial_ids {
        let now = clock::now();
        shared::table("stock_movement_serials")
            .insert_or_ignore(values! {
                stock_movement_id: movement.id,
                product_serial_id: *serial_id,
                created_at: now,
                updated_at: now,
            })
            .await?;
    }

    Ok(())
}

// ---- private ----

/// Whom a history entry links the serial to.
#[derive(Clone, Copy, Default)]
struct Owner {
    customer_id: Option<u64>,
    invoice_id: Option<u64>,
    return_id: Option<u64>,
}

impl Owner {
    fn returned(return_id: u64) -> Self {
        Self {
            return_id: Some(return_id),
            ..Self::default()
        }
    }
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    known(Status::id_of(Status::CTX_PRODUCT_SERIAL, code).await?)
}

/// `status_id` can't be null, so PHP's insert or update fails when the tenant has no such status.
fn known(status_id: Option<u64>) -> laravel::Result<u64> {
    status_id.ok_or_else(|| laravel::Error::msg("the tenant's serial statuses are missing"))
}

/// The unit is at a branch again, and no longer a customer's.
async fn bring_back(serial: &mut ProductSerial, status: &str, branch_id: u64) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(status).await?,
        branch_id: Some(branch_id),
        current_customer_id: None,
        updated_by: context::current().user_id(),
    })
    .await
}

/// The unit is gone, so it belongs to no branch.
async fn remove(serial: &mut ProductSerial, status: &str, notes: &str) -> laravel::Result<()> {
    update!(serial {
        status_id: status_id(status).await?,
        branch_id: None,
        notes,
        updated_by: context::current().user_id(),
    })
    .await
}

async fn log(serial: &ProductSerial, event_type: &str, owner: Owner, notes: Option<&str>) -> laravel::Result<()> {
    create!(SerialOwnershipHistory {
        product_serial_id: serial.id,
        customer_id: owner.customer_id,
        invoice_id: owner.invoice_id,
        return_id: owner.return_id,
        event_type,
        occurred_at: clock::now(),
        notes: notes.map(str::to_owned),
        created_by: context::current().user_id(),
    })
    .await?;

    Ok(())
}
