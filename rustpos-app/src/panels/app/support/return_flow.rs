//! `InteractsWithReturnFlow`: what the return panel (`resources/views/filament/pos/return-panel.html`)
//! asks the server, on the returns page and at the till.

use std::collections::HashMap;

use admin::prelude::*;
use laravel::db::{self, col};
use laravel::model::{Relation, update};
use laravel::time::civil::DateTime;

use super::tenant_url;
use crate::models::BranchStock;
use crate::models::catalog::Product;
use crate::models::customers::Customer;
use crate::models::lookups::ReturnReason;
use crate::models::returns::{CreditNote, RefundMethod, ReturnItem};
use crate::models::sales::{Invoice, InvoiceItem, PosSession};
use crate::panels::app::resources::ReturnResource;
use crate::services::audit_log::Subject;
use crate::services::documents::invoice_code;
use crate::services::form_rules::{Rules, any_time};
use crate::services::returns::returnable_sale::{self, Line};
use crate::services::returns::{invoice_search_range, open_invoices, pos_exchange, refund_options};
use crate::services::stock_exceptions::{InsufficientStockException, StockReferenceException};
use crate::services::{approval_passwords, audit_log, pos_session_service, return_service, till_cash};
use crate::support::{exceptions, lazy, php, text};
use crate::tenancy::context;

/// Which screen the panel is on, and where it takes goods back.
pub struct ReturnFlow {
    /// The branch chosen on the returns page, or the one that the till sells from.
    pub branch_id: Option<u64>,
    /// The till that this device works on.
    pub device_till: Option<u64>,
    /// At the till, whose own permission it needs, and where a return may pay for an exchange.
    pub is_till: bool,
}

const BRANCH_FIRST: &str = "Select a branch first.";
const NOT_OF_BRANCH: &str = "That sale is not one of this branch's.";
const WRONG_RETURN_PASSWORD: &str = "Enter a valid 4-digit Return approval or Administrator password.";
const WRONG_TILL_PASSWORD: &str = "Invalid approval password for this till.";

fn refuse(message: impl Into<String>) -> Value {
    json!({ "ok": false, "errors": [message.into()] })
}

impl ReturnFlow {
    /// The answer of one of the panel's methods, or `None` when it isn't one.
    pub async fn call(&self, method: &str, arguments: &[Value]) -> laravel::Result<Option<Value>> {
        let argument = |index: usize| arguments.get(index).unwrap_or(&Value::Null);
        let first = argument(0);

        Ok(Some(match method {
            "verifyReturnApproval" => {
                let purpose = approval_passwords::POS_RETURN;
                approve(purpose, "pos.return.approved", first, None, WRONG_RETURN_PASSWORD).await?
            }
            "verifyQuickProductApproval" => {
                let purpose = approval_passwords::POS_QUICK_PRODUCT;
                let refusal = "Invalid Administrator password.";
                approve(purpose, "pos.quick_product.approved", first, None, refusal).await?
            }
            "verifyCashOutApproval" => {
                let purpose = approval_passwords::POS_CASH_OUT;
                self.approve_at_till(purpose, "pos.cash_out.approved", first).await?
            }
            "verifyStockWithdrawalApproval" => {
                let purpose = approval_passwords::POS_STOCK_WITHDRAWAL;
                self.approve_at_till(purpose, "pos.stock_withdrawal.approved", first)
                    .await?
            }
            "returnLookup" => self.lookup(&first.text()).await?,
            "returnSearch" => self.search(first).await?,
            "returnProducts" => self.products(&first.text()).await?,
            "returnCustomers" => self.customers(&first.text()).await?,
            "nameSaleCustomer" => {
                self.name_customer(first.id().unwrap_or(0), argument(1).id().unwrap_or(0))
                    .await?
            }
            "createReturn" => self.create(first).await?,
            "quoteExchange" => self.quote_exchange(first).await?,
            "verifyExchangeCashBack" => self.verify_cash_back(&first.text()).await?,
            _ => return Ok(None),
        }))
    }

