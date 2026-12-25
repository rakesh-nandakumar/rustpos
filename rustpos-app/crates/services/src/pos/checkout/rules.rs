//! What a cart has to pass before anything is priced: the cashier's permissions, the shape of what
//! the till sent, the workspace's switches and the rules of gift vouchers.
//!
//! The till hides what a cashier may not use. All of it is checked here again, because the payload
//! could come from anywhere.

use std::collections::BTreeSet;

use laravel::db::col;
use serde_json::Value;

use super::super::rejected_as;
use super::lines::with_resolver_choices;
use super::{CheckoutContext, CheckoutRejected, invalid, items_of, list, reject};
use crate::form_rules::{Rules, any_time};
use crate::models::User;
use crate::models::inventory::StockBatch;
use crate::models::lookups::PaymentMethod;
use crate::models::people::Employee;
use crate::support::json::{get, truthy};
use crate::support::{mixed, php, shared, text};
use crate::tenancy::Scoped;
use crate::{card_machine_service, cashier_max_discount, pos_settings, voucher_service};

const MOST_MONEY: f64 = 99_999_999.99;

/// The employee that stands for nobody in particular.
const GENERAL: &str = "GENERAL";

/// Checks what the cashier may do, after a manager's choices for a refused sale are applied.
pub(super) async fn check_permissions(payload: &mut Value, ctx: &CheckoutContext) -> laravel::Result<()> {
    if !ctx.user.has_permission_to("pos.checkout").await? {
        return reject(CheckoutRejected::PERMISSION, "You do not have permission to check out.");
    }
    let items = items_of(payload);
    if items.iter().any(|item| truthy(&item["price_override"])) && !ctx.user.has_permission_to("pos.edit_price").await?
    {
        return reject(
            CheckoutRejected::PERMISSION,
            "You do not have permission to edit POS unit prices.",
        );
    }

    if !payload["items"].is_null() && ctx.overrides.is_some() {
        payload["items"] = with_resolver_choices(items, ctx.overrides.as_ref()).into();
    }
    if ctx.waives(|overrides| overrides.drop_vouchers) {
        payload["voucher_codes"] = Value::Array(Vec::new());
    }
    if ctx.waives(|overrides| overrides.drop_points) {
        payload["redeem_points"] = 0.into();
    }

    if !ctx.waives(|overrides| overrides.skip_discount_permissions) {
        let errors = discount_errors_for(payload, &ctx.user).await?;
        if !errors.is_empty() {
            return Err(CheckoutRejected::new(errors, CheckoutRejected::PERMISSION, serde_json::json!({})).into());
        }
    }

    Ok(())
}

/// The discounts in a checkout or a held bill that the user may not give. Each kind has its own
/// permission. Deals, cart-value rules and the prices of bundles are the business's own, so they
/// aren't checked here.
pub async fn discount_errors_for(payload: &Value, user: &User) -> laravel::Result<Vec<String>> {
    let mut errors = Vec::new();

    let has_bill_discount = ["discount", "discount_value"]
        .iter()
        .any(|field| mixed::float(&payload[*field]) > 0.0);
    if has_bill_discount && !user.has_permission_to("pos.cart_discount").await? {
        errors.push("You do not have permission to apply a cart (invoice) discount.".to_owned());
    }

    // Whoever types an unlisted item sets its price too, so its discount needs no permission.
    let discounted: Vec<&Value> = list(&payload["items"])
        .iter()
        .filter(|item| mixed::float(&item["discount_value"]) > 0.0)
        .filter(|item| !(truthy(&item["is_unlisted"]) && mixed::blank(&item["gift_voucher_code"])))
        .collect();
    if !discounted.is_empty()
        && !user.has_permission_to("pos.line_discount").await?
        && !only_max_cashier_discounts(&discounted).await?
    {
        errors.push("You do not have permission to apply a line-item discount.".to_owned());
    }

    if has_voucher(payload) && !user.has_permission_to("pos.voucher").await? {
        errors.push("You do not have permission to apply a voucher.".to_owned());
    }
    if mixed::float(&payload["redeem_points"]) > 0.0 && !user.has_permission_to("pos.loyalty_redeem").await? {
        errors.push("You do not have permission to redeem loyalty points.".to_owned());
    }

    Ok(errors)
}

