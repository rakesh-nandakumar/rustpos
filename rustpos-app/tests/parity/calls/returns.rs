//! Customer returns, the sale that one is made against, and exchanges at the till.

use app::models::returns::ReturnDoc;
use app::models::sales::{Invoice, PosSession};
use app::services::return_service;
use app::services::returns::{pos_exchange, returnable_sale};
use app::support::mixed;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

type Answer = Option<laravel::Result<Value>>;

pub async fn returns(method: &str, args: &Args) -> Answer {
    let done = async {
        Ok(match method {
            "create" => {
                let lines: Vec<Value> = args.to(1, "lines");
                let device_till = mixed::id(args.session("pos_till_id"));

                args::model(&return_service::create(args.get(0, "header"), &lines, device_till).await?)
            }
            "delete" => {
                let mut return_doc: ReturnDoc = args.model(0, "return").await?;
                return_service::delete(&mut return_doc).await?;

                Value::Null
            }
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(Box::pin(done).await)
}

pub async fn returnable(method: &str, args: &Args) -> Answer {
    let done = async {
        Ok(match method {
            "payload" => {
                let invoice: Invoice = args.model(0, "invoice").await?;

                value!(returnable_sale::payload(&invoice).await?)
            }
            "byCode" => returnable_sale::by_code(&args.text(0, "code"))
                .await?
                .as_ref()
                .map_or(Value::Null, args::model),
            "productByCode" => returnable_sale::product_by_code(&args.text(0, "code"))
                .await?
                .as_ref()
                .map_or(Value::Null, args::model),
            "lineAmount" => {
                let line = args.get(0, "line");
                let [paid, sold] = ["paid_total", "quantity"].map(|field| mixed::float(&line[field]));

                value!(returnable_sale::amount_of(paid, sold, args.float(1, "quantity")))
            }
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(done.await)
}

pub async fn exchange(method: &str, args: &Args) -> Answer {
    let done = async {
        Ok(match method {
            "quote" => pos_exchange::quote(args.get(0, "request")).await?,
            "book" => {
                let session_id = mixed::id(args.get(2, "sessionId"));

                args::model(&pos_exchange::book(args.get(0, "quote"), args.to(1, "branchId"), session_id).await?)
            }
            "giveCashBack" => {
                let mut return_doc: ReturnDoc = args.model(0, "return").await?;
                let session: PosSession = args.model(1, "session").await?;
                pos_exchange::give_cash_back(&mut return_doc, &session, args.float(2, "amount")).await?;

                Value::Null
            }
            "link" => {
                let mut return_doc: ReturnDoc = args.model(0, "return").await?;
                let invoice: Invoice = args.model(1, "invoice").await?;
                let approver = args.get(3, "approver").as_str();
                pos_exchange::link(&mut return_doc, &invoice, args.float(2, "amount"), approver).await?;

                Value::Null
            }
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(Box::pin(done).await)
}
