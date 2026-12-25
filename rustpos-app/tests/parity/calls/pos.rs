//! Selling at the till: checkouts, shifts and who sees the drawer's cash.

use app::services::pos::checkout::{self, CheckoutContext};
use app::services::pos::queued_sales::{self, Received, auto_resolver, resolver};
use app::services::pos::{ResolutionOverrides, authorize_discounts, sale_response, terminal_changes};
use app::services::pos_session_service::{self as sessions, Count, SyncSummary};
use app::services::{till_cash, till_history_service};
use std::collections::BTreeMap;

use app::models::User;
use app::models::sales::{Invoice, PosSession, QueuedSale};
use app::support::mixed;
use app::tenancy::Scoped;
use laravel::time::civil::DateTime;
use serde_json::{Value, json};

use super::json;
use super::sales::optional;
use crate::args::{self, Args};

type Answer = Option<laravel::Result<Value>>;

/// `new PosCheckoutContext(..)`, by its named arguments.
async fn context(value: &Value) -> laravel::Result<CheckoutContext> {
    let named = Args::from(value["args"].clone());
    let user: User = named.model(0, "user").await?;
    let session: Option<PosSession> = named.optional_model(2, "session").await?;

    Ok(CheckoutContext {
        amended_from_invoice_id: named.to(3, "amendedFromInvoiceId"),
        uuid: named.to(4, "uuid"),
        offline_reference: named.to(5, "offlineReference"),
        sold_at: named
            .to::<Option<String>>(6, "soldAt")
            .map(|at| at.parse::<DateTime>().expect("`soldAt` is a date and time")),
        expected_net_total: named.optional_float(7, "expectedNetTotal"),
        overrides: Some(named.get(8, "overrides"))
            .filter(|overrides| !overrides.is_null())
            .map(|overrides| resolution(&overrides["args"])),
        expected_balance: named.optional_float(9, "expectedBalance"),
        ..CheckoutContext::new(user, named.to(1, "branchId"), session)
    })
}

/// `new ResolutionOverrides(..)`, by its named arguments.
fn resolution(value: &Value) -> ResolutionOverrides {
    let is_on = |name: &str| value[name] == true;

    ResolutionOverrides {
        allow_any_lot: is_on("allowAnyLot"),
        lot_by_line: by_line(&value["lotByLine"], number),
        serials_by_line: by_line(&value["serialsByLine"], |serials| {
            serials
                .as_array()
                .expect("a list of serials")
                .iter()
                .map(number)
                .collect()
        }),
        honour_receipt_total: is_on("honourReceiptTotal"),
        skip_discount_permissions: is_on("skipDiscountPermissions"),
        detach_from_shift: is_on("detachFromShift"),
        drop_vouchers: is_on("dropVouchers"),
        drop_points: is_on("dropPoints"),
        leave_balance_on_account: is_on("leaveBalanceOnAccount"),
        allow_over_credit_limit: is_on("allowOverCreditLimit"),
        honour_gap_limit: value["honourGapLimit"].as_f64(),
    }
}

/// A PHP array with the cart's places as its keys. One that starts at 0 is a list in JSON.
fn by_line<T>(value: &Value, read: impl Fn(&Value) -> T) -> BTreeMap<usize, T> {
    match value {
        Value::Array(items) => items
            .iter()
            .enumerate()
            .map(|(line, item)| (line, read(item)))
            .collect(),
        Value::Object(items) => items
            .iter()
            .map(|(line, item)| (line.parse().expect("a line's place"), read(item)))
            .collect(),
        _ => BTreeMap::new(),
    }
}

fn number(value: &Value) -> u64 {
    mixed::id(value).expect("a number")
}

