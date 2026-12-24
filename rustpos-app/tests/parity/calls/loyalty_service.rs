use app::models::customers::Customer;
use app::models::loyalty::CustomerLoyaltyBalance;
use app::models::returns::ReturnDoc;
use app::models::sales::Invoice;
use app::services::loyalty_service as service;
use serde_json::Value;

use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "activeProgram"
        | "earn"
        | "reverseEarn"
        | "resync"
        | "onPaymentStatusChanged"
        | "clawbackForReturn"
        | "restoreClawback"
        | "expiringWithin"
        | "redeem"
        | "reverse"
        | "earnConfig"
        | "evaluateTier"
        | "adjust"
        | "expireDue" => Some(run(method, args).await),
        _ => None,
    }
}

async fn run(method: &str, args: &Args) -> laravel::Result<Value> {
    match method {
        "activeProgram" => {
            let program = service::active_program().await?;

            return Ok(program.as_ref().map_or(Value::Null, args::model));
        }
        "earn" => {
            let customer: Customer = args.model(0, "customer").await?;
            let earned = service::earn(&customer, &args.model::<Invoice>(1, "invoice").await?).await?;

            return Ok(earned.as_ref().map_or(Value::Null, args::model));
        }
        "expiringWithin" => {
            let customer: Customer = args.model(0, "customer").await?;

            return Ok(service::expiring_within(&customer, args.to(1, "days")).await?.into());
        }
        "redeem" => {
            let customer: Customer = args.model(0, "customer").await?;
            let invoice: Option<Invoice> = args.optional_model(2, "invoice").await?;

            return Ok(service::redeem(&customer, args.float(1, "points"), invoice.as_ref())
                .await?
                .into());
        }
        "earnConfig" => return Ok(serde_json::to_value(service::earn_config().await?)?),
        "expireDue" => return Ok(service::expire_due().await?.into()),
        "reverseEarn" => service::reverse_earn(&args.model::<Invoice>(0, "invoice").await?).await?,
        "resync" => service::resync(&args.model::<Invoice>(0, "invoice").await?).await?,
        "reverse" => service::reverse(&args.model::<Invoice>(0, "invoice").await?).await?,
        "onPaymentStatusChanged" => {
            let from: Option<String> = args.to(1, "from");
            let invoice: Invoice = args.model(0, "invoice").await?;

            service::on_payment_status_changed(&invoice, from.as_deref(), &args.text(2, "to")).await?;
        }
        "clawbackForReturn" => service::clawback_for_return(&args.model::<ReturnDoc>(0, "return").await?).await?,
        "restoreClawback" => service::restore_clawback(&args.model::<ReturnDoc>(0, "return").await?).await?,
        "evaluateTier" => {
            service::evaluate_tier(&mut args.model::<CustomerLoyaltyBalance>(0, "balance").await?).await?;
        }
        _ => {
            let customer: Customer = args.model(0, "customer").await?;

            service::adjust(&customer, args.float(1, "points"), &args.text(2, "description")).await?;
        }
    }

    Ok(Value::Null)
}
