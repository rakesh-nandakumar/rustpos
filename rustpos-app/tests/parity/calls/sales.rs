//! Invoices, payments, orders, quotations, held sales, and the cash of a till's shift.

use std::collections::BTreeMap;

use app::models::User;
use app::models::returns::ReturnDoc;
use app::models::sales::{
    HeldSale, Invoice, PosSession, Quotation, SalesOrder, SalesOrderPayment, Transaction, TransactionClaim,
};
use app::models::settings::ApprovalPassword;
use app::services::documents::legacy_invoice_totals;
use app::services::held_sale_service;
use app::services::invoice_service::{self, SaleLine};
use app::services::pos::DiscountLimitCheck;
use app::services::sale_catalogue::{self, Document};
use app::services::{
    cash_movement_service, draft_key, payment_service, quotation_service, sales_order_catalog, sales_order_service,
};
use app::support::{exceptions, mixed};
use app::tenancy::Scoped;
use serde_json::{Value, json as value};

use super::json;
use super::negative_stock_lots::unsaved;
use crate::args::{self, Args};

type Answer = Option<laravel::Result<Value>>;

/// The items of a PHP array, whatever its keys are.
fn list(value: &Value) -> Vec<Value> {
    match value {
        Value::Array(items) => items.clone(),
        Value::Object(items) => items.values().cloned().collect(),
        _ => Vec::new(),
    }
}

pub fn optional<M: Scoped>(model: Option<M>) -> Value {
    model.as_ref().map_or(Value::Null, args::model)
}

fn nothing((): ()) -> Value {
    Value::Null
}

fn text(args: &Args, index: usize, name: &str) -> Option<String> {
    args.to(index, name)
}

fn flag(args: &Args, index: usize, name: &str) -> bool {
    args.to::<Option<bool>>(index, name).unwrap_or_default()
}

fn device_till(args: &Args) -> Option<u64> {
    mixed::id(args.session("pos_till_id"))
}

async fn find<M: Scoped<Key = u64>>(model: &Value) -> laravel::Result<M> {
    let key = model["key"].as_u64().expect("a model has a number for a key");

    M::unscoped().filter(M::META.key.eq(key)).first_or_fail().await
}

pub async fn cash_movements(method: &str, args: &Args) -> Answer {
    use cash_movement_service as service;

    let session = async |index| args.model::<PosSession>(index, "session").await;
    let done = async {
        Ok(match method {
            "withdraw" => {
                let note = text(args, 3, "note");
                let (amount, reason) = (args.float(1, "amount"), args.to(2, "reasonId"));

                args::model(&service::withdraw(&session(0).await?, amount, reason, note.as_deref()).await?)
            }
            "cashIn" => {
                let note = text(args, 2, "note");
                let (amount, reason) = (args.float(1, "amount"), args.to(3, "reasonId"));

                args::model(&service::cash_in(&session(0).await?, amount, note.as_deref(), reason).await?)
            }
            "recordSaleCash" => {
                let invoice: Invoice = args.model(0, "invoice").await?;

                nothing(service::record_sale_cash(&invoice, args.float(1, "cashAmount")).await?)
            }
            "removeReversedInvoiceCash" => {
                nothing(service::remove_reversed_invoice_cash(&args.model(0, "invoice").await?).await?)
            }
            "recordOrderCash" => {
                let order: SalesOrder = args.model(0, "order").await?;
                let note = text(args, 3, "note");
                let amount = args.float(2, "cashAmount");

                args::model(&service::record_order_cash(&order, &session(1).await?, amount, note.as_deref()).await?)
            }
            "recordOrderCashReversal" => {
                let order: SalesOrder = args.model(0, "order").await?;
                let amount = args.float(2, "cashAmount");

                args::model(&service::record_order_cash_reversal(&order, &session(1).await?, amount).await?)
            }
            "recordRefundCash" => {
                let return_doc: ReturnDoc = args.model(0, "return").await?;
                let amount = args.float(2, "cashAmount");

                nothing(service::record_refund_cash(&return_doc, &session(1).await?, amount).await?)
            }
            "expectedBalance" => service::expected_balance(&session(0).await?).await?.into(),
            // The archived-invoice mode is left out of the Rust app on purpose.
            "taCash" | "normalOpeningBalance" | "normalClosingBalance" | "normalExpectedBalance" => {
                return exceptions::not_ported("CashMovementService: the cash of archived invoices");
            }
            method => panic!("CashMovementService has no {method}"),
        })
    };

    json(Box::pin(done).await)
}

