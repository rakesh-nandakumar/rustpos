//! `App\Livewire\QuickCustomerCreate`: "New customer" on a page that sells or takes goods back,
//! without leaving it. The page hears of the new customer by a browser event.

use admin::prelude::*;
use admin::schema::is_email;
use admin::screen::Screen;

use super::resources::ReturnResource;
use crate::models::customers::Customer;
use crate::models::geo::City;
use crate::services::customer_widths;
use crate::services::form_rules::Rules;
use crate::support::php;

pub struct QuickCustomerCreate;

/// Where it is, which `mount` takes from the page. The browser can't change it.
const CONTEXT: &str = "context";
/// The till's payment window, where the phone alone is enough.
const CHECKOUT: &str = "pos-checkout";

fn reset(cx: &Cx) {
    for field in ["business_name", "phone", "nic", "email", "citySearch", "credit_limit"] {
        cx.set_property(field, "");
    }
    cx.set_property("city_id", Value::Null);
    cx.set_property("allow_credit", true);
}

#[async_trait]
impl Screen for QuickCustomerCreate {
    fn name(&self) -> String {
        "quick-customer-create".to_owned()
    }

    async fn authorize(&self, cx: &Cx) -> laravel::Result<()> {
        let is_allowed = match cx.param(CONTEXT).text().as_str() {
            "pos" | CHECKOUT => allows("pos.access").await?,
            "return" => ReturnResource.can_create().await?,
            "sales-order" => allows("isms_sales_orders.create").await?,
            _ => return Err(laravel::abort(404)),
        };

        laravel::abort_unless(is_allowed, 403)
    }

    async fn mount(&self, cx: &Cx) -> laravel::Result<()> {
        reset(cx);

        Ok(())
    }

    async fn updated(&self, cx: &Cx, path: &str) -> laravel::Result<()> {
        // `?int`: the select sends text.
        if path == "city_id" {
            cx.set_property("city_id", json!(cx.property("city_id").id()));
        }

        Ok(())
    }

    async fn call(&self, cx: &Cx, method: &str, _arguments: &[Value]) -> laravel::Result<()> {
        match method {
            "createCustomer" => create(cx).await,
            method => Err(crate::support::exceptions::runtime(format!(
                "Public method [{method}] not found on component"
            ))),
        }
    }

    async fn render(&self, cx: &Cx) -> laravel::Result<Value> {
        let view = laravel::view::view(
            "livewire.quick-customer-create",
            json!({
                "context": cx.param(CONTEXT),
                "cities": cities(php::trim(&cx.property("citySearch").text())).await?,
                "errors": cx.errors(),
            }),
        );

        Ok(json!({
            "type": "widget",
            "name": self.name(),
            "kind": "html",
            "html": view.render()?.into_string(),
        }))
    }
}

async fn create(cx: &Cx) -> laravel::Result<()> {
    let is_checkout = cx.param(CONTEXT) == CHECKOUT;
    let fields = [
        "business_name",
        "phone",
        "nic",
        "email",
        "city_id",
        "allow_credit",
        "credit_limit",
    ];
    let data: Value = fields
        .into_iter()
        .map(|field| (field.to_owned(), cx.property(field)))
        .collect::<serde_json::Map<_, _>>()
        .into();
    check(&data, is_checkout).await?;
    cx.clear_errors(None);

    let given = |field: &str| php::trim(&data[field].text()).to_owned();
    let phone = given("phone");
    let name = match given("business_name") {
        name if !php::empty(Some(&name)) => name,
        _ if is_checkout => format!("Customer {phone}"),
        _ => String::new(),
    };
    let optional = |field: &str| Some(given(field)).filter(|text| !php::empty(Some(text)));
    let allows_credit = data["allow_credit"].truthy();
    let credit_limit = match allows_credit {
        true => php::round(data["credit_limit"].float(), 2),
        false => 0.0,
    };
    let model = admin::registry::model(Customer::PHP_CLASS)?;
    let customer = (model.create)(json!({
        "business_name": name,
        "phone": phone,
        "nic": optional("nic"),
        "email": optional("email"),
        "city_id": data["city_id"],
        "is_active": true,
        "allow_credit": allows_credit,
        "credit_limit": credit_limit,
    }))
    .await?;

    let event = match cx.param(CONTEXT).text().as_str() {
        "pos" | CHECKOUT => "pos-customer-created",
        "return" => "return-customer-created",
        _ => "sales-order-customer-created",
    };
    let created = json!({
        "id": customer.key(),
        "business_name": customer.get("business_name"),
        "phone": customer.get("phone"),
        "nic": customer.get("nic"),
    });
    cx.dispatch(event, json!({ "customer": created }));
    cx.dispatch("quick-customer-saved", json!({}));
    reset(cx);
    Notification::make()
        .title("Customer created successfully")
        .success()
        .send(cx);

    Ok(())
}

async fn check(data: &Value, is_checkout: bool) -> laravel::Result<()> {
    let city = match data["city_id"].id() {
        Some(id) => City::scoped().await?.find(id).await?,
        None => None,
    };
    let mut rules = Rules::new(data);
    let name = rules.field("business_name");
    let name = if is_checkout { name.nullable() } else { name.required() };
    name.text().max(200.0);
    rules
        .field("phone")
        .required()
        .text()
        .max(customer_widths::customer_phone().await? as f64);
    rules.field("nic").nullable().text().max(20.0);
    rules
        .field("email")
        .nullable()
        .check("must be a valid email address", |email| is_email(&email.text()))
        .max(150.0);
    rules.field("city_id").nullable().integer().selected(|_| city.is_some());
    rules.field("allow_credit").boolean();
    rules
        .field("credit_limit")
        .nullable()
        .numeric()
        .min(0.0)
        .max(99_999_999.99);

    rules.finish()
}

/// The cities whose name has the typed text, by their ids.
async fn cities(search: &str) -> laravel::Result<Value> {
    if search.is_empty() {
        return Ok(json!({}));
    }
    let cities = City::scoped()
        .await?
        .filter(City::name.like(format!("%{search}%")))
        .order_by(City::name)
        .limit(20)
        .get()
        .await?;

    Ok(cities
        .into_iter()
        .map(|city| (city.id.to_string(), Value::from(city.name)))
        .collect::<serde_json::Map<_, _>>()
        .into())
}