    pub async fn authorize(&self) -> laravel::Result<()> {
        laravel::abort_unless(allows("isms_returns.create").await?, 403)?;
        let is_allowed = match self.is_till {
            true => allows("pos.access").await?,
            false => ReturnResource.can_create().await?,
        };

        laravel::abort_unless(is_allowed, 403)
    }

    /// The branch, which everything from here on is limited to.
    async fn bind(&self) -> laravel::Result<Option<u64>> {
        self.authorize().await?;
        let Some(branch_id) = self.branch_id else {
            return Ok(None);
        };
        if !self.is_till {
            assert_branch_accessible(branch_id).await?;
        }
        context::current().set_branch(branch_id);

        Ok(Some(branch_id))
    }

    async fn approve_at_till(&self, purpose: &str, event: &str, password: &Value) -> laravel::Result<Value> {
        match self.device_till {
            Some(till) => approve(purpose, event, password, Some(till), WRONG_TILL_PASSWORD).await,
            None => Ok(refuse("Select an active till first.")),
        }
    }

    async fn lookup(&self, code: &str) -> laravel::Result<Value> {
        if self.bind().await?.is_none() {
            return Ok(refuse(BRANCH_FIRST));
        }
        let invoice = match returnable_sale::by_code(code).await? {
            Some(invoice) => open_invoices().await?.find(invoice.id).await?,
            None => None,
        };

        match invoice {
            Some(invoice) => sale(&invoice).await,
            None => Ok(refuse(format!(
                "No sale of this branch carries the number “{}”.",
                php::trim(code)
            ))),
        }
    }

    async fn search(&self, filters: &Value) -> laravel::Result<Value> {
        if self.bind().await?.is_none() {
            return Ok(refuse(BRANCH_FIRST));
        }
        let mut rules = Rules::new(filters);
        rules.field("basis").required().one_of(&["customer", "product"]);
        for basis in ["customer", "product"] {
            rules
                .field(&format!("{basis}_id"))
                .required_if("basis", &[basis])
                .nullable()
                .integer()
                .min(1.0);
        }
        let from = filters["from"].filled().then(|| any_time(&filters["from"]));
        let format = "must match the format Y-m-d";
        rules.field("from").nullable().check(format, is_range_end);
        let until = rules.field("until").nullable().check(format, is_range_end);
        if let Some(from) = from {
            until.check("must be a date after or equal to from", |until| {
                any_time(until).is_some_and(|until| from.is_some_and(|from| until >= from))
            });
        }
        let problems = rules.messages();
        if !problems.is_empty() {
            return Ok(json!({ "ok": false, "errors": problems }));
        }

        let is_product = filters["basis"] == "product";
        let wanted = match is_product {
            true => Wanted {
                product_id: filters["product_id"].id(),
                from: filters["from"].filled_text(),
                until: filters["until"].filled_text(),
                ..Wanted::default()
            },
            false => Wanted {
                customer_id: filters["customer_id"].id(),
                ..Wanted::default()
            },
        };
        let invoices: Vec<Value> = returnable_invoices(&wanted)
            .await?
            .iter()
            .map(|invoice| json!({ "id": invoice.id, "label": invoice_label(invoice), "code": invoice.invoice_number }))
            .collect();

        Ok(json!({ "ok": true, "invoices": invoices }))
    }