pub async fn payments(method: &str, args: &Args) -> Answer {
    use payment_service as service;

    let done = async {
        Ok(match method {
            "createStandalone" => args::model(&service::create_standalone(args.get(0, "data")).await?),
            "createAllocatedTransaction" => {
                let allocations = list(args.get(1, "allocations"));

                args::model(&service::create_allocated_transaction(args.get(0, "data"), &allocations).await?)
            }
            "settleInvoice" => {
                let mut invoice: Invoice = args.model(0, "invoice").await?;
                let settled = service::settle_invoice(&mut invoice, &list(args.get(1, "splits"))).await?;

                value!({
                    "transactions": args::models(&settled.transactions),
                    "claims": args::models(&settled.claims),
                    "shortfall": settled.shortfall,
                })
            }
            "recordLegacyOpeningSettlement" => {
                let mut invoice: Invoice = args.model(0, "invoice").await?;

                args::model(&service::record_legacy_opening_settlement(&mut invoice, args.float(1, "amount")).await?)
            }
            "approveTransaction" | "rejectTransaction" | "revertTransactionToPending" => {
                let mut transaction: Transaction = args.model(0, "transaction").await?;
                match method {
                    "approveTransaction" => service::approve_transaction(&mut transaction).await?,
                    "rejectTransaction" => {
                        let reason = text(args, 1, "reason");
                        service::reject_transaction(&mut transaction, reason.as_deref()).await?;
                    }
                    _ => service::revert_transaction_to_pending(&mut transaction).await?,
                }

                args::model(&transaction)
            }
            "cardMachineTaStatus" => return exceptions::not_ported("PaymentService@cardMachineTaStatus"),
            "voidInvoicePayment" => {
                let mut invoice: Invoice = args.model(0, "invoice").await?;
                let claim: TransactionClaim = args.model(1, "claim").await?;
                service::void_invoice_payment(&mut invoice, &claim).await?;

                args::model(&invoice)
            }
            "replaceInvoicePayments" => {
                let mut invoice: Invoice = args.model(0, "invoice").await?;
                service::replace_invoice_payments(&mut invoice, &list(args.get(1, "splits"))).await?;

                args::model(&invoice)
            }
            "recomputeInvoicePayment" => {
                nothing(service::recompute_invoice_payment(&mut args.model(0, "invoice").await?).await?)
            }
            method => panic!("PaymentService has no {method}"),
        })
    };

    json(Box::pin(done).await)
}

/// The check that a scenario builds with `$new`, and its PHP constructor's arguments.
async fn limit_check(made_with: &Value) -> laravel::Result<DiscountLimitCheck> {
    let cashier: User = find(&made_with[2]).await?;

    Ok(DiscountLimitCheck::new(
        cashier,
        made_with[3].as_u64().expect("a branch"),
        made_with[4].as_str().map(str::to_owned),
        made_with[5].as_u64(),
    ))
}

fn sale_lines(value: &Value) -> Vec<SaleLine> {
    list(value).iter().map(SaleLine::new).collect()
}

fn quoted_prices(value: &Value) -> Option<BTreeMap<usize, f64>> {
    let prices = match value {
        Value::Array(prices) => prices
            .iter()
            .enumerate()
            .map(|(index, price)| (index, mixed::float(price)))
            .collect(),
        Value::Object(prices) => prices
            .iter()
            .map(|(index, price)| (index.parse().expect("a line's place"), mixed::float(price)))
            .collect(),
        _ => return None,
    };

    Some(prices)
}

pub async fn invoices(method: &str, args: &Args) -> Answer {
    use invoice_service as service;

    let done = async {
        Ok(match method {
            "create" | "createForQuotation" => {
                let header = args.get(0, "header");
                let mut check = match &header["discount_check"] {
                    Value::Null => None,
                    check => Some(limit_check(&check["args"]).await?),
                };
                let header = serde_json::from_value(header.clone())?;
                let lines = list(args.get(1, "lines"));
                let invoice = if method == "create" {
                    let splits = list(args.get(2, "splits"));

                    Box::pin(service::create(&header, &lines, &splits, check.as_mut())).await?
                } else {
                    let prices = quoted_prices(args.get(2, "quotedPrices")).unwrap_or_default();
                    let splits = list(args.get(3, "splits"));

                    Box::pin(service::create_for_quotation(
                        &header,
                        &lines,
                        &prices,
                        &splits,
                        check.as_mut(),
                    ))
                    .await?
                };

                args::model(&invoice)
            }
            "quoteLines" => {
                let prices = quoted_prices(args.get(3, "quotedPrices"));
                let quoted = service::quote_lines(
                    &sale_lines(args.get(0, "lines")),
                    args.to(1, "branchId"),
                    flag(args, 2, "allowLotOverride"),
                    prices.as_ref(),
                )
                .await?;

                let line = |line: &SaleLine| {
                    let mut data = line.data().clone();
                    if let Some(lot) = &line.unopened_lot {
                        data.insert("_unopened_lot".into(), unsaved(lot));
                    }

                    data
                };

                value!({
                    "lines": quoted.lines.iter().map(line).collect::<Vec<_>>(),
                    "totals": quoted.totals,
                })
            }
            "createLegacy" => {
                let lines = list(args.get(1, "lines"));
                let settled = args.float(2, "settledAmount");

                args::model(&service::create_legacy(args.get(0, "header"), &lines, settled).await?)
            }
            "resyncFromSalesOrder" => {
                let mut invoice: Invoice = args.model(0, "invoice").await?;
                service::resync_from_sales_order(&mut invoice, &args.model(1, "order").await?).await?;

                args::model(&invoice)
            }
            "delete" => nothing(service::delete(&mut args.model(0, "invoice").await?).await?),
            method => panic!("InvoiceService has no {method}"),
        })
    };

    json(Box::pin(done).await)
}