/// Whether each line takes off no more than its lot's Max. Cashier Discount. The till takes that
/// off by itself, so it's the business's price and not the cashier's choice.
async fn only_max_cashier_discounts(items: &[&Value]) -> laravel::Result<bool> {
    let lot_ids: Option<BTreeSet<u64>> = items.iter().map(|item| mixed::id(&item["batch_id"])).collect();
    let Some(lot_ids) = lot_ids else {
        return Ok(false);
    };
    let lots = StockBatch::everywhere()
        .await?
        .filter(StockBatch::id.is_in(lot_ids))
        .get()
        .await?;
    let allowed = cashier_max_discount::for_lots(&lots).await?;

    for item in items {
        let lot_id = mixed::id(&item["batch_id"]).unwrap_or(0);
        let Some(most) = allowed.get(&lot_id).filter(|_| mixed::blank(&item["bundle_id"])) else {
            return Ok(false);
        };
        let value = mixed::float(&item["discount_value"]);
        let each = if item["discount_type"] == "percentage" {
            let price = match &item["price"] {
                Value::Null => lots
                    .iter()
                    .find(|lot| lot.id == lot_id)
                    .and_then(|lot| mixed::decimal(&lot.sale_price))
                    .unwrap_or(0.0),
                price => mixed::float(price),
            };
            price * value / 100.0
        } else {
            value
        };
        if each > most + 0.005 {
            return Ok(false);
        }
    }

    Ok(true)
}

/// Checks the shape of the whole payload, and what its payments need. Returns the ids of the
/// employees who made the sale.
pub(super) async fn check(payload: &mut Value, ctx: &CheckoutContext) -> laravel::Result<Vec<u64>> {
    let methods: Vec<String> = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::is_active.eq(true))
        .filter(PaymentMethod::code.is_not_in(PaymentMethod::SYSTEM.iter().copied()))
        .pluck(PaymentMethod::code)
        .await?;

    if !pos_settings::employee_commission_enabled().await? {
        // The till may have made the sale before the workspace switched this off.
        payload["employee_ids"] = Value::Array(Vec::new());
    } else if !truthy(&payload["employee_ids"]) {
        payload["employee_ids"] = serde_json::json!([GENERAL]);
    }

    check_shape(payload, &methods).await?;

    let codes: Vec<String> = list(&payload["employee_ids"])
        .iter()
        .map(mixed::text)
        .filter(|code| code != GENERAL)
        .collect();
    let employee_ids: Vec<u64> = if codes.is_empty() {
        Vec::new()
    } else {
        Employee::scoped()
            .await?
            .filter(text::is_in("employees.employee_id", &codes)?)
            .pluck(Employee::id)
            .await?
    };
    if employee_ids.len() != codes.len() {
        return invalid("Select valid employees for this sale.");
    }

    check_payment_fields(payload).await?;
    check_card_machines(payload, ctx).await?;

    Ok(employee_ids)
}

async fn check_shape(payload: &Value, methods: &[String]) -> laravel::Result<()> {
    let known = Known::read(payload).await?;
    let mut rules = Rules::new(payload);

    rules.field("employee_ids").nullable().array();
    rules.field("payments").nullable().array();
    money(&mut rules, "discount", 0.0);
    let customer = rules.field("customer_id").nullable().integer();
    known.check(customer, "customers");
    rules.field("items").required().array();
    rules.field("discount_code").nullable().text().max(50.0);
    rules.field("order_notes").nullable().text().max(500.0);
    rules.field("credit_note_ids").nullable().array();
    rules.field("voucher_codes").nullable().array();
    rules.field("redeem_points").nullable().numeric().min(0.0);
    rules
        .field("overpay_action")
        .nullable()
        .one_of(&["cash", "credit_note"]);
    money(&mut rules, "overpay_amount", 0.01);
    rules.field("quotation_id").nullable().integer().min(1.0);

    // Laravel checks the items of lists after everything else, field by field.
    let employees = list(&payload["employee_ids"]);
    for index in 0..employees.len() {
        let path = format!("employee_ids.{index}");
        let field = rules.field(&path).label(&path).required().text().max(30.0);
        field.check("has a duplicate value", |value| {
            employees.iter().filter(|other| *other == value).count() == 1
        });
    }
    let codes: Vec<&str> = methods.iter().map(String::as_str).collect();
    each(&mut rules, "payments", "method", |field| {
        field.required().one_of(&codes);
    });
    each(&mut rules, "payments", "amount", |field| {
        field.required().numeric().min(0.01).max(MOST_MONEY);
    });
    for (name, longest) in [
        ("cheque_number", 50.0),
        ("cheque_bank", 100.0),
        ("cheque_branch", 100.0),
    ] {
        each(&mut rules, "payments", name, |field| {
            field.nullable().text().max(longest);
        });
    }
    each(&mut rules, "payments", "cheque_date", |field| {
        field
            .nullable()
            .check("must be a valid date", |date| any_time(date).is_some());
    });
    each(&mut rules, "payments", "reference", |field| {
        field.nullable().text().max(100.0);
    });
    each(&mut rules, "payments", "card_number", |field| {
        field.nullable().text().check("format is invalid", |number| {
            let number = mixed::text(number);

            number.len() == 4 && number.bytes().all(|digit| digit.is_ascii_digit())
        });
    });
    each(&mut rules, "payments", "card_machine_id", |field| {
        field.nullable().integer().min(1.0);
    });
    each(&mut rules, "payments", "custom_fields", |field| {
        field.nullable().array();
    });
    check_items(&mut rules, payload, &known);
    for index in 0..list(&payload["credit_note_ids"]).len() {
        let path = format!("credit_note_ids.{index}");
        let field = rules.field(&path).label(&path).integer();
        known.check(field, "credit_notes");
    }
    for index in 0..list(&payload["voucher_codes"]).len() {
        let path = format!("voucher_codes.{index}");
        rules.field(&path).label(&path).text().max(50.0);
    }

    refuse_if_any(&rules)
}

