//! `App\Services\StockWithdrawalService`: stock that leaves without a sale, such as for the owner's
//! own use.

use data::models::catalog::Product;
use data::models::inventory::{ProductSerial, StockBatch, StockWithdrawal, StockWithdrawalItem};
use data::models::lookups::MovementType;
use data::models::{BranchStock, User};
use data::services::audit_log;
use data::support::{exceptions, mixed, php, serial_input, shared};
use data::tenancy::scope::Without;
use data::tenancy::{Scoped, context};
use laravel::model::create;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::stock_columns::quantity as units;
use crate::{batch_service, serial_service, stock_movement_service};

/// Why stock is withdrawn: stored keys and their labels.
pub const REASONS: [(&str, &str); 5] = [
    ("personal_use", "Personal use"),
    ("internal_consumption", "Internal consumption"),
    ("staff_use", "Staff use"),
    ("donation", "Donation"),
    ("promotional_giveaway", "Promotional giveaway"),
];

/// One product to withdraw, as the form gives it.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct WithdrawalLine {
    pub product_id: Value,
    pub stock_batch_id: Value,
    pub quantity: Value,
    pub product_serial_id: Value,
}

/// `self::REASONS[$reason]`.
pub fn reason_label(reason: &str) -> Option<&'static str> {
    REASONS.iter().find(|(key, _)| *key == reason).map(|(_, label)| *label)
}

/// Takes the lines out of the branch's stock. Nothing is saved when one of them can't be.
pub async fn create(
    branch_id: u64,
    recipient_user_id: u64,
    reason: &str,
    items: &[WithdrawalLine],
    note: Option<&str>,
) -> laravel::Result<StockWithdrawal> {
    let current = context::current();
    let Some(user) = current.user() else {
        return Err(laravel::abort(403));
    };
    laravel::abort_unless(user.has_permission_to("pos.stock_withdrawal").await?, 403)?;
    laravel::abort_unless(current.can_access_branch(branch_id).await?, 403)?;

    let label = match reason_label(reason) {
        Some(label) if !items.is_empty() => label,
        _ => {
            return Err(exceptions::invalid(
                "data.items",
                "Select a reason and at least one product.",
            ));
        }
    };
    let recipient = User::scoped()
        .await?
        .filter(User::id.eq(recipient_user_id))
        .filter(User::status.eq(User::STATUS_ACTIVE))
        .first()
        .await?;
    let Some(recipient) = recipient else {
        return Err(exceptions::invalid(
            "data.recipient_user_id",
            "Select an active recipient.",
        ));
    };

    shared::transaction(async |_| {
        let mut withdrawal = create!(StockWithdrawal {
            branch_id,
            recipient_user_id: recipient.id,
            recipient_name: recipient.name.clone(),
            reason,
            note: note.map(str::to_owned),
            created_by: current.user_id(),
            performed_by_name: user.name.clone(),
        })
        .await?;

        for (index, line) in items.iter().enumerate() {
            withdraw(&withdrawal, &format!("data.items.{index}"), line, label).await?;
        }

        withdrawal.load(StockWithdrawal::items).await?;
        let items: Vec<Value> = withdrawal
            .items
            .iter()
            .map(|item| {
                json!({
                    "product_name": item.product_name,
                    "quantity": item.quantity.clone().with_scale(4).to_string(),
                    "stock_batch_id": item.stock_batch_id,
                    "product_serial_id": item.product_serial_id,
                })
            })
            .collect();
        audit_log::record(
            "stock_withdrawal.created",
            &withdrawal,
            json!({
                "branch_id": branch_id,
                "recipient": recipient.name,
                "reason": reason,
                "items": items,
            }),
        )
        .await?;

        Ok(withdrawal)
    })
    .await
}

