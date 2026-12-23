//! `App\Services\DiscountAuthorizationService`: issues, checks and spends discount authorization
//! codes, the generated passwords that let a till sell below the Cashier Discount Limit.
//!
//! A code says who may go further (a manager issued it) and for how many sales; how far is never
//! the code's to say: the Minimum Selling Price holds with or without one.

use std::ops::Deref;

use laravel::crypt;
use laravel::db::col;
use laravel::model::{create, update};
use laravel::time::civil::DateTime;
use laravel::validation::InvalidInput;
use serde_json::{Value, json};

use crate::models::promotions::{DiscountAuthorization, DiscountAuthorizationUse};
use crate::models::sales::Invoice;
use crate::models::settings::ApprovalPassword;
use crate::models::{Branch, User, catalog::Product};
use crate::support::json::PhpJson;
use crate::support::{clock, digest, exceptions, lazy, mixed, php, rate_limiter, shared};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, context};
use crate::{approval_passwords, audit_log};

/// Digits only, so it can be read out over the phone and keyed on a till keypad.
const CODE_LENGTH: usize = 8;

/// Wrong codes a cashier may enter before having to wait.
const MAX_ATTEMPTS: i64 = 6;

const LOCKOUT_SECONDS: i64 = 300;

/// The authorizations that [`generate`] made just now, whose codes [`issued`] shows to whoever made
/// them. PHP asks each model whether it `wasRecentlyCreated`.
#[derive(Debug)]
pub struct Generated(Vec<DiscountAuthorization>);

impl Deref for Generated {
    type Target = [DiscountAuthorization];

    fn deref(&self) -> &Self::Target {
        &self.0
    }
}

/// Makes `quantity` codes, from a form's `quantity`, `max_uses`, `expires_at`, `branch_id`,
/// `user_id`, `product_id` and `reason`.
pub async fn generate(data: &Value) -> laravel::Result<Generated> {
    authorize("create").await?;
    let expires_at = validate(data).await?;

    let current = context::current();
    let branch_id = whole(&data["branch_id"]);
    // Whoever is limited to some branches cannot hand out a code that works at every one of them.
    let allowed = match branch_id {
        None => current.accessible_branch_ids().await?.is_none(),
        Some(id) => current.can_access_branch(id).await?,
    };
    if !allowed {
        return Err(laravel::abort_with(
            403,
            "Choose a branch you have access to for this code.",
        ));
    }

    let reason = mixed::text(&data["reason"]);
    let reason = php::filled(Some(&reason)).then(|| php::trim(&reason));
    let max_uses = u32::try_from(int_or(&data["max_uses"], 1)).unwrap_or(0);
    // PHP counts `range(1, 0)` down: a blank quantity makes two.
    let quantity = match int_or(&data["quantity"], 1) {
        0 => 2,
        quantity => quantity,
    };

    shared::transaction(async |_| {
        let mut generated = Vec::new();
        for _ in 0..quantity {
            let code = new_code().await?;
            let authorization = create!(DiscountAuthorization {
                code: crypt::encrypt_string(&code)?,
                code_hash: hash(&code),
                code_hint: &code[CODE_LENGTH - 3..],
                branch_id,
                user_id: whole(&data["user_id"]),
                product_id: whole(&data["product_id"]),
                max_uses,
                used_count: 0,
                expires_at,
                reason: reason.map(str::to_owned),
            })
            .await?;

            let mut details = audit_context(&authorization).await?;
            details["reason"] = json!(authorization.reason);
            details["expires_at"] = json!(authorization.expires_at.map(clock::format));
            audit_log::record("discount_code.generated", &authorization, details).await?;
            generated.push(authorization);
        }

        Ok(Generated(generated))
    })
    .await
}

/// The code itself, for whoever may see it. `None` when it cannot be read back (the row came from
/// another installation's database).
pub async fn reveal(authorization: &DiscountAuthorization) -> laravel::Result<Option<String>> {
    authorize("reveal").await?;

    let code = read(authorization);
    let details = audit_context(authorization).await?;
    audit_log::record("discount_code.revealed", authorization, details).await?;

    Ok(code.as_deref().map(format))
}