    async fn products(&self, search: &str) -> laravel::Result<Value> {
        let found = |product: &Product| {
            json!({
                "id": product.id, "name": product.name, "sku": product.sku, "barcode": product.barcode,
            })
        };
        let search = typed(search, 255);
        if self.bind().await?.is_none() || search.is_empty() {
            return Ok(json!([]));
        }
        if let Some(product) = returnable_sale::product_by_code(&search).await? {
            let mut product = found(&product);
            product["scan_code"] = search.into();

            return Ok(json!([product]));
        }

        let is_code = text::eq("products.sku", &search)? | text::eq("products.barcode", &search)?;
        let code = search.to_lowercase();
        let products = returnable_sale::sold()
            .await?
            .filter(Product::name.like(format!("%{search}%")) | is_code)
            .order_by(db::raw!(
                "CASE WHEN lower(barcode) = {code} OR lower(sku) = {code} THEN 0 ELSE 1 END"
            ))
            .order_by(Product::name)
            .limit(12)
            .get()
            .await?;

        Ok(products.iter().map(found).collect())
    }

    async fn customers(&self, search: &str) -> laravel::Result<Value> {
        let search = typed(search, 255);
        if self.bind().await?.is_none() || search.is_empty() {
            return Ok(json!([]));
        }
        let pattern = format!("%{search}%");
        let is_number = search.bytes().all(|byte| byte.is_ascii_digit());
        let id = search.parse::<u64>().ok().filter(|_| is_number).unwrap_or(0);
        let buyers = open_invoices().await?.select_column(Invoice::customer_id);
        let customers = Customer::with_trashed()
            .await?
            .filter(Customer::id.is_in(buyers))
            .filter(
                Customer::business_name.like(pattern.as_str())
                    | Customer::phone.like(pattern.as_str())
                    | Customer::id.eq(id),
            )
            .order_by(Customer::business_name)
            .limit(12)
            .get()
            .await?;

        Ok(customers
            .iter()
            .map(|customer| {
                json!({ "id": customer.id, "business_name": customer.business_name, "phone": customer.phone })
            })
            .collect())
    }

    /// Names the customer of a sale that was rung up as a walk-in, which a credit note needs. The
    /// name stays on the sale; one that has a customer is never changed.
    async fn name_customer(&self, invoice_id: u64, customer_id: u64) -> laravel::Result<Value> {
        if self.bind().await?.is_none() {
            return Ok(refuse(BRANCH_FIRST));
        }
        let Some(mut invoice) = Invoice::scoped().await?.find(invoice_id).await? else {
            return Ok(refuse(NOT_OF_BRANCH));
        };
        let customer = Customer::scoped()
            .await?
            .filter(Customer::is_active.eq(true))
            .find(customer_id)
            .await?;
        let Some(customer) = customer else {
            return Ok(refuse("That customer is not on file."));
        };

        match invoice.customer_id.filter(|id| *id != 0) {
            Some(owner) if owner != customer_id => {
                let owner: Option<Customer> = lazy::one_with_trashed(None, owner).await?;
                let owner = owner.map_or_else(|| "a customer".to_owned(), |owner| owner.business_name);

                return Ok(refuse(format!("This sale already belongs to {owner}.")));
            }
            Some(_) => {}
            None => name_customer(&mut invoice, &customer).await?,
        }

        sale(&invoice).await
    }

