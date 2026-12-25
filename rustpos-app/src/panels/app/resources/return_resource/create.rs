//! `CreateReturn`: the return panel of the till as a page of its own, with the form behind it.

use std::collections::{HashMap, HashSet};

use admin::prelude::*;
use admin::value;

use super::ReturnResource;
use super::form::{self, clear_invoice, load_invoice};
use crate::models::customers::Customer;
use crate::models::lookups::ReturnReason;
use crate::models::returns::ReturnDoc;
use crate::models::sales::InvoiceItem;
use crate::panels::app::support::return_flow::{ReturnFlow, assert_branch_accessible, is_runtime, name_customer};
use crate::services::returns::{invoice_search_range, open_invoices, refund_options, returnable_sale};
use crate::services::{pos_settings, return_service};
use crate::support::{exceptions, php, shared};
use crate::tenancy::context;

pub struct CreateReturn;

const BRANCH: &str = "returnBranchId";
const QUICK_CUSTOMER: &str = "quick-customer-create";

#[async_trait]
impl Page for CreateReturn {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&ReturnResource)
    }

    fn view(&self) -> Option<&'static str> {
        Some("filament.resources.returns.create")
    }

    async fn view_data(&self, _cx: &Cx) -> laravel::Result<Value> {
        let branches = context::current().branches().await?;
        let branches = branches
            .iter()
            .map(|branch| json!({ "id": branch.id, "name": branch.name }));

        Ok(json!({
            "pos_settings_walkin_only": pos_settings::walkin_only().await?,
            "pos_settings_has_customers": pos_settings::has_customers().await?,
            "return_resource_get_url_index": ReturnResource.url("index", None).await?,
            "current_context_branches": branches.collect::<Vec<_>>(),
        }))
    }

    async fn embedded_screens(&self, _cx: &Cx) -> laravel::Result<Vec<(&'static str, &'static str, Value)>> {
        Ok(match pos_settings::has_customers().await? {
            true => vec![(QUICK_CUSTOMER, QUICK_CUSTOMER, json!({ "context": "return" }))],
            false => Vec::new(),
        })
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        let context = context::current();
        let branch = match context.branch_id().await? {
            Some(branch) => Some(branch),
            None => match &context.branches().await?[..] {
                [only] => Some(only.id),
                _ => None,
            },
        };
        cx.set_property(BRANCH, json!(branch));

        Ok(())
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        // `?int`: the page's select sends text.
        if path == BRANCH {
            cx.set_property(BRANCH, json!(cx.property(BRANCH).id()));
        }

        Ok(())
    }

    fn can_create_another(&self) -> bool {
        false
    }

    async fn form_actions(&self, _cx: &Cx, mut default: Vec<Action>) -> laravel::Result<Vec<Action>> {
        default[0] = default[0].clone().label("Process return").disabled_when(|cx: Cx| {
            let items = value::entries(&cx.property("data.items"));

            cx.property("data.sale_invoice_id").blank() || !items.iter().any(|(_, item)| item["quantity"].float() > 0.0)
        });

        Ok(default)
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        ReturnResource.url("index", None).await.map(Some)
    }

    async fn handle_record_creation(&self, _cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let device_till = context::current().pos_till_id();
        let created = shared::transaction(async |_| book(data, device_till).await).await;

        match created {
            Ok(return_doc) => Ok(Some(Record::new(return_doc))),
            Err(error) if is_runtime(&error) => Err(exceptions::invalid("data.items", error.to_string())),
            Err(error) => Err(error),
        }
    }

    async fn call(&self, cx: &Cx, method: &str, arguments: &[Value]) -> laravel::Result<()> {
        let argument = arguments.first().unwrap_or(&Value::Null);
        let flow = ReturnFlow {
            branch_id: cx.property(BRANCH).id(),
            device_till: context::current().pos_till_id(),
            is_till: false,
        };
        match method {
            "findInvoice" => find_invoice(cx).await?,
            "findProduct" => find_product(cx).await?,
            "setReturnQuantities" => set_quantities(cx, argument.truthy())?,
            "returnNamingCustomers" => {
                flow.authorize().await?;
                cx.answer(naming_customers(&argument.text()).await?);
            }
            method => match flow.call(method, arguments).await? {
                Some(answer) => cx.answer(answer),
                None => {
                    return Err(exceptions::runtime(format!(
                        "Public method [{method}] not found on component"
                    )));
                }
            },
        }

        Ok(())
    }
}