pub async fn built_limit_check(made_with: &Value, method: &str, with: &Value) -> laravel::Result<Value> {
    let mut check = limit_check(made_with).await?;
    let lines = sale_lines(&with["lines"]);
    let totals = || -> laravel::Result<Vec<_>> {
        let totals = list(&with["totals"]);
        let number = |total: &Value, key: &str| mixed::float(&total[key]);

        Ok(totals
            .iter()
            .map(|total| invoice_service::LineTotals {
                line_total: number(total, "line_total"),
                gross_total: number(total, "gross_total"),
                discount_amount: number(total, "discount_amount"),
                deal_discount_amount: number(total, "deal_discount_amount"),
                vat_amount: number(total, "vat_amount"),
            })
            .collect())
    };
    let bill_discount = mixed::float(&with["billDiscount"]);

    match method {
        "snapshot" => check.snapshot(&lines).await.map(nothing),
        "evaluate" => Ok(serde_json::to_value(
            check.evaluate(&lines, &totals()?, bill_discount).await?,
        )?),
        "assertAllowed" => check
            .assert_allowed(&lines, &totals()?, bill_discount)
            .await
            .map(nothing),
        method => panic!("DiscountLimitCheck has no {method}"),
    }
}

pub async fn legacy_totals(method: &str, args: &Args) -> Answer {
    if method != "calculate" {
        return None;
    }
    let totals = legacy_invoice_totals::calculate(
        &list(args.get(0, "lines")),
        &list(args.get(1, "billDiscounts")),
        args.float(2, "lumpTotal"),
    );

    json(Ok(totals))
}

pub async fn orders(method: &str, args: &Args) -> Answer {
    use sales_order_service as service;

    let done = async {
        if method == "create" {
            let (lines, payments) = (list(args.get(1, "lines")), list(args.get(2, "payments")));
            let order = service::create(args.get(0, "header"), &lines, &payments, device_till(args)).await?;

            return Ok(args::model(&order));
        }

        let mut order: SalesOrder = args.model(0, "order").await?;
        match method {
            "update" => {
                let (lines, payments) = (list(args.get(2, "lines")), list(args.get(3, "payments")));
                service::update(&mut order, args.get(1, "header"), &lines, &payments, device_till(args)).await?;
            }
            "recordPayment" => service::record_payment(&mut order, args.get(1, "payment"), device_till(args)).await?,
            "voidPayment" => {
                let mut payment: SalesOrderPayment = args.model(1, "payment").await?;
                service::void_payment(&mut order, &mut payment, device_till(args)).await?;
            }
            "recalculate" => {
                service::recalculate(&mut order).await?;

                return Ok(Value::Null);
            }
            "updateStatus" => service::update_status(&mut order, &args.text(1, "statusCode")).await?,
            "whatsappMessage" => return Ok(service::whatsapp_message(&order).await?.into()),
            "whatsappLink" => return Ok(service::whatsapp_link(&order).await?.into()),
            "cancel" => service::cancel(&mut order, text(args, 1, "reason").as_deref()).await?,
            "convertToInvoice" => return Ok(args::model(&service::convert_to_invoice(&mut order).await?)),
            method => panic!("SalesOrderService has no {method}"),
        }

        Ok(args::model(&order))
    };

    json(Box::pin(done).await)
}