    /// Takes the goods back and gives the money back. The return service does the work: the stock,
    /// the cap on the refund, the credit note or the cash of this shift's drawer.
    async fn create(&self, payload: &Value) -> laravel::Result<Value> {
        let Some(branch_id) = self.bind().await? else {
            return Ok(refuse(BRANCH_FIRST));
        };
        let session = pos_session_service::active_session_for_device(self.device_till).await?;
        let problems = problems(payload);
        if !problems.is_empty() {
            return Ok(json!({ "ok": false, "errors": problems }));
        }

        let invoice = Invoice::scoped()
            .await?
            .find(payload["invoice_id"].id().unwrap_or(0))
            .await?;
        let Some(invoice) = invoice else {
            return Ok(refuse(NOT_OF_BRANCH));
        };
        let refund_method = payload["refund_method"].text();
        if refund_method == RefundMethod::EXCHANGE {
            // Its value pays for the new goods, so it's only booked with their sale.
            return Ok(refuse(
                "An exchange is completed with the replacement sale: add it to the bill at the till and take payment.",
            ));
        }
        if let Some(refusal) = refund_options::refusal(&refund_method, invoice.customer_id.is_some()).await? {
            return Ok(refuse(refusal));
        }

        // At what the customer paid, never at what the browser says they did.
        let returnable = returnable_sale::payload(&invoice).await?.lines;
        let mut lines = Vec::new();
        for (_, line) in admin::value::entries(&payload["lines"]) {
            let item = line["invoice_item_id"].id();
            let Some(source) = returnable.iter().find(|source| Some(source.invoice_item_id) == item) else {
                return Ok(refuse("One of the lines is not on this sale."));
            };
            lines.push(returned_line(payload, &invoice, source, line["quantity"].float()));
        }

        let header = json!({
            "request_key": payload["request_key"],
            "customer_id": invoice.customer_id,
            "branch_id": branch_id,
            "pos_session_id": session.as_ref().map(|session| session.id),
            "refund_method": refund_method,
            "card_machine_id": payload["card_machine_id"],
            "note": payload["note"],
        });
        let return_doc = match return_service::create(&header, &lines, self.device_till).await {
            Ok(return_doc) => return_doc,
            Err(error) if is_runtime(&error) => return Ok(refuse(error.to_string())),
            Err(error) => return Err(error),
        };

        let method = match return_doc.refund_method_id {
            Some(id) => RefundMethod::scoped().await?.find(id).await?,
            None => None,
        };
        let credit_note: Option<String> = match refund_method == RefundMethod::CREDIT_NOTE {
            true => {
                let notes = CreditNote::scoped().await?;
                let of_return = notes.filter(CreditNote::return_id.eq(return_doc.id));
                of_return.value(CreditNote::cn_number).await?
            }
            false => None,
        };
        // A refund in cash just left this drawer.
        let reconciliation = match session {
            Some(session) if till_cash::visible_to(None).await? => {
                match PosSession::everywhere().await?.find(session.id).await? {
                    Some(session) => Some(pos_session_service::reconciliation(&session, None).await?),
                    None => None,
                }
            }
            _ => None,
        };
        let products = ReturnItem::scoped()
            .await?
            .filter(ReturnItem::return_id.eq(return_doc.id))
            .select_column(ReturnItem::product_id);
        let stock = BranchStock::scoped()
            .await?
            .filter(BranchStock::branch_id.eq(branch_id))
            .filter(BranchStock::product_id.is_in(products))
            .get()
            .await?;
        let stock: Vec<Value> = stock
            .into_iter()
            .map(|stock| json!({ "product_id": stock.product_id, "quantity": php::float(stock.quantity) }))
            .collect();
        // The return may have changed the sale: read it again.
        let invoice = Invoice::unscoped().find_or_fail(invoice.id).await?;

        Ok(json!({
            "ok": true,
            "return_number": return_doc.return_number,
            "print_url": {
                "thermal80": print_url(return_doc.id, "thermal80").await?,
                "a4": print_url(return_doc.id, "a4").await?,
            },
            "total": php::round(php::float(return_doc.total), 2),
            "refund_amount": php::round(php::float(return_doc.refund_amount), 2),
            "refund_method": method.map_or(refund_method, |method| method.name),
            "credit_note": credit_note,
            "reconciliation": reconciliation,
            "sale": returnable_sale::payload(&invoice).await?,
            "stock_quantities": stock,
        }))
    }

    /// Checks a return whose value pays for new goods, and says what it's worth. Nothing is booked:
    /// checkout books it with the new sale.
    async fn quote_exchange(&self, payload: &Value) -> laravel::Result<Value> {
        self.authorize().await?;
        laravel::abort_unless(self.is_till, 404)?;
        if self.bind().await?.is_none() {
            return Ok(refuse(BRANCH_FIRST));
        }

        match pos_exchange::quote(payload).await {
            Ok(exchange) => Ok(json!({ "ok": true, "exchange": exchange })),
            Err(error) if is_runtime(&error) => Ok(refuse(error.to_string())),
            Err(error) => Err(error),
        }
    }