pub async fn checkouts(method: &str, args: &Args) -> Answer {
    json(
        async {
            Ok(match method {
                "checkout" => {
                    let ctx = context(args.get(1, "ctx")).await?;

                    args::model(&Box::pin(checkout::checkout(args.get(0, "payload"), &ctx)).await?)
                }
                "authorizeDiscounts" => {
                    let ctx = context(args.get(1, "ctx")).await?;

                    serde_json::to_value(Box::pin(authorize_discounts(args.get(0, "payload"), &ctx)).await?)?
                }
                "existingInvoice" => optional(checkout::existing_invoice(&args.text(0, "uuid")).await?),
                "hasUnlistedLine" => json!(checkout::has_unlisted_line(args.get(0, "payload"))),
                "discountPermissionErrors" => {
                    let ctx = context(args.get(1, "ctx")).await?;

                    json!(checkout::discount_errors_for(args.get(0, "payload"), &ctx.user).await?)
                }
                "discountErrorsFor" => {
                    let user: User = args.model(1, "user").await?;

                    json!(checkout::discount_errors_for(args.get(0, "payload"), &user).await?)
                }
                method => panic!("PosCheckoutService has no {method}"),
            })
        }
        .await,
    )
}

pub fn overrides(method: &str, args: &Args) -> Answer {
    // The object's own arguments come first in the scenario, as `resolve_arg` has no way to call a
    // method on a new object.
    match method {
        "honoursGap" => json(Ok(resolution(&args.get(0, "overrides")["args"])
            .honours_gap(args.float(1, "server"), args.float(2, "expected")))),
        _ => None,
    }
}

pub async fn sessions(method: &str, args: &Args) -> Answer {
    let device_till = mixed::id(args.session("pos_till_id"));

    json(
        async {
            Ok(match method {
                "openSessionForTill" => optional(sessions::open_session_for_till(args.to(0, "tillId")).await?),
                "activeSessionForDevice" => optional(sessions::active_session_for_device(device_till).await?),
                "connectedTillForDevice" => optional(sessions::connected_till_for_device(device_till).await?),
                "deviceTillStatus" => {
                    serde_json::to_value(sessions::device_till_status(device_till, args.to(0, "branchId")).await?)?
                }
                "requireDeviceSession" => {
                    args::model(&sessions::require_device_session(device_till, args.to(0, "branchId")).await?)
                }
                "lockCashierOpen" => args::model(&sessions::lock_cashier_open(args.to(0, "sessionId")).await?),
                "open" => {
                    let (note, reason): (Option<String>, Option<String>) = (args.to(3, "note"), args.to(4, "reason"));
                    let session = sessions::open(
                        args.to(0, "branchId"),
                        args.to(1, "tillId"),
                        args.float(2, "openingBalance"),
                        note.as_deref(),
                        reason.as_deref(),
                    )
                    .await?;

                    args::model(&session)
                }
                "previousClosingBalance" => json!(sessions::previous_closing_balance(args.to(0, "tillId")).await?),
                "suggestedOpeningBalance" => json!(sessions::suggested_opening_balance(args.to(0, "tillId")).await?),
                "steadyOpeningBalance" => json!(sessions::steady_opening_balance(&args.model(0, "session").await?)),
                "previousClosedSession" => optional(sessions::previous_closed_session(args.to(0, "tillId")).await?),
                "close" | "closeCashier" => {
                    let mut session: PosSession = args.model(0, "session").await?;
                    let (note, reason): (Option<String>, Option<String>) = (args.to(2, "note"), args.to(3, "reason"));
                    let count = Count {
                        closing_balance: args.optional_float(1, "closingBalance"),
                        note: note.as_deref(),
                        reason: reason.as_deref(),
                    };
                    if method == "close" {
                        sessions::close(&mut session, count).await?;
                    } else {
                        Box::pin(sessions::close_cashier(&mut session, count)).await?;
                    }

                    args::model(&session)
                }
                "reconciliation" => {
                    let session: PosSession = args.model(0, "session").await?;

                    serde_json::to_value(sessions::reconciliation(&session, None).await?)?
                }
                "voucherSummary" => {
                    serde_json::to_value(sessions::voucher_summary(&args.model(0, "session").await?).await?)?
                }
                "syncSummary" => serde_json::to_value(sessions::sync_summary(&args.model(0, "session").await?).await?)?,
                method => panic!("PosSessionService has no {method}"),
            })
        }
        .await,
    )
}

