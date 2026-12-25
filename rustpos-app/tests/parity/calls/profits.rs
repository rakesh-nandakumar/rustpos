//! Expenses and other income, the profit reports, repairs and how a return may be refunded.

use app::models::finance::{Expense, ExpenseCategory, OtherIncome, OtherIncomeCategory};
use app::models::returns::RefundMethod;
use app::services::central::business_pulse_service;
use app::services::gross_profit_service::{self, Filters, GrossProfitReport};
use app::services::profit_category_service::{self, ProfitCategory};
use app::services::profit_entry_service::{self, ProfitEntry};
use app::services::repair_service::{self, InvoiceSearch};
use app::services::reports::profit_presentation;
use app::services::returns::{invoice_search_range, refund_options};
use app::services::supplier_payment_service::Upload;
use app::services::{net_profit_service, recurring_expense_service};
use laravel::time::civil::Date;
use serde_json::{Map, Value, json as value};

use super::json;
use crate::args::{self, Args};

const EXPENSE_CATEGORY: &str = "App\\Models\\Finance\\ExpenseCategory";
const EXPENSE: &str = "App\\Models\\Finance\\Expense";

/// The model that an argument names, or the class of a new one.
fn is_of(args: &Args, class: &str) -> bool {
    let value = args.get(0, "entry");
    let value = if value.is_null() {
        args.get(0, "category")
    } else {
        value
    };

    value["$model"] == class || value["$new"] == class
}

pub async fn categories(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(if is_of(args, EXPENSE_CATEGORY) {
        category::<ExpenseCategory>(method, args).await
    } else {
        category::<OtherIncomeCategory>(method, args).await
    })
}

async fn category<C: ProfitCategory>(method: &str, args: &Args) -> laravel::Result<Value> {
    let is_new = args.get(0, "category").get("$new").is_some();
    match method {
        "save" => {
            let category = if is_new {
                None
            } else {
                Some(args.model::<C>(0, "category").await?)
            };
            let saved = profit_category_service::save(category.as_ref(), args.get(1, "data")).await?;

            Ok(args::model(&saved))
        }
        "delete" => {
            profit_category_service::delete(&args.model::<C>(0, "category").await?).await?;

            Ok(Value::Null)
        }
        _ => Err(laravel::Error::msg(format!("{method} has no adapter"))),
    }
}

pub async fn entries(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    json(if is_of(args, EXPENSE) {
        entry::<Expense>(method, args).await
    } else {
        entry::<OtherIncome>(method, args).await
    })
}

async fn entry<E: ProfitEntry>(method: &str, args: &Args) -> laravel::Result<Value> {
    let is_new = args.get(0, "entry").get("$new").is_some();
    match method {
        "save" => {
            let entry = if is_new {
                None
            } else {
                Some(args.model::<E>(0, "entry").await?)
            };
            let data = args.get(1, "data");
            let upload = upload_of(&data["attachment_upload"]);
            let saved = profit_entry_service::save(entry.as_ref(), data, upload.as_ref()).await?;

            Ok(args::model(&saved))
        }
        "delete" => {
            profit_entry_service::delete(&mut args.model::<E>(0, "entry").await?).await?;

            Ok(Value::Null)
        }
        _ => Err(laravel::Error::msg(format!("{method} has no adapter"))),
    }
}

/// `UploadedFile::fake()->createWithContent($name, $content)`: a file for a later step's form.
pub fn fake_file(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    (method == "createWithContent")
        .then(|| Ok(value!({ "file": { "name": args.text(0, "name"), "content": args.text(1, "content") } })))
}

fn upload_of(value: &Value) -> Option<Upload> {
    let value = value.as_array().and_then(|files| files.first()).unwrap_or(value);
    let file = value.get("file")?;
    let mime = match file["name"].as_str()?.rsplit_once('.')?.1 {
        "pdf" => "application/pdf",
        "png" => "image/png",
        "jpg" => "image/jpeg",
        "webp" => "image/webp",
        _ => "text/plain",
    };

    Some(Upload {
        bytes: file["content"].as_str()?.as_bytes().to_vec(),
        mime: Some(mime.to_owned()),
    })
}

