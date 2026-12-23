//! Lookup and reference models.

use app::models::lookups::{
    CashMovementReason, DamageReason, DiscountType, InvoiceReversalReason, LedgerEntryType, LoyaltyTransactionType,
    MovementType, PaymentTerm, ReturnReason, Status, SupplierAddressType,
};
use app::models::reference::{Currency, Locale};
use app::tenancy::Scoped;
use serde_json::Value;

use super::json;
use super::settings::object;
use crate::args::{self, Args};

pub async fn call(model: &str, method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    macro_rules! by_code {
        ($model:ident) => {
            match method {
                "findByCode" => found($model::find_by_code(&args.text(0, "code")).await),
                _ => None,
            }
        };
        ($model:ident, id) => {
            match method {
                "idOf" => json($model::id_of(&args.text(0, "code")).await),
                _ => by_code!($model),
            }
        };
    }

    match model {
        "CashMovementReason" => by_code!(CashMovementReason),
        "DamageReason" => by_code!(DamageReason),
        "InvoiceReversalReason" => by_code!(InvoiceReversalReason),
        "ReturnReason" => by_code!(ReturnReason),
        "DiscountType" => by_code!(DiscountType, id),
        "LedgerEntryType" => by_code!(LedgerEntryType, id),
        "LoyaltyTransactionType" => by_code!(LoyaltyTransactionType, id),
        "MovementType" => by_code!(MovementType, id),
        "PaymentTerm" => by_code!(PaymentTerm, id),
        "SupplierAddressType" => by_code!(SupplierAddressType, id),
        "Status" => {
            let (context, code) = (args.text(0, "context"), args.text(1, "code"));

            match method {
                "find" => found(Status::find_in(&context, &code).await),
                "idOf" => json(Status::id_of(&context, &code).await),
                _ => None,
            }
        }
        _ => None,
    }
}

pub async fn reference(model: &str, method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match (model, method) {
        ("Currency", "findByCode") => found(Currency::find_by_code(&args.text(0, "code")).await),
        ("Currency", "selectOptions") => json(Currency::select_options().await.map(object)),
        ("Locale", "selectOptions") => json(Locale::select_options().await.map(object)),
        _ => None,
    }
}

fn found<M: Scoped>(model: laravel::Result<Option<M>>) -> Option<laravel::Result<Value>> {
    Some(model.map(|model| model.as_ref().map_or(Value::Null, args::model)))
}