/// The codes just generated, to hand to the person who generated them.
pub fn issued(authorizations: &Generated) -> Vec<String> {
    authorizations
        .iter()
        .filter_map(read)
        .filter(|code| !php::empty(Some(code)))
        .map(|code| format(&code))
        .collect()
}

pub async fn revoke(authorization: &mut DiscountAuthorization, reason: Option<&str>) -> laravel::Result<()> {
    authorize("revoke").await?;

    if authorization.revoked_at.is_some() {
        return Ok(());
    }
    update!(authorization {
        revoked_at: Some(clock::now()),
        revoked_by: context::current().user_id(),
    })
    .await?;

    let mut details = audit_context(authorization).await?;
    details["reason"] = json!(reason);
    audit_log::record("discount_code.revoked", &*authorization, details).await?;

    Ok(())
}

/// The code a cashier entered, if it may be used by them, here, now. `lock` keeps its row locked
/// for [`spend`].
///
/// Every wrong code counts: an eight-digit code is only as good as the number of guesses allowed
/// at it. Fails with a message for the cashier.
pub async fn verify(code: &str, cashier: &User, branch_id: u64, lock: bool) -> laravel::Result<DiscountAuthorization> {
    let key = attempts_key(cashier);
    ensure_not_locked_out(&key).await?;

    let digits = approval_passwords::normalise(code);
    let authorization = if digits.len() == CODE_LENGTH {
        let mut query = in_any_branch()
            .await?
            .filter(DiscountAuthorization::code_hash.eq(hash(&digits)));
        if lock {
            query = query.lock_for_update();
        }
        query.first().await?
    } else {
        None
    };

    let problem = match &authorization {
        None if approval_passwords::any_for(approval_passwords::POS_DISCOUNT).await? => {
            "That is not an approval password or a valid authorization code."
        }
        None => "That discount authorization code is not valid.",
        Some(code) => match code.status() {
            DiscountAuthorization::REVOKED => "That discount authorization code has been cancelled.",
            DiscountAuthorization::USED => "That discount authorization code has already been used.",
            DiscountAuthorization::EXPIRED => "That discount authorization code has expired.",
            _ if code.branch_id.is_some_and(|id| id != branch_id) => {
                "That discount authorization code is for another branch."
            }
            _ if code.user_id.is_some_and(|id| id != cashier.id) => {
                "That discount authorization code is for another cashier."
            }
            _ => "",
        },
    };

    match authorization {
        // A right code does not wipe the wrong ones: checking it spends nothing, so one good code
        // could otherwise buy endless guesses at the rest.
        Some(authorization) if problem.is_empty() => Ok(authorization),
        authorization => {
            rate_limiter::hit(&key, LOCKOUT_SECONDS).await?;
            let details = json!({
                "problem": problem,
                "code_hint": authorization.as_ref().map(|code| &code.code_hint),
            });
            let cashier = Some(cashier.id);
            audit_log::record_with("discount_code.rejected", authorization.as_ref(), details, cashier, None).await?;

            Err(exceptions::runtime(problem))
        }
    }
}

/// Whose approval password (Administration → Approval Passwords) a cashier entered instead of a
/// code, when it may approve a discount; `None` when it is nobody's. A cashier locked out for wrong
/// codes is locked out of this too; a wrong entry is counted when it is then tried as a code
/// ([`verify`]). Fails with a message for the cashier.
pub async fn approver_for(code: &str, cashier: &User) -> laravel::Result<Option<ApprovalPassword>> {
    ensure_not_locked_out(&attempts_key(cashier)).await?;

    approval_passwords::approver_for(approval_passwords::POS_DISCOUNT, code, None).await
}