    /// Whether the password may approve cash back on an exchange, so that the cashier hears of a
    /// wrong one at once. Checkout checks it again, and records the approval.
    async fn verify_cash_back(&self, password: &str) -> laravel::Result<Value> {
        self.authorize().await?;
        let purpose = approval_passwords::POS_EXCHANGE_CASH_BACK;
        if !approval_passwords::asks(purpose, None).await? {
            let user = context::current().user();

            return Ok(json!({ "ok": true, "approver": user.map(|user| user.name.clone()) }));
        }

        match approval_passwords::approver_for(purpose, password, None).await {
            Ok(Some(approval)) => {
                let approver = approval.user.as_ref().map(|user| user.name.clone());
                Ok(json!({ "ok": true, "approver": approver }))
            }
            Ok(None) => Ok(refuse(WRONG_RETURN_PASSWORD)),
            Err(error) if is_runtime(&error) => Ok(refuse(error.to_string())),
            Err(error) => Err(error),
        }
    }
}

/// `AssertsBranchAccess::assertBranchAccessible($branchId)`.
pub async fn assert_branch_accessible(branch_id: u64) -> laravel::Result<()> {
    match context::current().can_access_branch(branch_id).await? {
        true => Ok(()),
        false => Err(laravel::abort_with(403, "You do not have access to this branch.")),
    }
}

/// Whether PHP's `catch (RuntimeException $e)` would show this to the user.
pub fn is_runtime(error: &laravel::Error) -> bool {
    exceptions::is(error, "RuntimeException")
        || error.downcast_ref::<InsufficientStockException>().is_some()
        || error.downcast_ref::<StockReferenceException>().is_some()
}

/// Puts the customer on a sale without one.
pub async fn name_customer(invoice: &mut Invoice, customer: &Customer) -> laravel::Result<()> {
    update!(invoice {
        customer_id: customer.id
    })
    .await?;
    let details = json!({ "reference": invoice.invoice_number, "customer": customer.business_name });
    audit_log::record("invoice.customer_named", &*invoice, details).await?;

    Ok(())
}

/// Whose password this is. Who manages the passwords approves without one.
async fn approve(
    purpose: &str,
    event: &str,
    password: &Value,
    till: Option<u64>,
    refusal: &str,
) -> laravel::Result<Value> {
    if let Some(user) = context::current().user()
        && approval_passwords::manages_passwords(&user).await?
    {
        let details = json!({
            "approver": user.name,
            "approver_id": user.id,
            "category": "Approval password permission holder (bypass)",
        });
        audit_log::record(event, Subject::NONE, details).await?;

        return Ok(json!({ "ok": true }));
    }

    let mut approval = match approval_passwords::approver_for(purpose, &password.text(), till).await {
        Ok(Some(approval)) => approval,
        Ok(None) => return Ok(refuse(refusal)),
        Err(error) if is_runtime(&error) => return Ok(refuse(error.to_string())),
        Err(error) => return Err(error),
    };
    approval_passwords::mark_used(&mut approval).await?;
    let details = json!({
        "approver": approval.user.as_ref().map(|user| user.name.clone()),
        "approver_id": approval.user_id,
        "category": approval.category_label(),
    });
    audit_log::record(event, Subject::NONE, details).await?;

    Ok(json!({ "ok": true }))
}

/// A sale as the panel shows it, and why its goods may come back.
async fn sale(invoice: &Invoice) -> laravel::Result<Value> {
    Ok(json!({
        "ok": true,
        "sale": returnable_sale::payload(invoice).await?,
        "reasons": reasons().await?,
    }))
}