/// The customers whose name a walk-in sale may get.
async fn naming_customers(search: &str) -> laravel::Result<Value> {
    let search: String = php::trim(search).chars().take(100).collect();
    if search.is_empty() || !pos_settings::has_customers().await? {
        return Ok(json!([]));
    }
    let pattern = format!("%{search}%");
    let customers = Customer::scoped()
        .await?
        .filter(Customer::is_active.eq(true))
        .filter(Customer::business_name.like(pattern.as_str()) | Customer::phone.like(pattern.as_str()))
        .order_by(Customer::business_name)
        .limit(12)
        .get()
        .await?;

    Ok(customers
        .into_iter()
        .map(|customer| {
            json!({
                "id": customer.id,
                "business_name": customer.business_name,
                "phone": customer.phone,
                "nic": customer.nic,
            })
        })
        .collect())
}

pub(super) async fn find_product(cx: &Cx) -> laravel::Result<()> {
    cx.clear_errors(None);
    clear_invoice(cx).await?;
    cx.set_property("data.product_id", Value::Null);
    match returnable_sale::product_by_code(&cx.property("data.product_code").text()).await? {
        Some(product) => cx.set_property("data.product_id", product.id),
        None => cx.add_error(
            "data.product_code",
            "No sold product matches this code. Check the code or search by name.",
        ),
    }

    Ok(())
}

pub(super) async fn find_invoice(cx: &Cx) -> laravel::Result<()> {
    cx.clear_errors(None);
    clear_invoice(cx).await?;
    let found = returnable_sale::by_code(&cx.property("data.invoice_code").text()).await?;
    let invoice = match found {
        Some(invoice) => open_invoices().await?.find(invoice.id).await?,
        None => None,
    };
    match invoice {
        Some(invoice) => load_invoice(cx, Some(invoice.id)).await,
        None => {
            cx.add_error(
                "data.invoice_code",
                "No invoice found. Check the number or use customer or product search.",
            );

            Ok(())
        }
    }
}

/// `setReturnQuantities($all)`: all that is left of each line, or nothing.
pub(super) fn set_quantities(cx: &Cx, all: bool) -> laravel::Result<()> {
    for (key, item) in value::entries(&cx.property("data.items")) {
        let quantity = match all {
            true => json!(item["returnable"].float()),
            false => json!(0),
        };
        cx.set_property(&format!("data.items.{key}.quantity"), quantity);
    }

    Ok(())
}

