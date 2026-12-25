//! The documents that print from a page of their own: `App\Http\Controllers\InvoicePrintController`.
//!
//! Also ports `App\Http\Controllers\ReturnPrintController`, `App\Http\Controllers\RepairPrintController`,
//! `App\Http\Controllers\QuotationPrintController`, `App\Http\Controllers\ChequePrintController`,
//! `App\Http\Controllers\GrnPrintController` and `App\Http\Controllers\TillSessionPrintController`.

use std::collections::BTreeMap;

use admin::record::Record;
use admin::resource::allows;
use admin::table::load_relations;
use laravel::prelude::*;
use laravel::view::Html;
use serde_json::{Value, json};

use crate::models::central::TenantSetting;
use crate::models::cheques::{Cheque, ChequeAccount};
use crate::models::inventory::Grn;
use crate::models::returns::{CreditNote, ReturnDoc};
use crate::models::sales::{Invoice, PosSession, Quotation, Repair};
use crate::services::documents::invoice_business::{self, InvoiceBusiness};
use crate::services::documents::invoice_print::{InvoicePrint, PAPERS};
use crate::services::{
    barcode_generator, cheque_leaf, cheque_service, grn_payment_service, grn_prn_credit_service, pos_settings,
    quotation_service, sale_catalogue, till_history_service,
};
use crate::support::cheque::sri_lankan_banks;
use crate::support::{clock, php};
use crate::tenancy::{Scoped, context};

/// The route parameter as PHP's `(int)` reads it. Nothing has the id 0.
pub fn key(request: &Request, name: &str) -> u64 {
    request.route(name).map_or(0, |text| php::int(text).max(0) as u64)
}

/// `$request->route('paper') ?? $default`: one of the sizes, or a 404.
fn paper(request: &Request, sizes: &[&str], default: &str) -> laravel::Result<String> {
    let paper = request.route("paper").unwrap_or(default);
    if !sizes.contains(&paper) {
        laravel::abort!(404);
    }

    Ok(paper.to_owned())
}

/// The query string as PHP's middleware leave it: trimmed texts.
pub fn query(request: &Request) -> BTreeMap<String, String> {
    form_urlencoded::parse(request.uri().query().unwrap_or_default().as_bytes())
        .map(|(name, value)| (name.into_owned(), value.trim().to_owned()))
        .collect()
}

/// `$request->boolean($name, $default)`.
pub fn flag(query: &BTreeMap<String, String>, name: &str, default: bool) -> bool {
    query.get(name).map_or(default, |value| {
        matches!(value.to_ascii_lowercase().as_str(), "1" | "true" | "on" | "yes")
    })
}

/// The workspace's own address of a page.
async fn address(path: &str) -> laravel::Result<String> {
    Ok(context::current().tenant().await?.or_abort(404)?.url(path))
}

fn user_id() -> Option<u64> {
    context::current().user().map(|user| user.id)
}

fn is_own(created_by: Option<u64>) -> bool {
    created_by.is_some() && created_by == user_id()
}

/// A resource's `canView()` with `ownsOrViewAll()`.
async fn may_view(module: &str, created_by: Option<u64>) -> laravel::Result<bool> {
    Ok(
        allows(&format!("{module}.view")).await?
            && (allows(&format!("{module}.view_all")).await? || is_own(created_by)),
    )
}

fn page(view: &str, data: Value) -> laravel::Result<Html> {
    Ok(Html::raw(
        laravel::view::view(view.to_owned(), data).render()?.into_string(),
    ))
}

async fn loaded<M: Scoped + Send + Sync + 'static>(model: M, relations: &[&str]) -> laravel::Result<Value> {
    let mut records = [Record::new(model)];
    load_relations(&mut records, relations).await?;

    Ok(records[0].to_json())
}

async fn business() -> laravel::Result<(InvoiceBusiness, Option<String>)> {
    let tenant = context::current().tenant().await?;
    let business = invoice_business::for_tenant(tenant.as_deref()).await?;

    Ok((business, tenant.map(|tenant| tenant.name.clone())))
}