pub async fn quotations(method: &str, args: &Args) -> Answer {
    use quotation_service as service;

    if ["accessibleBranch", "catalogue", "productDetails", "scan"].contains(&method) {
        return catalogue(Document::Quotation, method, args).await;
    }
    let done = async {
        Ok(match method {
            "authorize" => nothing(service::authorize(&args.text(0, "action")).await?),
            "unlistedEnabled" => service::unlisted_enabled().await?.into(),
            "latestPrice" => service::latest_price(args.to(0, "productId"), args.to(1, "branchId"))
                .await?
                .into(),
            "save" => args::model(&service::save(args.get(0, "data"), args.to(1, "id")).await?),
            "confirm" => {
                args::model(&service::confirm(args.to(0, "id"), args.to(1, "confirmed"), args.to(2, "revision")).await?)
            }
            "sendToPos" => {
                let cost_confirmed = flag(args, 2, "costConfirmed");

                args::model(&service::send_to_pos(args.to(0, "id"), args.to(1, "revision"), cost_confirmed).await?)
            }
            "forTill" => {
                args::model(&service::for_till(args.to(0, "id"), args.to(1, "branchId"), flag(args, 2, "lock")).await?)
            }
            "markInvoiced" => {
                let mut quotation: Quotation = args.model(0, "quote").await?;

                nothing(service::mark_invoiced(&mut quotation, &args.model(1, "invoice").await?).await?)
            }
            "forHeldSale" => optional(service::for_held_sale(&args.model(0, "heldSale").await?).await?),
            "assertNotExpired" => nothing(service::assert_not_expired(&args.model(0, "quote").await?)?),
            "assertRevision" => nothing(service::assert_revision(
                &args.model(0, "quote").await?,
                args.to(1, "revision"),
            )?),
            "costWarnings" => service::cost_warnings(&args.model(0, "quote").await?).await?.into(),
            method => panic!("QuotationService has no {method}"),
        })
    };

    json(Box::pin(done).await)
}

pub async fn catalogue(document: Document, method: &str, args: &Args) -> Answer {
    let done = async {
        Ok(match method {
            "accessibleBranch" => args::model(&sale_catalogue::accessible_branch(args.to(0, "branchId")).await?),
            "catalogue" => serde_json::to_value(sale_catalogue::catalogue(document).await?)?,
            "productDetails" => {
                let ids: Vec<u64> = list(args.get(0, "ids")).iter().filter_map(mixed::id).collect();

                serde_json::to_value(sale_catalogue::product_details(document, &ids, args.to(1, "branchId")).await?)?
            }
            "scan" => sale_catalogue::scan(document, &args.text(0, "code")).await?,
            "unitLabels" => serde_json::to_value(sale_catalogue::unit_labels().await?)?,
            method => panic!("ReadsSaleCatalogue has no {method}"),
        })
    };

    json(done.await)
}

pub async fn held_sales(method: &str, args: &Args) -> Answer {
    use held_sale_service as service;

    let done = async {
        Ok(match method {
            "hold" => {
                let mut header = args.get(0, "header").clone();
                // PHP casts it: `(float) ($header['discount_value'] ?? 0)`.
                header["discount_value"] = mixed::float(&header["discount_value"]).into();
                let header = serde_json::from_value(header)?;

                args::model(&service::hold(&header, &list(args.get(1, "lines"))).await?)
            }
            "resume" => {
                let mut held: HeldSale = args.model(0, "heldSale").await?;

                service::resume(&mut held, args.to(1, "invoiceId")).await?
            }
            "discard" => {
                let mut held: HeldSale = args.model(0, "heldSale").await?;
                let approver: Option<ApprovalPassword> = args.optional_model(1, "approver").await?;

                nothing(service::discard(&mut held, approver.as_ref()).await?)
            }
            method => panic!("HeldSaleService has no {method}"),
        })
    };

    json(done.await)
}

pub async fn order_catalogue(method: &str, args: &Args) -> Answer {
    json(match method {
        "forBranch" => sales_order_catalog::for_branch(args.to(0, "branchId"))
            .await
            .map(|cards| value!(cards)),
        "findByBarcode" => sales_order_catalog::find_by_barcode(args.to(0, "branchId"), &args.text(1, "code"))
            .await
            .map(|card| value!(card)),
        _ => return None,
    })
}

pub async fn terminal_catalogue(method: &str, args: &Args) -> Answer {
    if method != "forBranch" {
        return None;
    }

    json(sales_order_catalog::terminal(args.to(0, "branchId")).await)
}

pub fn draft_keys(method: &str, args: &Args) -> Answer {
    json(Ok(match method {
        "for" => draft_key::name(&args.text(0, "surface"), args.to(1, "branchId")),
        "outbox" => draft_key::outbox(),
        _ => return None,
    }))
}