/// Spends one use on a sale. Call with the row locked ([`verify`] with `lock`), in the transaction
/// that creates the invoice.
///
/// `details` is what it allowed, as shown to a person. With `carried_over`, the sale replaces one
/// that this code already paid for (Exchange / Fix), so no further use is spent.
pub async fn spend(
    authorization: &mut DiscountAuthorization,
    invoice: &Invoice,
    cashier: &User,
    below_limit_total: f64,
    details: &Value,
    carried_over: bool,
) -> laravel::Result<DiscountAuthorizationUse> {
    let below_limit_total = php::round(below_limit_total, 2);
    update!(authorization {
        used_count: authorization.used_count + u32::from(!carried_over),
        last_used_at: Some(clock::now()),
    })
    .await?;

    let spent = create!(DiscountAuthorizationUse {
        discount_authorization_id: authorization.id,
        invoice_id: invoice.id,
        branch_id: invoice.branch_id,
        used_by: Some(cashier.id),
        used_at: Some(clock::now()),
        below_limit_total: php::decimal(below_limit_total)?,
        details: Some(PhpJson(details.clone())),
    })
    .await?;

    let mut context = audit_context(authorization).await?;
    context["invoice"] = json!(invoice.invoice_number);
    context["below_limit_total"] = json!(below_limit_total);
    context["details"] = details.clone();
    context["carried_over"] = json!(carried_over);
    audit_log::record_with("discount_code.used", &*authorization, context, Some(cashier.id), None).await?;

    Ok(spent)
}

/// How a code is shown: "1234 5678".
pub fn format(code: &str) -> String {
    let characters: Vec<char> = code.chars().collect();
    let groups: Vec<String> = characters.chunks(4).map(|group| group.iter().collect()).collect();

    php::trim(&groups.join(" ")).to_owned()
}

fn read(authorization: &DiscountAuthorization) -> Option<String> {
    crypt::decrypt_string(&authorization.code).ok()
}

fn attempts_key(cashier: &User) -> String {
    format!("discount-code:{}:{}", tenant(), cashier.id)
}

async fn ensure_not_locked_out(key: &str) -> laravel::Result<()> {
    if !rate_limiter::too_many_attempts(key, MAX_ATTEMPTS).await? {
        return Ok(());
    }
    let seconds = rate_limiter::available_in(key).await?;
    let minutes = ((seconds + 59) / 60).max(1);

    Err(exceptions::runtime(format!(
        "Too many wrong codes. Try again in {minutes} minute(s)."
    )))
}

/// Keyed with the application key: a copy of the database alone must not be enough to try all the
/// codes there can be against it.
fn hash(code: &str) -> String {
    digest::keyed(&format!("{}|{code}", tenant()))
}

fn tenant() -> String {
    let id = context::current().tenant_id();

    id.map(|id| id.to_string()).unwrap_or_default()
}

async fn new_code() -> laravel::Result<String> {
    loop {
        // Never a leading zero: a till keypad reads what is typed as a number.
        let code = digest::random_int(10_000_000, 99_999_999).to_string();
        let taken = in_any_branch()
            .await?
            .filter(DiscountAuthorization::code_hash.eq(hash(&code)))
            .exists()
            .await?;
        if !taken {
            return Ok(code);
        }
    }
}

async fn in_any_branch() -> laravel::Result<laravel::db::Builder<DiscountAuthorization>> {
    DiscountAuthorization::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await
}

async fn audit_context(authorization: &DiscountAuthorization) -> laravel::Result<Value> {
    let branch: Option<Branch> = lazy::one(authorization.branch.try_loaded(), authorization.branch_id).await?;
    let cashier: Option<User> = lazy::one(authorization.cashier.try_loaded(), authorization.user_id).await?;
    let product: Option<Product> = lazy::one(authorization.product.try_loaded(), authorization.product_id).await?;

    Ok(json!({
        "code_hint": authorization.code_hint,
        "branch": branch.map(|branch| branch.name),
        "cashier": cashier.map(|cashier| cashier.name),
        "product": product.map(|product| product.name),
        "uses": format!("{} of {}", authorization.used_count, authorization.max_uses),
    }))
}

/// `filled($value) ? (int) $value : null`, for an id.
fn whole(value: &Value) -> Option<u64> {
    (!mixed::blank(value)).then(|| u64::try_from(php::int(&mixed::text(value))).unwrap_or(0))
}

/// `(int) ($value ?? $default)`.
fn int_or(value: &Value, default: i64) -> i64 {
    match value {
        Value::Null => default,
        value => php::int(&mixed::text(value)),
    }
}