/// The business with what the views call on it.
fn shown(business: &InvoiceBusiness) -> Value {
    let mut view = json!(business);
    view["display_name"] = json!(business.display_name(None));
    view["contact_lines"] = json!(business.contact_lines());
    view["registration_lines"] = json!(business.registration_lines());
    view
}

pub async fn invoice(request: Request) -> laravel::Result<Html> {
    let invoice = Invoice::scoped()
        .await?
        .find(key(&request, "invoice"))
        .await?
        .or_abort(404)?;
    let paper = paper(&request, &PAPERS, "a4")?;
    let may_print = allows("isms_invoices.print").await? && may_view("isms_invoices", invoice.created_by).await?;
    if !may_print && !(allows("pos.checkout").await? && is_own(invoice.created_by)) {
        laravel::abort!(403);
    }

    let other = if paper == "a4" { "thermal80" } else { "a4" };
    let other = address(&format!("/invoices/{}/print/{other}", invoice.id)).await?;
    let embed = flag(&query(&request), "preview", false);
    let page = InvoicePrint::of(&invoice).await?.page(&paper, &other, embed)?;

    Ok(Html::raw(page))
}

pub async fn returns(request: Request) -> laravel::Result<Html> {
    let paper = paper(&request, &PAPERS, "a4")?;
    let found = ReturnDoc::scoped()
        .await?
        .find(key(&request, "return"))
        .await?
        .or_abort(404)?;
    let own_at_till = allows("isms_returns.create").await? && is_own(found.created_by);
    if !may_view("isms_returns", found.created_by).await? && !own_at_till {
        laravel::abort!(403);
    }
    let context = context::current();
    if !context.can_access_branch(found.branch_id.unwrap_or_default()).await? {
        laravel::abort!(403);
    }

    let id = found.id;
    let data = loaded(
        found,
        &[
            "items.product",
            "items.invoiceItem",
            "items.invoice",
            "items.unit",
            "items.reason",
            "branch",
            "customer",
            "refundMethod",
            "exchangeInvoice",
        ],
    )
    .await?;
    let method = data["refundMethod"]["code"].clone();
    let credit_note = match method.as_str() {
        Some("credit_note") => json!(
            CreditNote::scoped()
                .await?
                .filter(CreditNote::return_id.eq(id))
                .first()
                .await?
        ),
        _ => Value::Null,
    };
    let (business, tenant_name) = business().await?;
    let template = match context.tenant_id() {
        Some(tenant) => TenantSetting::scoped()
            .await?
            .filter(TenantSetting::tenant_id.eq(tenant))
            .first()
            .await?
            .map(|settings| settings.invoice_template),
        None => None,
    };

    let mut view = json!({
        "return": data,
        "paper": paper,
        "method": method,
        "credit_note": credit_note,
        "currency": context.currency_symbol().await?,
        "business_logo": business.logo,
        "business_name": business.display_name(tenant_name.as_deref()),
    });
    // A cash return of a business on invoice template 3 looks like that receipt.
    if paper == "thermal80" && method == "cash" && template.as_deref() == Some("template3") {
        view["business"] = shown(&business);
        return page("filament.returns.print-template3", view);
    }

    page("filament.returns.print", view)
}

pub async fn repair(request: Request) -> laravel::Result<Html> {
    let repair = Repair::scoped()
        .await?
        .find(key(&request, "repair"))
        .await?
        .or_abort(404)?;
    if !may_view("isms_repairs", repair.created_by).await? || !allows("isms_repairs.print").await? {
        laravel::abort!(403);
    }

    let data = loaded(
        repair,
        &["invoice", "invoiceItem", "customer", "branch", "status", "creator"],
    )
    .await?;
    let (business, _) = business().await?;

    page("repairs.print", json!({ "repair": data, "business": shown(&business) }))
}