pub async fn till_history(method: &str, args: &Args) -> Answer {
    json(
        async {
            Ok(match method {
                "detail" => {
                    serde_json::to_value(till_history_service::detail(&args.model(0, "session").await?).await?)?
                }
                "salesSummary" => {
                    serde_json::to_value(till_history_service::sales_summary(&args.model(0, "session").await?).await?)?
                }
                "activity" => {
                    serde_json::to_value(till_history_service::activity(&args.model(0, "session").await?).await?)?
                }
                "duration" => json!(till_history_service::duration(&args.model(0, "session").await?)),
                "report" => {
                    let mut shifts = Vec::new();
                    for shift in args.get(0, "sessions").as_array().into_iter().flatten() {
                        let id = mixed::id(&shift["key"]).expect("a shift");
                        shifts.push(PosSession::unscoped().find_or_fail(id).await?);
                    }
                    let report = till_history_service::report(shifts).await?;
                    let mut rows = Vec::new();
                    for (session, detail) in &report.sessions {
                        rows.push(json!({ "session": args::model(session), "detail": detail }));
                    }

                    json!({ "sessions": rows, "totals": report.totals })
                }
                method => panic!("TillHistoryService has no {method}"),
            })
        }
        .await,
    )
}

pub async fn till_cash(method: &str, args: &Args) -> Answer {
    json(
        async {
            let is_revealed = args.to::<Option<bool>>(2, "revealed").unwrap_or_default();
            let none: Option<SyncSummary> = None;

            Ok(match method {
                "visibleTo" => json!(till_cash::visible_to(args.optional_model(0, "user").await?.as_ref()).await?),
                "behindPassword" => {
                    json!(till_cash::behind_password(args.optional_model(0, "user").await?.as_ref()).await?)
                }
                "expectedFor" => {
                    let session: PosSession = args.model(0, "session").await?;
                    let user: Option<User> = args.optional_model(1, "user").await?;

                    json!(till_cash::expected_for(&session, user.as_ref()).await?)
                }
                "reconciliationFor" => {
                    let session: PosSession = args.model(0, "session").await?;

                    serde_json::to_value(till_cash::reconciliation_for(&session, none, is_revealed).await?)?
                }
                "cashierReconciliationFor" => {
                    let session: PosSession = args.model(0, "session").await?;

                    serde_json::to_value(till_cash::cashier_reconciliation_for(&session, none, is_revealed).await?)?
                }
                method => panic!("TillCash has no {method}"),
            })
        }
        .await,
    )
}

pub async fn sale_response(method: &str, args: &Args) -> Answer {
    json(
        async {
            Ok(match method {
                "for" => {
                    let invoice: Invoice = args.model(0, "invoice").await?;
                    let session: Option<PosSession> = args.optional_model(1, "session").await?;

                    serde_json::to_value(Box::pin(sale_response::of(&invoice, session.as_ref())).await?)?
                }
                "receiptHtml" => {
                    json!(sale_response::receipt_html(args.to(0, "invoiceId"), &args.text(1, "paper")).await?)
                }
                "loyaltySummary" => {
                    serde_json::to_value(sale_response::loyalty_summary(&args.model(0, "invoice").await?).await?)?
                }
                method => panic!("PosSaleResponse has no {method}"),
            })
        }
        .await,
    )
}

pub async fn terminal_changes(method: &str, args: &Args) -> Answer {
    let branch = || args.to(0, "branchId");

    json(
        async {
            Ok(match method {
                "cursor" => json!(terminal_changes::cursor()),
                "usableCursor" => json!(terminal_changes::usable_cursor(args.get(0, "cursor"))),
                "products" => {
                    let cursor = args.text(1, "cursor");

                    serde_json::to_value(terminal_changes::products(branch(), &cursor, args.get(2, "have")).await?)?
                }
                "customers" => {
                    let cursor = args.text(0, "cursor");

                    serde_json::to_value(terminal_changes::customers(&cursor, args.get(1, "have")).await?)?
                }
                "catalogSignature" => json!(terminal_changes::catalog_signature(branch()).await?),
                "pageSignature" => json!(terminal_changes::page_signature(branch()).await?),
                "heldSignature" => json!(terminal_changes::held_signature(branch()).await?),
                method => panic!("TerminalChanges has no {method}"),
            })
        }
        .await,
    )
}

