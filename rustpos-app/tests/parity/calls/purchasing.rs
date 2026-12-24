//! Goods receipts, purchase orders, purchase returns, and what suppliers are paid.

use std::collections::BTreeMap;

use app::models::inventory::{Grn, ReturnGrn};
use app::models::purchasing::{PurchaseOrder, Supplier, SupplierPayment};
use app::services::grn_payment_service::{self, Allocation};
use app::services::supplier_payment_service::{self, Uploads};
use app::services::{
    grn_discount_calculator, grn_prn_credit_service, grn_service, purchase_order_service, return_grn_service,
    supplier_invoice_service,
};
use app::support::mixed;
use serde_json::{Value, json as value};

use super::json;
use crate::args::{self, Args};

/// The items of a PHP array, whatever its keys are.
fn list(value: &Value) -> Vec<Value> {
    match value {
        Value::Array(items) => items.clone(),
        Value::Object(items) => items.values().cloned().collect(),
        _ => Vec::new(),
    }
}

pub async fn grns(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(match method {
        "create" => grn_service::create(args.get(0, "header"), &list(args.get(1, "lines")))
            .await
            .map(|grn| args::model(&grn)),
        "updateDraft" => update_draft(args).await,
        "confirm" => confirm_grn(args).await,
        "delete" => delete_grn(args).await,
        "wrongSupplierMessage" => {
            let owner: Option<String> = args.to(1, "owner");

            Ok(value!(grn_service::wrong_supplier_message(
                &args.text(0, "product"),
                owner.as_deref(),
                &args.text(2, "supplier"),
            )))
        }
        "assertSupplierProducts" => {
            let own_only = args.to::<Option<bool>>(2, "ownOnly").unwrap_or_default();

            grn_service::assert_supplier_products(args.to(0, "supplierId"), &list(args.get(1, "lines")), own_only)
                .await
                .map(|()| Value::Null)
        }
        "assertPriceLevels" => grn_service::assert_price_levels(&list(args.get(0, "lines"))).map(|()| Value::Null),
        "assertPricing" => grn_service::assert_pricing(args.get(0, "header"), &list(args.get(1, "lines")))
            .await
            .map(|()| Value::Null),
        _ => return None,
    })
}

async fn update_draft(args: &Args) -> laravel::Result<Value> {
    let grn = args.model::<Grn>(0, "grn").await?;
    let lines = list(args.get(2, "lines"));
    let grn = grn_service::update_draft(&grn, args.get(1, "header"), &lines, args.get(3, "expenses")).await?;

    Ok(args::model(&grn))
}

async fn confirm_grn(args: &Args) -> laravel::Result<Value> {
    let mut grn = args.model::<Grn>(0, "grn").await?;
    grn_service::confirm(&mut grn, args.to(1, "confirmedByUserId")).await?;

    Ok(args::model(&grn))
}

async fn delete_grn(args: &Args) -> laravel::Result<Value> {
    let mut grn = args.model::<Grn>(0, "grn").await?;
    grn_service::delete(&mut grn, args.to(1, "deletedByUserId")).await?;

    Ok(Value::Null)
}

pub async fn discounts(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "calculate" {
        return None;
    }
    let free_goods: Option<String> = args.to(2, "freeGoods");
    let lines = list(args.get(0, "lines"));

    json(grn_discount_calculator::calculate(
        &lines,
        args.get(1, "discounts"),
        free_goods.as_deref(),
        args.get(3, "expenses"),
    ))
}

pub async fn grn_payments(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(match method {
        "detailsFromForm" => {
            let details = grn_payment_service::details_from_form(args.to(0, "supplierId"), args.get(1, "data"));

            details.map(|details| value!(details))
        }
        "formState" => {
            let details = args.get(0, "details");

            Ok(grn_payment_service::form_state((!details.is_null()).then_some(details)))
        }
        "displayDetails" => match args.model::<Grn>(0, "grn").await {
            Ok(grn) => grn_payment_service::display_details(&grn).await.map(Value::from),
            Err(error) => Err(error),
        },
        "allocationsForConfirmation" => allocations(args).await,
        _ => return None,
    })
}

async fn allocations(args: &Args) -> laravel::Result<Value> {
    let grn = args.model::<Grn>(0, "grn").await?;
    let credit = args.to::<Option<i64>>(1, "creditCents").unwrap_or_default();
    let allocations = grn_payment_service::allocations_for_confirmation(&grn, credit).await?;

    Ok(allocations.iter().map(allocation).collect())
}

fn allocation(allocation: &Allocation) -> Value {
    value!({
        "method": allocation.method,
        "method_id": allocation.method_id,
        "amount": allocation.amount(),
        "reference": allocation.reference,
        "cheque_number": allocation.cheque_number,
        "cheque_bank": allocation.cheque_bank,
        "cheque_date": allocation.cheque_date,
    })
}