/// The shape of a cart that only its discounts are asked about.
pub(super) async fn check_cart(payload: &Value) -> laravel::Result<()> {
    let known = Known::read(payload).await?;
    let mut rules = Rules::new(payload);
    money(&mut rules, "discount", 0.0);
    rules.field("items").required().array();
    rules.field("discount_code").nullable().text().max(50.0);
    check_items(&mut rules, payload, &known);

    refuse_if_any(&rules)
}

fn refuse_if_any(rules: &Rules<'_>) -> laravel::Result<()> {
    let errors = rules.messages();
    if errors.is_empty() {
        return Ok(());
    }

    Err(CheckoutRejected::new(errors, CheckoutRejected::VALIDATION, serde_json::json!({})).into())
}

/// The lines of the cart: a product, a bundle, or an unlisted item, which has neither and so needs
/// a name.
fn check_items(rules: &mut Rules<'_>, payload: &Value, known: &Known) {
    let has_none = |index: usize, fields: [&str; 2]| {
        fields
            .iter()
            .all(|field| get(payload, &format!("items.{index}.{field}")).is_none_or(mixed::blank))
    };

    each(rules, "items", "is_unlisted", |field| {
        field.nullable().boolean();
    });
    for (name, others, table) in [
        ("product_id", ["bundle_id", "is_unlisted"], "products"),
        ("bundle_id", ["product_id", "is_unlisted"], "product_bundles"),
    ] {
        for index in 0..list(&payload["items"]).len() {
            let path = format!("items.{index}.{name}");
            let mut field = rules.field(&path).label(&path);
            if has_none(index, others) {
                let others = others.map(|other| format!("items.{index}.{other}")).join(" / ");
                field = field.required_as(&format!("is required when none of {others} are present"));
            }
            known.check(field.nullable().integer(), table);
        }
    }
    for index in 0..list(&payload["items"]).len() {
        let path = format!("items.{index}.name");
        let mut field = rules.field(&path).label(&path);
        let is_unlisted = &payload["items"][index]["is_unlisted"];
        if truthy(is_unlisted) {
            let other = format!("items.{index}.is_unlisted");
            let given = if is_unlisted.is_boolean() {
                "true".into()
            } else {
                mixed::text(is_unlisted)
            };
            field = field.required_as(&format!("is required when {other} is {given}"));
        }
        field.nullable().text().max(255.0);
    }
    for index in 0..list(&payload["items"]).len() {
        let path = format!("items.{index}.unit_id");
        let field = rules.field(&path).label(&path).nullable().integer();
        known.check(field, "unit_of_measures");
    }
    for name in ["main_category_id", "sub_category_id", "unlisted_item_code_id"] {
        each(rules, "items", name, |field| {
            field.nullable().integer().min(1.0);
        });
    }
    each(rules, "items", "quantity", |field| {
        field.required().numeric().min(0.01).max(1_000_000.0);
    });
    each(rules, "items", "price", |field| {
        field.nullable().numeric().min(0.0).max(MOST_MONEY);
    });
    each(rules, "items", "price_override", |field| {
        field.nullable().boolean();
    });
    each(rules, "items", "price_approval_password", |field| {
        field.nullable().text().max(20.0);
    });
    each(rules, "items", "vat_rate", |field| {
        field.nullable().numeric().min(0.0).max(100.0);
    });
    for index in 0..list(&payload["items"]).len() {
        let path = format!("items.{index}.batch_id");
        let field = rules.field(&path).label(&path).nullable().integer();
        known.check(field, "stock_batches");
    }
    each(rules, "items", "serial_ids", |field| {
        field.nullable().array();
    });
    for (index, item) in list(&payload["items"]).iter().enumerate() {
        for serial in 0..list(&item["serial_ids"]).len() {
            let path = format!("items.{index}.serial_ids.{serial}");
            let field = rules.field(&path).label(&path).integer();
            known.check(field, "product_serials");
        }
    }
    each(rules, "items", "discount_type", |field| {
        field.nullable().one_of(&["fixed", "percentage"]);
    });
    each(rules, "items", "discount_value", |field| {
        field.nullable().numeric().min(0.0).max(MOST_MONEY);
    });
    each(rules, "items", "quotation_item_id", |field| {
        field.nullable().integer().min(1.0);
    });
    each(rules, "items", "gift_voucher_code", |field| {
        field.nullable().text().max(50.0);
    });
    each(rules, "items", "gift_voucher_terms", |field| {
        field.nullable().array();
    });
    for name in [
        "value",
        "discount_type",
        "maximum_discount",
        "minimum_purchase",
        "valid_until",
    ] {
        each(rules, "items", &format!("gift_voucher_terms.{name}"), |field| {
            let field = field.nullable();
            match name {
                "discount_type" => field.text().max(20.0),
                "valid_until" => field.text().max(10.0),
                _ => field.numeric(),
            };
        });
    }
}

