//! The cheque writer: its accounts, its register and the texts on a leaf.

use app::models::cheques::{Cheque, ChequeAccount};
use app::services::{cheque_leaf, cheque_service};
use app::support::cheque::{amount_in_words, sri_lankan_banks};
use app::tenancy::Scoped;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

pub async fn service(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        Ok(Some(match method {
            "write" => args::model(&cheque_service::write(args.get(0, "data")).await?),
            "cancel" => {
                let cheque = args.model::<Cheque>(0, "cheque").await?;

                args::model(&cheque_service::cancel(&cheque, &args.text(1, "reason")).await?)
            }
            "canPrint" => cheque_service::can_print(&args.model(0, "cheque").await?).await?.into(),
            "markPrinted" => {
                cheque_service::mark_printed(&args.model(0, "cheque").await?).await?;
                Value::Null
            }
            "saveAccount" => {
                let is_new = args.get(0, "account").get("$new").is_some();
                let account = if is_new {
                    None
                } else {
                    Some(args.model::<ChequeAccount>(0, "account").await?)
                };

                args::model(&cheque_service::save_account(account.as_ref(), args.get(1, "data")).await?)
            }
            "savePrinterSetup" => {
                let mut account = args.model::<ChequeAccount>(0, "account").await?;
                cheque_service::save_printer_setup(&mut account, args.get(1, "data")).await?;

                args::model(&account)
            }
            _ => return Ok(None),
        }))
    };

    run.await.transpose().and_then(json)
}

pub async fn words(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "make" {
        return None;
    }

    json(amount_in_words::make(&args.text(0, "amount")))
}

pub async fn banks(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let key = args.to::<Option<String>>(0, "key").unwrap_or_default();

    json(Ok(match method {
        "exists" => sri_lankan_banks::exists(args.to::<Option<String>>(0, "key").as_deref()).into(),
        "name" => sri_lankan_banks::name(&key).into(),
        "shortName" => sri_lankan_banks::short_name(&key).into(),
        "code" => sri_lankan_banks::code(&key).into(),
        "isMeasured" => sri_lankan_banks::is_measured(&key).into(),
        "keys" => sri_lankan_banks::keys().into(),
        "layout" => sri_lankan_banks::layout(&key),
        "groupedOptions" => sri_lankan_banks::grouped_options()
            .into_iter()
            .map(|(group, banks)| {
                let banks: Value = banks.into_iter().map(|(key, name)| (key.to_owned(), name)).collect();

                (group.to_owned(), banks)
            })
            .collect(),
        "forBrowser" => sri_lankan_banks::for_browser().into(),
        _ => return None,
    }))
}

/// Methods of the two models, called through Laravel's container: see `model_methods`.
pub async fn call_method(args: &Args) -> Option<laravel::Result<Value>> {
    let target = args.get(0, "callback");
    let class = target[0]["$model"].as_str()?;
    if class != Cheque::PHP_CLASS && class != ChequeAccount::PHP_CLASS {
        return None;
    }
    let model = Args::from(value!([target[0]]));
    let method = target[1].as_str()?;

    let run = async {
        if class == Cheque::PHP_CLASS {
            let cheque = model.model::<Cheque>(0, "cheque").await?;

            return Ok(match method {
                "forBrowser" => Some(cheque_leaf::cheque_for_browser(&cheque).await?),
                _ => None,
            });
        }
        let account = model.model::<ChequeAccount>(0, "account").await?;

        Ok(Some(match method {
            "label" => account.label().into(),
            "sealText" => cheque_leaf::seal_text(&account).await?.into(),
            "nextChequeNumber" => account.next_cheque_number().into(),
            "nudges" => value!(account.nudges()),
            "forBrowser" => cheque_leaf::account_for_browser(&account).await?,
            _ => return Ok(None),
        }))
    };

    run.await.transpose().and_then(json)
}