pub async fn queue(method: &str, args: &Args) -> Answer {
    json(
        async {
            Ok(match method {
                "receive" => {
                    let data = args.get(0, "data");
                    let optional_text = |field: &str| data[field].as_str().map(str::to_owned);
                    let given = |field: &str| Some(data[field].clone()).filter(|value| !value.is_null());
                    let received = Received {
                        uuid: mixed::text(&data["uuid"]),
                        reference: optional_text("reference"),
                        branch_id: number(&data["branch_id"]),
                        till_id: mixed::id(&data["till_id"]),
                        pos_session_id: mixed::id(&data["pos_session_id"]),
                        sold_at: mixed::text(&data["sold_at"])
                            .parse()
                            .expect("`sold_at` is a date and time"),
                        payload: data["payload"].clone(),
                        snapshot: given("snapshot"),
                        expected_total: given("expected_total").as_ref().map(mixed::float),
                    };
                    let submitter: User = args.model(1, "submitter").await?;

                    args::model(&queued_sales::receive(received, &submitter).await?)
                }
                "process" => {
                    let mut sale: QueuedSale = args.model(0, "sale").await?;
                    Box::pin(queued_sales::process(&mut sale)).await?;

                    args::model(&sale)
                }
                "requeue" => {
                    let mut sale: QueuedSale = args.model(0, "sale").await?;
                    Box::pin(queued_sales::requeue(&mut sale)).await?;

                    args::model(&sale)
                }
                "releaseStale" => json!(Box::pin(queued_sales::release_stale(args.to(0, "sessionId"))).await?),
                method => panic!("QueuedSaleProcessor has no {method}"),
            })
        }
        .await,
    )
}

pub async fn diagnoser(args: &Args) -> Answer {
    json(
        async {
            let sale: QueuedSale = args.model(0, "sale").await?;

            let diagnosis = queued_sales::diagnoser::diagnose(&sale).await?;
            let mut answer = serde_json::to_value(&diagnosis)?;
            // PHP writes an array whose keys run from 0 as a list.
            if diagnosis.shortfalls.keys().copied().eq(0..diagnosis.shortfalls.len()) {
                answer["shortfalls"] = json!(diagnosis.shortfalls.values().collect::<Vec<_>>());
            }

            Ok(answer)
        }
        .await,
    )
}

pub async fn resolver(method: &str, args: &Args) -> Answer {
    json(
        async {
            let mut sale: QueuedSale = args.model(0, "sale").await?;

            Ok(match method {
                "retry" => {
                    let manager: User = args.model(1, "manager").await?;
                    Box::pin(resolver::retry(&mut sale, &manager)).await?;

                    args::model(&sale)
                }
                "resolve" => {
                    let manager: User = args.model(1, "manager").await?;
                    let choices = args.get(2, "choices");

                    args::model(&Box::pin(resolver::resolve(&mut sale, &manager, choices)).await?)
                }
                "resolveAutomatically" => {
                    let choices = args.get(1, "choices");

                    args::model(&Box::pin(resolver::resolve_automatically(&mut sale, choices)).await?)
                }
                "void" => {
                    let manager: User = args.model(1, "manager").await?;
                    resolver::void(&mut sale, &manager, &args.text(2, "reason")).await?;

                    args::model(&sale)
                }
                method => panic!("QueuedSaleResolver has no {method}"),
            })
        }
        .await,
    )
}

pub async fn auto_resolver(method: &str, args: &Args) -> Answer {
    json(
        async {
            Ok(match method {
                "settleSession" => {
                    json!(Box::pin(auto_resolver::settle_session(args.to(0, "sessionId"))).await?)
                }
                "attempt" => {
                    let mut sale: QueuedSale = args.model(0, "sale").await?;

                    json!(Box::pin(auto_resolver::attempt(&mut sale)).await)
                }
                method => panic!("QueuedSaleAutoResolver has no {method}"),
            })
        }
        .await,
    )
}

pub async fn alert(args: &Args) -> Answer {
    json(
        async {
            queued_sales::alert::raise(&args.model(0, "sale").await?).await;

            Ok(Value::Null)
        }
        .await,
    )
}
