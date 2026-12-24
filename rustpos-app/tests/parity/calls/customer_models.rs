//! The methods of the customer, loyalty, voucher and deal models.

use app::models::customers::{Customer, CustomerContact};
use app::models::lookups::{LoyaltyTransactionType, VoucherType};
use app::models::loyalty::{LoyaltyEarnRule, LoyaltyProgram};
use app::models::promotions::{CartDiscount, Deal, DealGroup, DiscountAuthorization};
use app::models::returns::CreditNote;
use app::models::vouchers::Voucher;
use app::services::customer_widths;
use app::tenancy::Scoped;
use laravel::model::Model;
use serde_json::Value;

use super::json;
use crate::args::{self, Args};

/// `[{ "$model": class }, method]` with named arguments.
pub async fn call(target: &Value, method: &str, with: &Value) -> Option<laravel::Result<Value>> {
    let class = target["$model"].as_str()?;
    let known = [
        Voucher::PHP_CLASS,
        VoucherType::PHP_CLASS,
        CreditNote::PHP_CLASS,
        Deal::PHP_CLASS,
        DealGroup::PHP_CLASS,
        DiscountAuthorization::PHP_CLASS,
        CartDiscount::PHP_CLASS,
        LoyaltyProgram::PHP_CLASS,
        LoyaltyEarnRule::PHP_CLASS,
    ];

    known.contains(&class).then_some(())?;

    Some(run(class, target, method, with).await)
}

async fn run(class: &str, target: &Value, method: &str, with: &Value) -> laravel::Result<Value> {
    let text = |name: &str| with[name].as_str().unwrap_or_default();

    Ok(match (class, method) {
        (Voucher::PHP_CLASS, "isBalanceBased") => find::<Voucher>(target).await?.is_balance_based().await?.into(),
        (Voucher::PHP_CLASS, "isActive") => find::<Voucher>(target).await?.is_usable().await?.into(),
        (VoucherType::PHP_CLASS, _) => {
            let kind: VoucherType = find(target).await?;
            match method {
                "isInUse" => kind.is_in_use().await?.into(),
                "isGift" => kind.is_gift().into(),
                "isPercentage" => kind.is_percentage().await?.into(),
                "defaults" => serde_json::to_value(kind.defaults())?,
                "canEncash" => kind.can_encash().into(),
                "encashmentCommission" => kind
                    .encashment_commission(with["faceValue"].as_f64().expect("a face value"))
                    .into(),
                "describeCommission" => kind.describe_commission(with["currencySymbol"].as_str()).into(),
                method => panic!("VoucherType has no {method}"),
            }
        }
        (CreditNote::PHP_CLASS, "remainingAmount") => find::<CreditNote>(target).await?.remaining_amount().into(),
        (CreditNote::PHP_CLASS, "isFullyApplied") => find::<CreditNote>(target).await?.is_fully_applied().into(),
        (CreditNote::PHP_CLASS, "pickerLabel") => find::<CreditNote>(target).await?.picker_label().into(),
        (Deal::PHP_CLASS, "isCurrentlyActive") => find::<Deal>(target).await?.is_currently_active().into(),
        (Deal::PHP_CLASS, "scheduleStatus") => find::<Deal>(target).await?.schedule_status().into(),
        (Deal::PHP_CLASS, "scheduleText") => find::<Deal>(target).await?.schedule_text().into(),
        (Deal::PHP_CLASS, "discountLabel") => find::<Deal>(target)
            .await?
            .discount_label(text("currency"))
            .await?
            .into(),
        (DealGroup::PHP_CLASS, "label") => find::<DealGroup>(target).await?.label().await?.into(),
        (DiscountAuthorization::PHP_CLASS, "status") => find::<DiscountAuthorization>(target).await?.status().into(),
        (DiscountAuthorization::PHP_CLASS, "isUsable") => {
            find::<DiscountAuthorization>(target).await?.is_usable().into()
        }
        (CartDiscount::PHP_CLASS, "isCurrentlyActive") => {
            find::<CartDiscount>(target).await?.is_currently_active().into()
        }
        (LoyaltyProgram::PHP_CLASS, "earnsWhenPaid") => find::<LoyaltyProgram>(target).await?.earns_when_paid().into(),
        (LoyaltyEarnRule::PHP_CLASS, "isCurrentlyActive") => {
            find::<LoyaltyEarnRule>(target).await?.is_currently_active().into()
        }
        (class, method) => panic!("{class} has no {method}"),
    })
}

/// The static methods.
pub async fn statics(class: &str, method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match (class, method) {
        ("Models\\Lookups\\VoucherType", "uniqueCodeFor") => {
            json(VoucherType::unique_code_for(&args.text(0, "name")).await)
        }
        ("Models\\Lookups\\VoucherType", "idOf") => json(VoucherType::id_of(&args.text(0, "code")).await),
        ("Models\\Lookups\\VoucherType", "findByCode") => Some(
            VoucherType::find_by_code(&args.text(0, "code"))
                .await
                .map(|kind| kind.as_ref().map_or(Value::Null, args::model)),
        ),
        ("Models\\Lookups\\LoyaltyTransactionType", "idOf") => {
            json(LoyaltyTransactionType::id_of(&args.text(0, "code")).await)
        }
        ("Models\\Customers\\Customer", "phoneMaxLength") => json(customer_widths::customer_phone().await),
        ("Models\\Customers\\CustomerContact", "phoneMaxLength") => json(customer_widths::contact_phone().await),
        ("Models\\Customers\\CustomerContact", "nameMaxLength") => json(customer_widths::contact_name().await),
        _ => None,
    }
}

async fn find<M: Scoped + Model<Key = u64>>(target: &Value) -> laravel::Result<M> {
    let key = target["key"].as_u64().expect("a model has a number for a key");

    M::unscoped().filter(M::META.key.eq(key)).first_or_fail().await
}