pub async fn grn_credits(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(match method {
        "available" => grn_prn_credit_service::available(args.to(0, "supplierId"), args.to(1, "branchId"))
            .await
            .map(|credits| credits.iter().map(|credit| args::model(&credit.prn)).collect()),
        "hasLegacyCredit" => {
            grn_prn_credit_service::has_legacy_credit(args.to(0, "supplierId"), args.to(1, "branchId"))
                .await
                .map(Value::from)
        }
        "selectionItems" => match args.model::<ReturnGrn>(0, "prn").await {
            Ok(prn) => grn_prn_credit_service::selection_items(&prn)
                .await
                .map(|items| value!(items)),
            Err(error) => Err(error),
        },
        "previewAmount" => Ok(value!(grn_prn_credit_service::preview_amount(&list(
            args.get(0, "items")
        )))),
        "displayDetails" => match args.model::<Grn>(0, "grn").await {
            Ok(grn) => grn_prn_credit_service::display_details(&grn).await.map(Value::from),
            Err(error) => Err(error),
        },
        "apply" => match args.model::<Grn>(0, "grn").await {
            Ok(grn) => grn_prn_credit_service::apply(&grn)
                .await
                .map(|applied| Value::from(applied.cents)),
            Err(error) => Err(error),
        },
        "release" => match args.model::<Grn>(0, "grn").await {
            Ok(grn) => grn_prn_credit_service::release(&grn).await.map(|()| Value::Null),
            Err(error) => Err(error),
        },
        _ => return None,
    })
}

pub async fn orders(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method == "create" {
        let lines: Vec<_> = list(args.get(1, "lines"))
            .into_iter()
            .map(|line| serde_json::from_value(line).expect("the argument is an order line"))
            .collect();
        let created = purchase_order_service::create(&args.to(0, "header"), &lines).await;

        return json(created.map(|order| args::model(&order)));
    }

    let run = async {
        let mut order = args.model::<PurchaseOrder>(0, "po").await?;

        Ok(Some(match method {
            "confirm" => {
                purchase_order_service::confirm(&mut order, args.to(1, "confirmedByUserId")).await?;
                Value::Null
            }
            "send" => {
                purchase_order_service::send(&mut order).await?;
                Value::Null
            }
            "whatsappMessage" => purchase_order_service::whatsapp_message(&order).await?.into(),
            "whatsappLink" => purchase_order_service::whatsapp_link(&order).await?.into(),
            "cancel" => {
                purchase_order_service::cancel(&mut order, &args.text(1, "reason")).await?;
                Value::Null
            }
            "applyGrnReceipt" => {
                let received = args.get(1, "receivedQtyByProductId").as_object();
                let received: BTreeMap<u64, f64> = received
                    .into_iter()
                    .flatten()
                    .map(|(id, quantity)| (id.parse().expect("a product's id"), mixed::float(quantity)))
                    .collect();
                purchase_order_service::apply_grn_receipt(&mut order, &received).await?;
                Value::Null
            }
            _ => return Ok(None),
        }))
    };

    run.await.transpose().and_then(json)
}

pub async fn returns(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method == "create" {
        let created = return_grn_service::create(args.get(0, "header"), &list(args.get(1, "lines"))).await;

        return json(created.map(|prn| args::model(&prn)));
    }

    let run = async {
        let mut prn = args.model::<ReturnGrn>(0, "returnGrn").await?;

        Ok(Some(match method {
            "confirm" => {
                return_grn_service::confirm(&mut prn, args.to(1, "confirmedByUserId")).await?;
                args::model(&prn)
            }
            "delete" => {
                return_grn_service::delete(&mut prn, args.to(1, "deletedByUserId")).await?;
                Value::Null
            }
            _ => return Ok(None),
        }))
    };

    run.await.transpose().and_then(json)
}

pub async fn supplier_payments(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let run = async {
        Ok(Some(match method {
            "save" => {
                // PHP takes `new SupplierPayment` for a payment that isn't stored yet.
                let is_new = args.get(0, "payment").get("$new").is_some();
                let payment = if is_new {
                    None
                } else {
                    Some(args.model::<SupplierPayment>(0, "payment").await?)
                };
                let data = args.get(1, "data");

                args::model(&supplier_payment_service::save(payment.as_ref(), data, &Uploads::default()).await?)
            }
            "createFromGrn" => {
                let grn = args.model::<Grn>(0, "grn").await?;

                args::model(&supplier_payment_service::create_from_grn(&grn, args.get(1, "data")).await?)
            }
            "delete" => {
                let payment = args.model::<SupplierPayment>(0, "payment").await?;
                supplier_payment_service::delete(&payment).await?;
                Value::Null
            }
            _ => return Ok(None),
        }))
    };

    run.await.transpose().and_then(json)
}

pub async fn supplier_invoices(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "record" {
        return None;
    }
    let run = async {
        let supplier = args.model::<Supplier>(0, "supplier").await?;
        let invoice = supplier_invoice_service::record(&supplier, args.get(1, "data")).await?;

        Ok(args::model(&invoice))
    };

    json(run.await)
}