fn money(rules: &mut Rules<'_>, path: &str, least: f64) {
    rules.field(path).nullable().numeric().min(least).max(MOST_MONEY);
}

/// One field of every item of a list. Laravel names it by its path.
fn each(rules: &mut Rules<'_>, of: &str, name: &str, mut check: impl FnMut(crate::form_rules::Field<'_, '_>)) {
    for index in 0..rules.count(of) {
        let path = format!("{of}.{index}.{name}");
        check(rules.field(&path).label(&path));
    }
}

/// The rows that the payload names and that exist, by table: Laravel's `exists` rule, which looks
/// at every business's rows and at deleted ones.
struct Known(Vec<(&'static str, BTreeSet<u64>)>);

impl Known {
    async fn read(payload: &Value) -> laravel::Result<Self> {
        let items = list(&payload["items"]);
        let of_items = |field: &str| items.iter().filter_map(|item| mixed::id(&item[field])).collect();
        let named: [(&'static str, BTreeSet<u64>); 7] = [
            ("customers", mixed::id(&payload["customer_id"]).into_iter().collect()),
            ("products", of_items("product_id")),
            ("product_bundles", of_items("bundle_id")),
            ("unit_of_measures", of_items("unit_id")),
            ("stock_batches", of_items("batch_id")),
            (
                "product_serials",
                items
                    .iter()
                    .flat_map(|item| list(&item["serial_ids"]))
                    .filter_map(mixed::id)
                    .collect(),
            ),
            (
                "credit_notes",
                list(&payload["credit_note_ids"]).iter().filter_map(mixed::id).collect(),
            ),
        ];

        let mut known = Vec::with_capacity(named.len());
        for (table, ids) in named {
            let found: Vec<u64> = if ids.is_empty() {
                Vec::new()
            } else {
                shared::table(table).filter(col("id").is_in(ids)).pluck("id").await?
            };
            known.push((table, found.into_iter().collect()));
        }

        Ok(Self(known))
    }

    fn check(&self, field: crate::form_rules::Field<'_, '_>, table: &str) {
        let known = self.0.iter().find(|(name, _)| *name == table).map(|(_, ids)| ids);
        field.selected(|value| mixed::id(value).is_some_and(|id| known.is_some_and(|known| known.contains(&id))));
    }
}

/// The fields that each payment method always needs, its own ones included.
async fn check_payment_fields(payload: &Value) -> laravel::Result<()> {
    let payments = list(&payload["payments"]);
    if payments.is_empty() {
        return Ok(());
    }
    let codes: BTreeSet<String> = payments
        .iter()
        .map(|payment| mixed::text(&payment["method"]))
        .filter(|code| !code.is_empty())
        .collect();
    let methods = PaymentMethod::scoped()
        .await?
        .filter(PaymentMethod::code.is_in(codes))
        .filter(PaymentMethod::is_active.eq(true))
        .get()
        .await?;

    for payment in payments {
        let Some(method) = methods.iter().find(|method| payment["method"] == method.code) else {
            continue;
        };
        if !PaymentMethod::BUILT_IN.contains(&method.code.as_str()) {
            let missing = method
                .own_fields()
                .iter()
                .filter(|field| truthy(&field["required"]))
                .find_map(|field| method.missing_field(field, &payment["custom_fields"]));
            if let Some(problem) = missing {
                return invalid(problem);
            }
        }
        if let Some(problem) = method.missing_built_in_field(payment) {
            return invalid(problem);
        }
    }

    Ok(())
}

/// Every card payment names a machine of this branch, once the branch has any.
async fn check_card_machines(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<()> {
    for payment in list(&payload["payments"]) {
        if payment["method"] == PaymentMethod::CARD {
            card_machine_service::machine_for_payment(&payment["card_machine_id"], Some(ctx.branch_id), true)
                .await
                .map_err(rejected_as(CheckoutRejected::VALIDATION))?;
        }
    }

    Ok(())
}

/// What Master Control switched off for this workspace.
pub(super) async fn check_features(payload: &Value) -> laravel::Result<()> {
    if has_voucher(payload) && !pos_settings::vouchers_enabled().await? {
        return invalid("Vouchers are disabled for this workspace.");
    }
    if mixed::float(&payload["redeem_points"]) > 0.0 && !pos_settings::loyalty_enabled().await? {
        return invalid("Loyalty points are disabled for this workspace.");
    }
    if has_unlisted_line(payload) && !pos_settings::unlisted_items_enabled().await? {
        return invalid("Unlisted items are disabled for this workspace.");
    }

    Ok(())
}

fn has_voucher(payload: &Value) -> bool {
    list(&payload["voucher_codes"])
        .iter()
        .any(|code| !php::trim(&mixed::text(code)).is_empty())
}

/// Whether the cart has an unlisted item. A gift voucher has no product either, but isn't one.
pub fn has_unlisted_line(payload: &Value) -> bool {
    list(&payload["items"])
        .iter()
        .any(|item| truthy(&item["is_unlisted"]) && mixed::blank(&item["gift_voucher_code"]))
}

/// A bill that sells gift vouchers sells nothing else, and at their full value: one of each, not
/// issued yet, good at this branch, and with no discount of any kind. Returns whether it sells any.
pub(super) async fn check_gift_vouchers(payload: &Value, ctx: &CheckoutContext) -> laravel::Result<bool> {
    let items = list(&payload["items"]);
    let gifts: Vec<&Value> = items
        .iter()
        .filter(|item| !mixed::blank(&item["gift_voucher_code"]))
        .collect();
    if gifts.is_empty() {
        return Ok(false);
    }
    if gifts.len() != items.len() {
        return invalid("A gift voucher is sold on a bill of its own. Ring the other items up on a separate bill.");
    }

    let codes: Vec<String> = gifts
        .iter()
        .map(|item| voucher_service::normalise_code(Some(&mixed::text(&item["gift_voucher_code"]))).unwrap_or_default())
        .collect();
    if codes.iter().collect::<BTreeSet<_>>().len() != codes.len() {
        return invalid("The same gift voucher is on this bill twice.");
    }
    for (item, code) in gifts.iter().zip(&codes) {
        if (mixed::float(&item["quantity"]) - 1.0).abs() > 0.0001 {
            return invalid(format!("Gift voucher {code} is sold one at a time."));
        }
        if mixed::float(&item["price"]) < 0.01 {
            return invalid(format!("Enter the amount of gift voucher {code}."));
        }
        if truthy(&item["discount_type"]) && mixed::float(&item["discount_value"]) > 0.0 {
            return invalid(format!(
                "Gift voucher {code} is sold at its full value, without a discount."
            ));
        }
    }
    let takes_something_off = mixed::float(&payload["discount"]) > 0.0
        || has_voucher(payload)
        || mixed::float(&payload["redeem_points"]) > 0.0
        || truthy(&payload["exchange"])
        || truthy(&payload["quotation_id"]);
    if takes_something_off {
        return invalid(
            "A gift voucher is sold at its full value: take the discount, voucher, points or exchange off this bill.",
        );
    }

    let rejected = rejected_as(CheckoutRejected::VOUCHER);
    for (item, code) in gifts.iter().zip(&codes) {
        let voucher = voucher_service::gift_for_issue(code, Some(ctx.branch_id), false)
            .await
            .map_err(&rejected)?;
        let terms = Some(&item["gift_voucher_terms"]).filter(|terms| terms.is_object() || terms.is_array());
        voucher_service::settle_gift_terms(&voucher, mixed::float(&item["price"]), terms)
            .await
            .map_err(&rejected)?;
    }

    Ok(true)
}