/// Checks the form against its invoice, which it locks, and books the return.
async fn book(data: &Value, device_till: Option<u64>) -> laravel::Result<ReturnDoc> {
    let invoice = open_invoices()
        .await?
        .lock_for_update()
        .find(data["sale_invoice_id"].id().unwrap_or(0))
        .await?;
    let Some(mut invoice) = invoice else {
        return refuse("sale_invoice_id", "Select an invoice first.");
    };
    let branch_id = invoice.branch_id.unwrap_or(0);
    if assert_branch_accessible(branch_id).await.is_err() {
        // PHP's 403 is a RuntimeException too, so the form shows it.
        return refuse("items", "You do not have access to this branch.");
    }

    let basis = data["return_basis"].text();
    if basis == form::BY_CUSTOMER && invoice.customer_id != data["search_customer_id"].id() {
        return refuse(
            "sale_invoice_id",
            "Choose an invoice belonging to the selected customer.",
        );
    }
    let sources = InvoiceItem::scoped()
        .await?
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await?;
    if basis == form::BY_PRODUCT {
        let product = data["product_id"].id();
        let (from, until) = (data["invoice_from"].filled_text(), data["invoice_until"].filled_text());
        let is_in_range = match invoice.created_at {
            Some(sold_at) => invoice_search_range::contains(sold_at, from.as_deref(), until.as_deref())?,
            None => false,
        };
        if !is_in_range || !sources.iter().any(|source| source.product_id == product) {
            return refuse(
                "sale_invoice_id",
                "Choose an invoice matching the product and date range.",
            );
        }
    }

    let items: Vec<Value> = value::entries(&data["items"])
        .into_iter()
        .map(|(_, item)| item)
        .filter(|item| item["quantity"].float() > 0.0)
        .collect();
    if items.is_empty() {
        return refuse("items", "Enter a return quantity for at least one item.");
    }
    let mut seen = HashSet::new();
    if !items.iter().all(|item| seen.insert(item["invoice_item_id"].text())) {
        return refuse("items", "Each invoice line can appear only once.");
    }

    let sources: HashMap<u64, InvoiceItem> = sources.into_iter().map(|source| (source.id, source)).collect();
    let reason_id = data["return_reason_id"].id().unwrap_or(0);
    let Some(reason) = ReturnReason::scoped().await?.find(reason_id).await? else {
        return missing(ReturnReason::PHP_CLASS, &data["return_reason_id"]);
    };
    let may_discount = allows("isms_returns.discount").await?;
    let is_restocked = data["add_back_to_stock"].is_null() || data["add_back_to_stock"].truthy();
    let stock_reason = data["stock_reason"].text();
    let stock_reason = (!is_restocked).then(|| php::trim(&stock_reason));
    let mut lines = Vec::with_capacity(items.len());
    for item in &items {
        let source = item["invoice_item_id"].id().and_then(|id| sources.get(&id));
        let Some(source) = source else {
            return refuse("items", "Choose items from the selected invoice.");
        };
        let (discount_type, discount_value) = match may_discount {
            true => (item["discount_type"].clone(), item["discount_value"].float()),
            false => (Value::Null, 0.0),
        };
        lines.push(json!({
            "invoice_id": invoice.id,
            "invoice_item_id": source.id,
            "product_id": source.product_id,
            "unit_id": source.unit_id,
            "quantity": item["quantity"].float(),
            "unit_price": php::float(source.unit_price.clone()),
            "discount_type": discount_type,
            "discount_value": discount_value,
            "return_reason_code": reason.code,
            "is_add_back_to_stock": is_restocked,
            "is_in_return_box": !is_restocked,
            "reason_note": stock_reason,
        }));
    }

    if invoice.customer_id.is_none() && data["name_customer_id"].truthy() {
        let customer = Customer::scoped()
            .await?
            .filter(Customer::is_active.eq(true))
            .find(data["name_customer_id"].id().unwrap_or(0))
            .await?;
        let Some(customer) = customer else {
            return missing(Customer::PHP_CLASS, &data["name_customer_id"]);
        };
        name_customer(&mut invoice, &customer).await?;
    }

    let refund_method = data["refund_method"].text();
    if let Some(refusal) = refund_options::refusal(&refund_method, invoice.customer_id.is_some()).await? {
        return refuse("refund_method", refusal);
    }

    let header = json!({
        "request_key": data["request_key"],
        "customer_id": invoice.customer_id,
        "branch_id": branch_id,
        "refund_method": refund_method,
        "card_machine_id": data["card_machine_id"],
        "note": data["note"],
    });

    return_service::create(&header, &lines, device_till).await
}

fn refuse<T>(field: &str, message: &str) -> laravel::Result<T> {
    Err(exceptions::invalid(format!("data.{field}"), message))
}

/// `findOrFail()`, whose exception PHP shows as a message of the form.
fn missing<T>(model: &str, id: &Value) -> laravel::Result<T> {
    Err(exceptions::runtime(format!(
        "No query results for model [{model}] {}",
        id.text()
    )))
}