/// `path` is the line's place in the form, for its error messages.
async fn withdraw(withdrawal: &StockWithdrawal, path: &str, line: &WithdrawalLine, label: &str) -> laravel::Result<()> {
    let branch_id = withdrawal.branch_id;
    let product = match id(&line.product_id) {
        Some(product_id) => {
            Product::scoped()
                .await?
                .filter(Product::id.eq(product_id))
                .filter(Product::is_active.eq(true))
                .first()
                .await?
        }
        None => None,
    };
    let quantity = finite(&line.quantity).filter(|quantity| *quantity > 0.0);
    let (Some(product), Some(quantity), Some(batch_id)) = (product, quantity, id(&line.stock_batch_id)) else {
        return Err(exceptions::invalid(
            path,
            "Select an active product, lot and a positive quantity.",
        ));
    };
    let on = |field: &str, message: &str| exceptions::invalid(format!("{path}.{field}"), message);
    if php::round(quantity, 4) != quantity {
        return Err(on("quantity", "Use at most four decimal places."));
    }

    // The same lock order as posting an invoice: the branch's total, then the lot.
    BranchStock::everywhere()
        .await?
        .filter(BranchStock::branch_id.eq(branch_id))
        .filter(BranchStock::product_id.eq(product.id))
        .lock_for_update()
        .first()
        .await?;
    let batch = StockBatch::everywhere()
        .await?
        .filter(StockBatch::id.eq(batch_id))
        .lock_for_update()
        .first()
        .await?;
    let mut batch = match batch {
        Some(batch) if batch.branch_id == branch_id && batch.product_id == product.id && batch.is_active().await? => {
            batch
        }
        _ => {
            return Err(on(
                "stock_batch_id",
                "Select an active lot at this branch for this product.",
            ));
        }
    };
    if php::float(batch.available_quantity.clone()) + 0.00001 < quantity {
        return Err(on("quantity", "The selected lot does not have enough available stock."));
    }

    let serial_id = id(&line.product_serial_id);
    let mut serial = None;
    if product.tracks_serials().await? {
        let serial_id = match serial_id {
            Some(serial_id) if quantity == 1.0 => serial_id,
            _ => return Err(on("product_serial_id", "Select one serial per line with quantity 1.")),
        };
        let found = ProductSerial::scoped_without(Without {
            branch: true,
            ..Without::default()
        })
        .await?
        .filter(ProductSerial::id.eq(serial_id))
        .lock_for_update()
        .first()
        .await?;
        serial = match found {
            Some(found)
                if found.is_available().await?
                    && found.branch_id == Some(branch_id)
                    && found.product_id == product.id
                    && found.stock_batch_id == Some(batch_id) =>
            {
                Some(found)
            }
            _ => {
                return Err(on(
                    "product_serial_id",
                    "Select an available serial from this lot and branch.",
                ));
            }
        };
    } else if serial_id.is_some() {
        return Err(on("product_serial_id", "This product does not use serial numbers."));
    }

    create!(StockWithdrawalItem {
        stock_withdrawal_id: withdrawal.id,
        product_id: product.id,
        product_name: product.name.clone(),
        stock_batch_id: batch.id,
        product_serial_id: serial.as_ref().map(|serial| serial.id),
        quantity: units(quantity)?,
    })
    .await?;
    let movement = stock_movement_service::record(
        branch_id,
        product.id,
        MovementType::STOCK_WITHDRAWAL,
        -quantity,
        None,
        Some(StockWithdrawal::PHP_CLASS),
        Some(withdrawal.id),
        Some(&format!("SW-{:06}", withdrawal.id)),
        Some(&format!("{label} — {}", withdrawal.recipient_name)),
        None,
        None,
        Some(batch.id),
        false,
    )
    .await?;
    batch_service::consume(&mut batch, quantity).await?;
    if let Some(serial) = &mut serial {
        serial_service::link_to_movement(&movement, &[serial.id]).await?;
        let reason = format!("Stock withdrawal #{} for {}", withdrawal.id, withdrawal.recipient_name);
        serial_service::write_off(serial, &reason).await?;
    }

    Ok(())
}

/// `(int) $value`, when it's above zero.
fn id(value: &Value) -> Option<u64> {
    u64::try_from(serial_input::int(value)).ok().filter(|id| *id > 0)
}

/// `filter_var($value, FILTER_VALIDATE_FLOAT)`, or `None` for `false`.
fn finite(value: &Value) -> Option<f64> {
    let text = mixed::text(value);

    php::is_numeric(&text)
        .then(|| php::float_from_str(&text))
        .filter(|number| number.is_finite())
}