async fn reasons() -> laravel::Result<Vec<Value>> {
    let reasons = ReturnReason::scoped()
        .await?
        .filter(ReturnReason::is_active.eq(true))
        .order_by(ReturnReason::sort_order)
        .get()
        .await?;

    Ok(reasons
        .into_iter()
        .map(|reason| {
            json!({
                "code": reason.code,
                "name": reason.name,
                "triggers_damage": reason.triggers_damage,
                "requires_note": reason.requires_note,
            })
        })
        .collect())
}

/// What's wrong with the panel's request.
fn problems(payload: &Value) -> Vec<String> {
    let mut rules = Rules::new(payload);
    rules.field("invoice_id").required().integer();
    rules.field("lines").required().array();
    rules.field("request_key").nullable().text().max(64.0);
    rules.field("refund_method").required().text().max(30.0);
    rules.field("card_machine_id").nullable().integer().min(1.0);
    rules.field("reason_code").nullable().text().max(40.0);
    rules.field("note").nullable().text().max(500.0);
    rules.field("add_back_to_stock").nullable().boolean();
    rules.field("in_return_box").nullable().boolean();
    rules.field("stock_reason").nullable().text().max(500.0);
    // Laravel checks the rules of a list's items after all the other rules.
    let count = rules.count("lines");
    for index in 0..count {
        let path = format!("lines.{index}.invoice_item_id");
        rules.field(&path).label(&path).required().integer();
    }
    for index in 0..count {
        let path = format!("lines.{index}.quantity");
        rules
            .field(&path)
            .label(&path)
            .required()
            .numeric()
            .min(0.0001)
            .max(1_000_000.0);
    }

    rules.messages()
}

fn returned_line(payload: &Value, invoice: &Invoice, source: &Line, quantity: f64) -> Value {
    let quantity = php::round(quantity, 4);

    json!({
        "invoice_id": invoice.id,
        "invoice_item_id": source.invoice_item_id,
        "product_id": source.product_id,
        "unit_id": source.unit_id,
        "quantity": quantity,
        "unit_price": source.unit_price,
        // What these units were paid: after every discount, and with VAT.
        "paid_total": source.amount(quantity),
        "return_reason_code": payload["reason_code"],
        "is_add_back_to_stock": payload["add_back_to_stock"].is_null() || payload["add_back_to_stock"].truthy(),
        "is_in_return_box": payload["in_return_box"].truthy(),
        "reason_note": payload["stock_reason"],
    })
}

/// `route('returns.print', ..)`.
pub async fn print_url(return_id: u64, paper: &str) -> laravel::Result<String> {
    tenant_url(&format!("/returns/{return_id}/print/{paper}")).await
}

fn typed(search: &str, longest: usize) -> String {
    php::trim(search).chars().take(longest).collect()
}

/// `InvoiceSearchRange::FORMAT_RULE`: a date, or one with its time.
fn is_range_end(value: &Value) -> bool {
    let formats = ["%Y-%m-%d", "%Y-%m-%dT%H:%M", "%Y-%m-%d %H:%M", "%Y-%m-%d %H:%M:%S"];
    let text = value.text();
    let at: Option<DateTime> = any_time(value);

    at.is_some_and(|at| formats.iter().any(|format| at.strftime(format).to_string() == text))
}

/// Which sales a screen looks for.
#[derive(Default)]
pub struct Wanted {
    pub product_id: Option<u64>,
    pub customer_id: Option<u64>,
    pub search: String,
    pub from: Option<String>,
    pub until: Option<String>,
}

