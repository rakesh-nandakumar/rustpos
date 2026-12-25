//! `CardMachineService`: what each card machine should hold, and its settlements with the bank.

use app::models::returns::ReturnDoc;
use app::models::sales::{CardMachine, Invoice, PosSession, Transaction};
use app::services::card_machine_service as service;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let machine = async || args.model::<CardMachine>(0, "machine").await;
    let transaction = async || args.model::<Transaction>(0, "transaction").await;
    let text = |index: usize, name: &str| args.to::<Option<String>>(index, name);
    let time = |index: usize, name: &str| -> Option<DateTime> {
        text(index, name).map(|time| time.parse().expect("the argument is a date and time"))
    };

    let done = async {
        Ok(match method {
            "requiresMachine" => service::requires_machine(args.to(0, "branchId")).await?.into(),
            "machineForPayment" => {
                let required = args.to::<Option<bool>>(2, "required").unwrap_or_default();
                let machine = service::machine_for_payment(args.get(0, "machineId"), args.to(1, "branchId"), required);

                machine.await?.as_ref().map_or(Value::Null, args::model)
            }
            "recordPayment" => {
                let invoice: Option<Invoice> = args.optional_model(1, "invoice").await?;
                service::record_payment(&transaction().await?, invoice.as_ref()).await?;

                Value::Null
            }
            "reverseTransaction" => {
                service::reverse_transaction(&transaction().await?).await?;

                Value::Null
            }
            "restoreTransaction" => {
                service::restore_transaction(&transaction().await?).await?;

                Value::Null
            }
            "syncTransaction" => {
                let gone = args.to::<Option<bool>>(1, "gone").unwrap_or_default();
                assert!(!gone, "use reverseTransaction");
                service::sync_corrected(&transaction().await?).await?;

                Value::Null
            }
            "recordRefund" => {
                let return_doc: ReturnDoc = args.model(0, "return").await?;
                let machine: CardMachine = args.model(1, "machine").await?;
                let amount = args.float(2, "amount");
                service::record_refund(&return_doc, &machine, amount, args.to(3, "posSessionId")).await?;

                Value::Null
            }
            "reverseRefund" => {
                service::reverse_refund(&args.model(0, "return").await?).await?;

                Value::Null
            }
            "adjust" => {
                let (reason, note) = (text(3, "reason"), text(4, "note"));
                let direction = args.text(1, "direction");
                let amount = args.float(2, "amount");
                let machine = machine().await?;
                let movement = service::adjust(&machine, &direction, amount, reason.as_deref(), note.as_deref());

                args::model(&movement.await?)
            }
            "settle" => args::model(&service::settle(&machine().await?, args.get(1, "data")).await?),
            "expectedBalance" => {
                let id = match args.get(0, "machine") {
                    Value::Number(id) => id.as_u64().expect("a machine's id"),
                    _ => machine().await?.id,
                };

                service::expected_balance(id, time(1, "asOf")).await?.into()
            }
            "expectedBalances" => {
                let ids: Vec<u64> = args.to(0, "machineIds");
                let balances = service::expected_balances(&ids).await?;

                balances
                    .into_iter()
                    .map(|(id, balance)| (id.to_string(), balance.into()))
                    .collect::<Map<String, Value>>()
                    .into()
            }
            "statement" => {
                let statement = service::statement(&machine().await?, time(1, "from"), time(2, "to")).await?;

                serde_json::to_value(statement)?
            }
            "sinceLastSettlement" => {
                let since = service::since_last_settlement(&machine().await?).await?;

                value!({
                    "last": since.last.as_ref().map(args::model),
                    "brought_forward": since.brought_forward,
                    "sales": since.sales,
                    "reversals": since.reversals,
                    "refunds": since.refunds,
                    "adjustments": since.adjustments,
                    "expected": since.expected,
                    "since": since.since.map(|at| at.strftime("%Y-%m-%d %H:%M:%S").to_string()),
                    "count": since.count,
                })
            }
            "sessionBreakdown" => {
                let session: PosSession = args.model(0, "session").await?;

                serde_json::to_value(service::session_breakdown(&session).await?)?
            }
            method => panic!("CardMachineService has no {method}"),
        })
    };

    json(Box::pin(done).await)
}