pub async fn quotation(request: Request) -> laravel::Result<Html> {
    quotation_service::authorize("print").await?;
    quotation_service::authorize("view").await?;
    let quote = Quotation::scoped()
        .await?
        .find(key(&request, "quotation"))
        .await?
        .or_abort(404)?;
    sale_catalogue::accessible_branch(quote.branch_id).await?;
    let paper = paper(&request, &["a5", "thermal80"], "a5")?;

    let barcode = barcode_generator::svg(&quote.quotation_number, 2, 42)?;
    let is_expired = quote.is_expired();
    let mut data = loaded(quote, &["items", "customer", "branch", "creator", "confirmer"]).await?;
    data["is_expired"] = json!(is_expired);
    let (business, tenant_name) = business().await?;

    page(
        "quotations.print.document",
        json!({
            "quote": data,
            "paper": paper,
            "business": shown(&business),
            "business_name": tenant_name,
            "currency": context::current().currency_symbol().await?,
            "barcode": barcode,
        }),
    )
}

pub async fn cheque(request: Request) -> laravel::Result<Response> {
    let cheque = Cheque::scoped()
        .await?
        .find(key(&request, "cheque"))
        .await?
        .or_abort(404)?;
    if !cheque_service::can_print(&cheque).await? {
        laravel::abort!(403);
    }
    let account = ChequeAccount::scoped()
        .await?
        .find(cheque.cheque_account_id)
        .await?
        .or_abort(404)?;

    let sheet = json!({
        "cheque": cheque_leaf::cheque_for_browser(&cheque).await?,
        "outline": false,
    });
    let document = cheque_page(format!("Cheque {}", cheque.cheque_number), &account, sheet).await?;
    cheque_service::mark_printed(&cheque).await?;

    Ok(document)
}

/// Made-up details with the leaf drawn round them, for plain paper.
pub async fn cheque_test(request: Request) -> laravel::Result<Response> {
    if !allows(&format!("{}.edit", ChequeAccount::MODULE)).await? {
        laravel::abort!(403);
    }
    let account = ChequeAccount::scoped()
        .await?
        .find(key(&request, "account"))
        .await?
        .or_abort(404)?;

    let sheet = json!({
        "cheque": {
            "date": clock::today().to_string(),
            "payee": "Sample Payee - not a cheque",
            "amount": "125750.50",
            "account_payee": true,
            "crossed": true,
            "seal": cheque_leaf::seal_text(&account).await?,
            "four_digit_year": !account.century_printed,
        },
        "outline": true,
    });

    cheque_page("Cheque printer test".to_owned(), &account, sheet).await
}

async fn cheque_page(title: String, account: &ChequeAccount, mut sheet: Value) -> laravel::Result<Response> {
    let setup = cheque_leaf::account_for_browser(account).await?;
    sheet["bank"] = json!({
        "name": account.bank_name,
        "code": sri_lankan_banks::code(&account.bank_key),
        "layout": sri_lankan_banks::layout(&account.bank_key),
    });
    sheet["label"] = json!({ "branch": setup["branch_name"], "century": setup["century_printed"] });
    sheet["setup"] = setup;

    Ok(page("cheques.print", json!({ "title": title, "sheet": sheet }))?
        .into_response()
        .with_header("cache-control", "no-store, private"))
}