/// `ReturnResource::invoiceOptionsFor(..)`: the newest 200 of these sales, but only those with
/// something left to return.
pub async fn returnable_invoices(wanted: &Wanted) -> laravel::Result<Vec<Invoice>> {
    let mut query = open_invoices().await?;
    if let Some(customer_id) = wanted.customer_id {
        query = query.filter(Invoice::customer_id.eq(customer_id));
    }
    if let Some(product_id) = wanted.product_id {
        let of_product = InvoiceItem::product_id.eq(product_id) & InvoiceItem::visible().await?;
        query = query.filter(Invoice::items.exists_where(of_product));
    }
    if let Some(from) = &wanted.from {
        query = query.filter(Invoice::created_at.ge(invoice_search_range::from(from)?));
    }
    if let Some(until) = &wanted.until {
        query = query.filter(Invoice::created_at.lt(invoice_search_range::until_exclusive(until)?));
    }
    let search = php::trim(&wanted.search);
    if !search.is_empty() {
        // A scanned receipt has only the digits of the number.
        let numbers = invoice_code::values_for(Some(search), "invoice_number");
        let references = invoice_code::values_for(Some(search), "offline_reference");
        query = query.filter(
            Invoice::invoice_number.like(format!("%{search}%"))
                | text::is_in("invoices.invoice_number", &numbers)?
                | text::is_in("invoices.offline_reference", &references)?
                | text::eq("invoices.physical_reference", search)?,
        );
    }
    let mut invoices = query
        .with((Invoice::items, Invoice::customer))
        .order_by(Invoice::created_at.desc())
        .limit(200)
        .get()
        .await?;

    let ids: Vec<u64> = invoices.iter().map(|invoice| invoice.id).collect();
    let returned = || async {
        Ok::<_, laravel::Error>(
            ReturnItem::scoped()
                .await?
                .filter(ReturnItem::from_active_return().await?)
                .filter(ReturnItem::invoice_id.is_in(ids.clone())),
        )
    };
    let quantity = || col("return_items.quantity").sum();
    let by_line: Vec<(Option<u64>, Option<laravel::numeric::Decimal>)> = returned()
        .await?
        .filter(ReturnItem::invoice_item_id.is_not_null())
        .group_by([col("return_items.invoice_item_id")])
        .select_column(col("return_items.invoice_item_id"))
        .select((col("return_items.invoice_item_id"), quantity()))
        .get()
        .await?;
    let by_line: HashMap<Option<u64>, f64> = by_line
        .into_iter()
        .map(|(line, quantity)| (line, quantity.map_or(0.0, php::float)))
        .collect();
    // Old returns name only the product.
    let (invoice, product) = (col("return_items.invoice_id"), col("return_items.product_id"));
    let by_product: Vec<(Option<u64>, Option<u64>, Option<laravel::numeric::Decimal>)> = returned()
        .await?
        .filter(ReturnItem::invoice_item_id.is_null())
        .group_by([invoice.clone(), product.clone()])
        .select_column(invoice.clone())
        .select((invoice, product, quantity()))
        .get()
        .await?;
    let by_product: HashMap<(Option<u64>, Option<u64>), f64> = by_product
        .into_iter()
        .map(|(invoice, product, quantity)| ((invoice, product), quantity.map_or(0.0, php::float)))
        .collect();

    invoices.retain(|invoice| {
        invoice.items.iter().any(|item| {
            let of_line = by_line.get(&Some(item.id)).copied().unwrap_or(0.0);
            let of_product = by_product
                .get(&(Some(invoice.id), item.product_id))
                .copied()
                .unwrap_or(0.0);

            php::float(item.quantity.clone()) > of_line + of_product
        })
    });

    Ok(invoices)
}

pub fn invoice_label(invoice: &Invoice) -> String {
    let customer = invoice
        .customer
        .as_ref()
        .map(|customer| customer.business_name.as_str());

    format!(
        "{} | {} | {} | Rs. {}",
        invoice.invoice_number,
        sold_at(invoice),
        customer.unwrap_or("Walk-in"),
        php::number_format(php::float(invoice.net_total.clone()), 2),
    )
}

pub fn sold_at(invoice: &Invoice) -> String {
    invoice
        .created_at
        .map(|at| at.strftime("%d %b %Y %H:%M").to_string())
        .unwrap_or_default()
}