pub async fn recurring(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let done = async {
        let template = args.model::<Expense>(0, "template").await?;

        Ok(match method {
            "firstPendingDate" => {
                let date = recurring_expense_service::first_pending_date(&template).await?;

                value!(format!("{date} 00:00:00"))
            }
            "generate" => {
                let through = args.get(1, "through").as_str().map(|at| at[..10].parse::<Date>());

                value!(recurring_expense_service::generate(&template, through.transpose()?).await?)
            }
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(done.await)
}

pub async fn repairs(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let done = async {
        match method {
            "createFromInvoice" => {
                let search = InvoiceSearch {
                    customer_id: args.to(3, "searchCustomerId"),
                    product_id: args.to(4, "productId"),
                    invoice_from: args.to(5, "invoiceFrom"),
                    invoice_until: args.to(6, "invoiceUntil"),
                };
                let note = args.to::<Option<String>>(2, "note");

                repair_service::create_from_invoice(
                    args.to(0, "invoiceId"),
                    args.to(1, "invoiceItemId"),
                    note.as_deref(),
                    &search,
                )
                .await
            }
            "complete" => repair_service::complete(args.to(0, "repairId")).await,
            _ => Err(laravel::Error::msg(format!("{method} has no adapter"))),
        }
    };

    json(done.await.map(|repair| args::model(&repair)))
}

pub async fn refunds(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let done = async {
        Ok(match method {
            "all" => value!(refund_options::all(args.to(0, "hasCustomer")).await?),
            "selectOptions" => object(refund_options::select_options(args.to(0, "hasCustomer")).await?),
            "creditNoteAllowed" => value!(refund_options::credit_note_allowed(args.to(0, "hasCustomer")).await?),
            "allows" => value!(refund_options::allows(&args.text(0, "code"), args.to(1, "hasCustomer")).await?),
            "refusal" => value!(refund_options::refusal(&args.text(0, "code"), args.to(1, "hasCustomer")).await?),
            "default" => value!(refund_options::default(args.to(0, "hasCustomer")).await?),
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        })
    };

    json(done.await)
}

pub async fn refund_method(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let code = args.text(0, "code");

    json(match method {
        "idOf" => RefundMethod::id_of(&code).await.map(|id| value!(id.unwrap_or(0))),
        "resolveId" => RefundMethod::resolve_id(&code).await.map(|id| value!(id)),
        _ => return None,
    })
}

pub async fn search_range(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let text = |at: laravel::time::civil::DateTime| value!(at.strftime("%Y-%m-%d %H:%M:%S").to_string());

    json(match method {
        "from" => invoice_search_range::from(&args.text(0, "value")).map(text),
        "untilExclusive" => invoice_search_range::until_exclusive(&args.text(0, "value")).map(text),
        "contains" => {
            let limit = |index, name| args.to::<Option<String>>(index, name);
            let sold_at = args.time(0, "soldAt");

            invoice_search_range::contains(sold_at, limit(1, "from").as_deref(), limit(2, "until").as_deref())
                .map(|is_in| value!(is_in))
        }
        _ => return None,
    })
}

/// The arguments of `GrossProfitService@report`, from the given position on.
async fn gross_report(args: &Args, from: usize) -> laravel::Result<GrossProfitReport> {
    let id = |index: usize, name: &str| args.to::<Option<u64>>(from + index, name);
    let filters = Filters {
        branch_id: id(1, "branchId"),
        product_id: id(2, "productId"),
        department_id: id(3, "departmentId"),
        category_id: id(4, "categoryId"),
        sub_category_id: id(5, "subCategoryId"),
    };
    let dates = args.get(from, "dates");
    if args.to::<Option<bool>>(from + 6, "forNetProfit") == Some(true) {
        return gross_profit_service::report_for_net_profit(dates, filters.branch_id).await;
    }

    gross_profit_service::report(dates, filters).await
}

pub async fn gross_profit(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let dates = args.get(0, "dates");

    json(match method {
        "report" => gross_report(args, 0).await,
        "salesAccumulation" => gross_profit_service::sales_accumulation(dates, args.to(1, "branchId")).await,
        "centralReport" => gross_profit_service::central_report(dates, &args.to::<Vec<u64>>(1, "tenantIds")).await,
        _ => return None,
    })
}

pub async fn business_pulse(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let refresh = args.to::<Option<bool>>(if method == "report" { 2 } else { 1 }, "refresh");

    json(
        async {
            Ok(match method {
                "currencies" => serde_json::to_value(business_pulse_service::currencies().await?)?,
                "tenantOptions" => business_pulse_service::tenant_options(&args.text(0, "currency"))
                    .await?
                    .into_iter()
                    .map(|(id, name)| (id.to_string(), Value::from(name)))
                    .collect(),
                "scope" => serde_json::to_value(business_pulse_service::scope(args.get(0, "filters")).await?)?,
                "dashboardReport" => serde_json::to_value(
                    Box::pin(business_pulse_service::dashboard_report(
                        args.get(0, "filters"),
                        refresh.unwrap_or_default(),
                    ))
                    .await?,
                )?,
                "report" => serde_json::to_value(
                    Box::pin(business_pulse_service::report(
                        args.to(0, "days"),
                        &args.text(1, "currency"),
                        refresh.unwrap_or_default(),
                        args.to(3, "tenantId"),
                    ))
                    .await?,
                )?,
                method => panic!("BusinessPulseService has no {method}"),
            })
        }
        .await,
    )
}

pub async fn net_profit(args: &Args) -> Option<laravel::Result<Value>> {
    json(net_profit_service::report(args.get(0, "period"), args.to(1, "branchId")).await)
}

/// `make($report, $net)` takes the report of an earlier step. This runs that report again with the
/// arguments after those two, which PHP ignores.
pub async fn presentation(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let done = async {
        let number = |index, name| args.optional_float(index, name);
        let shown = match method {
            "amount" => {
                let is_deduction = args.to::<Option<bool>>(1, "deduction").unwrap_or(false);

                return Ok(value!(profit_presentation::amount(
                    args.float(0, "value"),
                    is_deduction
                )));
            }
            "ratio" => {
                let multiplier = number(2, "multiplier").unwrap_or(100.0);
                let ratio =
                    profit_presentation::ratio(args.float(0, "numerator"), args.float(1, "denominator"), multiplier);

                return Ok(value!(ratio));
            }
            "measure" => {
                let unit = args.to::<Option<String>>(1, "unit").unwrap_or_else(|| "%".to_owned());

                return Ok(value!(profit_presentation::measure(number(0, "value"), &unit)));
            }
            "make" if args.to::<Option<bool>>(1, "net") == Some(true) => {
                let report = net_profit_service::report(args.get(2, "period"), args.to(3, "branchId")).await?;

                profit_presentation::net(&report)
            }
            "make" => profit_presentation::gross(&gross_report(args, 2).await?)?,
            _ => return Err(laravel::Error::msg(format!("{method} has no adapter"))),
        };
        let mut result = serde_json::to_value(&shown)?;
        result["composition"] = object(shown.composition);
        result["contributions"] = object(shown.contributions);

        Ok(result)
    };

    json(done.await)
}

/// Pairs as PHP's array with keys.
fn object<K: Into<String>, V: Into<Value>>(pairs: Vec<(K, V)>) -> Value {
    pairs
        .into_iter()
        .map(|(key, value)| (key.into(), value.into()))
        .collect::<Map<_, _>>()
        .into()
}