pub async fn grn(request: Request) -> laravel::Result<Html> {
    let paper = paper(&request, &PAPERS, "a4")?;
    if !allows("isms_grn.access").await? {
        laravel::abort!(403);
    }
    let grn = Grn::scoped().await?.find(key(&request, "grn")).await?.or_abort(404)?;
    if !allows("isms_grn.view").await? {
        laravel::abort!(403);
    }
    let context = context::current();
    if !context.can_access_branch(grn.branch_id.unwrap_or_default()).await? {
        laravel::abort!(403, "You do not have access to this branch.");
    }

    let payments = grn_payment_service::display_details(&grn).await?;
    let prn_credits = grn_prn_credit_service::display_details(&grn).await?;
    let mut records = [Record::new(grn)];
    load_relations(
        &mut records,
        &["items.product", "items.unit", "branch", "supplier", "grnStatus"],
    )
    .await?;
    let mut data = records[0].to_json();
    if let Some(admin::record::Related::Many(items)) = records[0].related("items") {
        for (shown, item) in data["items"].as_array_mut().into_iter().flatten().zip(items) {
            if let Some(item) = item.model::<crate::models::inventory::GrnItem>() {
                shown["paid_quantity"] = json!(item.paid_quantity());
            }
        }
    }
    let (business, tenant_name) = business().await?;

    page(
        "filament.grns.print",
        json!({
            "grn": data,
            "paper": paper,
            "payments": payments,
            "prn_credits": prn_credits,
            "currency": context.currency_symbol().await?,
            "business_logo": business.logo,
            "business_name": business.display_name(tenant_name.as_deref()),
        }),
    )
}

pub async fn till_session(request: Request) -> laravel::Result<Html> {
    let paper = paper(&request, &PAPERS, "a4")?;
    let session = own_session(&request).await?;
    let id = session.id;

    let mut data = till_data(session).await?;
    let other = if paper == "a4" { "thermal80" } else { "a4" };
    data["till_sessions_print_url"] = json!(address(&format!("/till-sessions/{id}/print/{other}")).await?);
    data["till_sessions_pdf_url"] = json!(address(&format!("/till-sessions/{id}/pdf")).await?);
    data["paper"] = json!(paper);
    data["for_pdf"] = json!(false);

    page("pos.print.till-document", data)
}

pub async fn till_session_pdf(request: Request) -> laravel::Result<Response> {
    let session = own_session(&request).await?;
    let (id, opened) = (session.id, session.opened_at.date().to_string());

    let mut data = till_data(session).await?;
    let till = data["session"]["till"]["name"].as_str().unwrap_or("till");
    let filename = format!(
        "till-report-{}-{opened}-{id}.pdf",
        crate::support::ascii::slug(till, '-')
    );
    data["content"] = json!("pos.print.till-session-a4");
    data["document_title"] = json!(format!("Till report #{id}"));
    data["for_pdf"] = json!(true);

    let html = laravel::view::view("pos.print.till-pdf", data).render()?.into_string();
    let pdf = crate::services::pdf::portrait(html).await?;

    Ok(laravel::http::Download::new(filename, pdf)
        .into_response()
        .with_header("content-type", "application/pdf"))
}

/// A shift of a till that the user may use, for who has the till screens.
async fn own_session(request: &Request) -> laravel::Result<PosSession> {
    let query = PosSession::scoped().await?;
    let query = context::current()
        .restrict_to_accessible_tills(query, "pos_sessions.till_id")
        .await?;
    let session = query.find(key(request, "session")).await?.or_abort(404)?;
    if !allows("pos_cash_movements.access").await? {
        laravel::abort!(403);
    }

    Ok(session)
}

async fn till_data(session: PosSession) -> laravel::Result<Value> {
    let detail = till_history_service::detail(&session).await?;
    let data = loaded(session, &["till.branch", "branch", "status", "openedBy", "closedBy"]).await?;
    let context = context::current();
    let tenant = context.tenant().await?;
    let settings = match &tenant {
        Some(tenant) => {
            TenantSetting::unscoped()
                .filter(TenantSetting::tenant_id.eq(tenant.id))
                .first()
                .await?
        }
        None => None,
    };
    let (business, _) = business().await?;

    Ok(json!({
        "business": shown(&business),
        "session": data,
        "reconciliation": detail.reconciliation,
        "detail": detail,
        "currency_symbol": context.currency_symbol().await?,
        "show_extended_close_report": settings.is_some_and(|settings| settings.pos_show_extended_close_report),
        "pos_settings_vouchers_enabled": pos_settings::vouchers_enabled().await?,
    }))
}