/// Laravel's checks of what the form gave, and its messages. Returns when the codes expire.
async fn validate(data: &Value) -> laravel::Result<Option<DateTime>> {
    let mut errors = InvalidInput::new();
    // Laravel skips every rule here for a value that is missing, null or blank.
    let given = |field: &str| data.get(field).filter(|value| !mixed::blank(value));

    for (field, name, max) in [("quantity", "quantity", 50), ("max_uses", "max uses", 1000)] {
        let Some(value) = given(field) else {
            continue;
        };
        if !is_integer(value) {
            errors = errors.with(field, format!("The {name} field must be an integer."));
        }
        let size = size_of(value);
        if size < 1.0 {
            errors = errors.with(field, format!("The {name} field must be at least 1."));
        }
        if size > f64::from(max) {
            errors = errors.with(field, format!("The {name} field must not be greater than {max}."));
        }
    }

    let expires_at = given("expires_at").map(moment);
    match expires_at {
        Some(None) => {
            errors = errors
                .with("expires_at", "The expires at field must be a valid date.")
                .with("expires_at", "Choose a time in the future for the code to expire.");
        }
        Some(Some(at)) if at <= clock::now() => {
            errors = errors.with("expires_at", "Choose a time in the future for the code to expire.");
        }
        _ => {}
    }

    for (field, name, table) in [
        ("branch_id", "branch id", None),
        ("user_id", "user id", Some("users")),
        ("product_id", "product id", Some("products")),
    ] {
        let Some(value) = given(field) else {
            continue;
        };
        if !is_integer(value) {
            errors = errors.with(field, format!("The {name} field must be an integer."));
        } else if let Some(table) = table {
            let known = shared::table(table)
                .filter(col("id").eq(php::int(&mixed::text(value))))
                .filter(col("tenant_id").eq(context::current().tenant_id()))
                .exists()
                .await?;
            if !known {
                errors = errors.with(field, format!("The selected {name} is invalid."));
            }
        }
    }

    if let Some(reason) = given("reason") {
        if !reason.is_string() {
            errors = errors.with("reason", "The reason field must be a string.");
        }
        if size_as_text(reason) > 200.0 {
            errors = errors.with("reason", "The reason field must not be greater than 200 characters.");
        }
    }

    if errors.is_empty() {
        Ok(expires_at.flatten())
    } else {
        Err(errors.into())
    }
}

/// `filter_var($value, FILTER_VALIDATE_INT) !== false`.
fn is_integer(value: &Value) -> bool {
    match value {
        Value::Number(number) => !number.is_f64() || number.as_f64().is_some_and(|number| number.fract() == 0.0),
        Value::Bool(value) => *value,
        Value::String(text) => {
            let text = php::trim(text);
            let digits = text.strip_prefix(['-', '+']).unwrap_or(text);
            let plain = digits == "0" || !digits.starts_with('0');

            plain && digits.bytes().all(|byte| byte.is_ascii_digit()) && text.parse::<i64>().is_ok()
        }
        _ => false,
    }
}

/// What Laravel's `min` and `max` measure of a field with an `integer` rule: the number, or how
/// long something else is.
fn size_of(value: &Value) -> f64 {
    mixed::numeric(value).unwrap_or_else(|| size_as_text(value))
}

fn size_as_text(value: &Value) -> f64 {
    match value {
        Value::Array(items) => items.len() as f64,
        Value::Object(map) => map.len() as f64,
        value => mixed::text(value).chars().count() as f64,
    }
}

/// A date and time as the form's picker writes it.
fn moment(value: &Value) -> Option<DateTime> {
    value.as_str()?.trim().parse().ok()
}

/// `abort_unless(.., 403)`.
async fn authorize(action: &str) -> laravel::Result<()> {
    let allowed = match context::current().user() {
        Some(user) => {
            let permission = format!("{}.{action}", DiscountAuthorization::MODULE);
            user.has_permission_to(&permission).await?
        }
        None => false,
    };

    laravel::abort_unless(allowed, 403)
}
