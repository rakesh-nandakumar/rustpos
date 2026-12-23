//! `App\Services\ApprovalPasswords` (Administration → Approval Passwords): each user's own
//! passwords, entered to approve a step someone may not take alone. Whoever's password is entered
//! is recorded as the approver.
//!
//! Each password has a category, which decides what it approves: Administrator approves anything
//! that asks for a password, and any other category only the places (purposes) listed for it.
//!
//! [`purposes`] lists the places that ask for a password. To add one, add it there and to the
//! categories that should approve it, and call [`approver_for`] where the password is entered.
//!
//! A password is digits only, so it can be keyed on a till's number pad. It is kept as a keyed hash
//! of the workspace and the password, so it can be looked up to find whose it is, by both apps. It
//! must be unique within a category, but may be used again in another. Changing `APP_KEY` leaves
//! every password unusable: set them again.

use laravel::db::{Builder, col, values};
use laravel::model::{create, update};
use serde_json::{Value, json};

use super::{audit_log, pos_settings};
use crate::models::User;
use crate::models::sales::Till;
use crate::models::settings::ApprovalPassword;
use crate::support::{clock, digest, exceptions, lazy, mixed, php, shared};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, context, stamps};

pub const MODULE: &str = "approval_passwords";
pub const MIN_LENGTH: usize = 4;
pub const MAX_LENGTH: usize = 4;

// ── Categories ──────────────────────────────────────────────────────────

pub const ADMINISTRATOR: &str = "administrator";
pub const DISCOUNT: &str = "discount";
pub const PRICE_CHANGE: &str = "price_change";
pub const RETURN_APPROVAL: &str = "return";
pub const TILL_MANAGEMENT: &str = "till_management";

// ── Places that ask for a password ──────────────────────────────────────

/// At the till: giving more than an item's Max. Cashier Discount, below the Cashier Discount Limit
/// (never below the Minimum Selling Price). A discount authorization code does the same.
pub const POS_DISCOUNT: &str = "pos_discount";

/// At the till: changing a product line's unit price.
pub const POS_PRICE_CHANGE: &str = "pos_price_change";

/// At the till: approving a return. Administrator passwords also cover it.
pub const POS_RETURN: &str = "pos_return";

/// At the till: giving the part of an exchange's return amount that the replacement goods do not
/// cover back in cash.
pub const POS_EXCHANGE_CASH_BACK: &str = "pos_exchange_cash_back";

/// At the till: deleting a held sale for good. Only Administrator passwords approve it.
pub const POS_HELD_SALE_DELETE: &str = "pos_held_sale_delete";

/// Opening or closing a till session.
pub const POS_TILL_MANAGEMENT: &str = "pos_till_management";

/// At the till: creating a new product from the POS screen. It needs an Administrator password.
pub const POS_QUICK_PRODUCT: &str = "pos_quick_product";

/// At the till: cash withdrawal from an assigned till.
pub const POS_CASH_OUT: &str = "pos_cash_out";

/// At the till: stock withdrawal from an assigned till.
pub const POS_STOCK_WITHDRAWAL: &str = "pos_stock_withdrawal";

/// At the till: issuing a new voucher on the spot, which the sale on screen uses at once. It needs
/// an Administrator password.
pub const POS_VOUCHER_ISSUE: &str = "pos_voucher_issue";

/// At the till: cashing a voucher out, such as a government school voucher bought back less
/// commission, paid from the drawer. It needs an Administrator password.
pub const POS_VOUCHER_ENCASH: &str = "pos_voucher_encash";

/// In GRN: editing cost price and selling price. It needs an Administrator password.
pub const GRN_PRICE_EDIT: &str = "grn_price_edit";

/// What a category's passwords approve.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Category {
    pub key: &'static str,
    pub label: &'static str,
    pub description: &'static str,
    /// `None`: everything.
    pub purposes: Option<&'static [&'static str]>,
    /// What Administrator passwords cannot approve.
    pub exclusive_purposes: &'static [&'static str],
}

/// Each purpose, and what it is.
pub fn purposes() -> &'static [(&'static str, &'static str)] {
    &[
        (POS_DISCOUNT, "Discounts beyond the cashier limit at the till"),
        (POS_PRICE_CHANGE, "Changing a unit price at the till"),
        (POS_RETURN, "Returns at the till"),
        (POS_EXCHANGE_CASH_BACK, "Cash back on an exchange at the till"),
        (POS_TILL_MANAGEMENT, "Opening or closing a till"),
        (POS_HELD_SALE_DELETE, "Deleting a held sale at the till"),
        (POS_QUICK_PRODUCT, "Quick product creation at the till"),
        (POS_CASH_OUT, "Cash withdrawal at the till"),
        (POS_STOCK_WITHDRAWAL, "Stock withdrawal at the till"),
        (POS_VOUCHER_ISSUE, "Issuing a voucher at the till"),
        (POS_VOUCHER_ENCASH, "Cashing out a voucher at the till"),
        (GRN_PRICE_EDIT, "Editing cost price and selling price in GRN"),
    ]
}

pub fn categories() -> &'static [Category] {
    &[
        Category {
            key: ADMINISTRATOR,
            label: "Administrator",
            description: "Approves anything that asks for a password, except exclusive categories.",
            purposes: None,
            exclusive_purposes: &[],
        },
        Category {
            key: DISCOUNT,
            label: "Discount approval",
            description: "Approves giving more than an item's Max. Cashier Discount at the till, never below the \
                          Minimum Selling Price.",
            purposes: Some(&[POS_DISCOUNT]),
            exclusive_purposes: &[],
        },
        Category {
            key: PRICE_CHANGE,
            label: "Price change approval",
            description: "Approves changing a product unit price at the till.",
            purposes: Some(&[POS_PRICE_CHANGE]),
            exclusive_purposes: &[],
        },
        Category {
            key: RETURN_APPROVAL,
            label: "Return approval",
            description: "Approves taking returns at the till, and cash back on an exchange.",
            purposes: Some(&[POS_RETURN, POS_EXCHANGE_CASH_BACK]),
            exclusive_purposes: &[],
        },
        Category {
            key: TILL_MANAGEMENT,
            label: "Till management",
            description: "Approves opening or closing assigned tills, and cash or stock withdrawals. Administrator \
                          passwords cannot open or close tills.",
            purposes: Some(&[POS_TILL_MANAGEMENT, POS_CASH_OUT, POS_STOCK_WITHDRAWAL]),
            exclusive_purposes: &[POS_TILL_MANAGEMENT],
        },
    ]
}

fn category(key: &str) -> Option<&'static Category> {
    categories().iter().find(|category| category.key == key)
}

/// The category's name, or the text itself for a category that no longer exists.
pub fn category_label(key: &str) -> &str {
    category(key).map_or(key, |category| category.label)
}

pub fn purpose_label(purpose: &str) -> &str {
    let known = purposes().iter().find(|(known, _)| *known == purpose);

    known.map_or(purpose, |(_, label)| label)
}

/// Whether a category's passwords approve `purpose`.
pub fn covers(key: &str, purpose: &str) -> bool {
    let Some(category) = category(key) else {
        return false;
    };
    // An Administrator password cannot approve what another category keeps to itself.
    if key == ADMINISTRATOR {
        return !categories()
            .iter()
            .any(|other| other.exclusive_purposes.contains(&purpose));
    }

    category.purposes.is_none_or(|purposes| purposes.contains(&purpose))
}

/// What a category approves, for a person to read.
pub fn works_for(key: &str) -> String {
    match category(key).map(|category| category.purposes) {
        None => String::new(),
        Some(None) => "Everything".to_owned(),
        Some(Some(purposes)) => {
            let labels: Vec<&str> = purposes.iter().map(|purpose| purpose_label(purpose)).collect();

            labels.join(", ")
        }
    }
}

/// Whether this business uses approval passwords at all (Master Control → POS → "Approval
/// passwords"). When off, no password is asked for or accepted anywhere, and the till and GRNs work
/// as they always did.
pub async fn enabled() -> laravel::Result<bool> {
    pos_settings::approval_passwords_enabled().await
}

/// The active tills that the signed-in user may use, by name.
pub async fn available_active_tills() -> laravel::Result<Vec<Till>> {
    let tills = Till::scoped()
        .await?
        .filter(Till::is_active.eq(true))
        .order_by(Till::name);

    context::current()
        .restrict_to_accessible_tills(tills, "tills.id")
        .await?
        .get()
        .await
}

async fn available_active_till_ids() -> laravel::Result<Vec<u64>> {
    Ok(available_active_tills().await?.iter().map(|till| till.id).collect())
}

/// Whether anyone could approve `purpose` with a password.
pub async fn any_for(purpose: &str) -> laravel::Result<bool> {
    if !enabled().await? {
        return Ok(false);
    }
    let covering = categories()
        .iter()
        .map(|category| category.key)
        .filter(|key| covers(key, purpose))
        .map(str::to_owned);

    usable()
        .await?
        .filter(ApprovalPassword::category.is_in(covering))
        .exists()
        .await
}

/// The passwords whose holder is still an active user.
async fn usable() -> laravel::Result<Builder<ApprovalPassword>> {
    let active = User::visible().await? & User::status.eq(User::STATUS_ACTIVE);

    Ok(ApprovalPassword::scoped()
        .await?
        .has_where(ApprovalPassword::user, active))
}

/// Whether `user` (the signed-in user by default) is asked for a password before `purpose`.
///
/// Only where the business uses approval passwords, and never for whoever manages them: they are
/// the approvers.
pub async fn asks(_purpose: &str, user: Option<&User>) -> laravel::Result<bool> {
    if !enabled().await? {
        return Ok(false);
    }
    let signed_in = context::current().user();

    match user.or(signed_in.as_deref()) {
        Some(user) => Ok(!manages_passwords(user).await?),
        None => Ok(true),
    }
}

/// Whether `user` holds any of the approval passwords permissions, and so approves rather than
/// asks.
pub async fn manages_passwords(user: &User) -> laravel::Result<bool> {
    let permissions = ["access", "create", "edit", "delete"].map(|action| format!("{MODULE}.{action}"));

    user.has_any_permission(&permissions.each_ref().map(String::as_str))
        .await
}

/// Whose password `input` is, when it may approve `purpose`. `None` when it is nobody's (or its
/// holder is no longer an active user), and always while the business does not use approval
/// passwords.
///
/// Fails with a message for the cashier when it is someone's password but not for this.
pub async fn approver_for(
    purpose: &str,
    input: &str,
    till_id: Option<u64>,
) -> laravel::Result<Option<ApprovalPassword>> {
    let digits = normalise(input);
    if digits.len() != MAX_LENGTH || !enabled().await? {
        return Ok(None);
    }
    if let Some(till_id) = till_id
        && !available_active_till_ids().await?.contains(&till_id)
    {
        return Err(exceptions::runtime(
            "That till is not active or available to this user.",
        ));
    }

    let mut matches = usable()
        .await?
        .with(ApprovalPassword::user)
        .filter(ApprovalPassword::password_hash.eq(hash(&digits)))
        .get()
        .await?;

    // A category's own password wins over an Administrator password with the same digits, so the
    // audit log names the narrower one, which the approver meant to use here.
    matches.sort_by_key(|password| password.category == ADMINISTRATOR);
    let mut unassigned = false;
    for (index, password) in matches.iter().enumerate() {
        if !covers(&password.category, purpose) {
            continue;
        }
        let assigned = match till_id {
            None => true,
            Some(till_id) => {
                let tills = tills_of(password, Without::default()).await?;
                tills.filter(Till::id.eq(till_id)).exists().await?
            }
        };
        if assigned {
            return Ok(Some(matches.swap_remove(index)));
        }
        unassigned = true;
    }
    if unassigned {
        return Err(exceptions::runtime("That password is not assigned to this till."));
    }

    let wrong = matches
        .iter()
        .find(|password| password.category == ADMINISTRATOR)
        .or(matches.first());

    match wrong {
        None => Ok(None),
        Some(password) => Err(exceptions::runtime(format!(
            "That password cannot approve this. It is a {} password.",
            password.category_label()
        ))),
    }
}

/// Gives a user a password, from a form's `user_id`, `category`, `password` and `till_ids`. Without
/// `till_ids` it works on every till that the signed-in user may use.
pub async fn create(data: &Value) -> laravel::Result<ApprovalPassword> {
    authorize("create").await?;

    let category = mixed::text(&data["category"]);
    let user_id = u64::try_from(php::int(&mixed::text(&data["user_id"]))).unwrap_or(0);
    let user = User::scoped().await?.find(user_id).await?;
    let Some(user) = user.filter(User::is_active) else {
        return Err(exceptions::invalid("user_id", "Choose an active user."));
    };
    if self::category(&category).is_none() {
        return Err(exceptions::invalid("category", "Choose a category."));
    }
    let taken = ApprovalPassword::scoped()
        .await?
        .filter(ApprovalPassword::user_id.eq(user.id))
        .filter(ApprovalPassword::category.eq(&category))
        .exists()
        .await?;
    if taken {
        return Err(exceptions::invalid(
            "category",
            format!(
                "{} already has a {} password. Change that one instead.",
                user.name,
                category_label(&category)
            ),
        ));
    }

    let till_ids = match data.get("till_ids") {
        Some(till_ids) => validated_active_till_ids(till_ids).await?,
        None => available_active_till_ids().await?,
    };
    let password = shared::transaction(async |_| {
        let password = create!(ApprovalPassword {
            user_id: user.id,
            category: &category,
            password_hash: unique_hash(&mixed::text(&data["password"]), &category, None).await?,
            set_by: context::current().user_id(),
        })
        .await?;
        sync_tills(&password, &till_ids).await?;

        Ok(password)
    })
    .await?;

    let details = audit_context(&password).await?;
    audit_log::record("approval_password.created", &password, details).await?;

    Ok(password)
}

/// Sets the tills that a password works on. The tills that the signed-in user can't see stay.
pub async fn set_tills(password: &ApprovalPassword, till_ids: &Value) -> laravel::Result<()> {
    authorize("edit").await?;

    let mut till_ids = validated_active_till_ids(till_ids).await?;
    let any_branch = Without {
        branch: true,
        ..Without::default()
    };
    let hidden: Vec<u64> = tills_of(password, any_branch)
        .await?
        .filter(Till::id.is_not_in(available_active_till_ids().await?))
        .pluck(Till::id)
        .await?;
    for id in hidden {
        if !till_ids.contains(&id) {
            till_ids.push(id);
        }
    }
    shared::transaction(async |_| sync_tills(password, &till_ids).await).await?;

    let mut details = audit_context(password).await?;
    let tills: Vec<String> = tills_of(password, Without::default()).await?.pluck(Till::name).await?;
    details["tills"] = json!(tills);
    audit_log::record("approval_password.tills_changed", password, details).await?;

    Ok(())
}

pub async fn change_password(password: &mut ApprovalPassword, new: &str) -> laravel::Result<()> {
    authorize("edit").await?;

    let hash = unique_hash(new, &password.category, Some(password.id)).await?;
    update!(password {
        password_hash: hash,
        set_by: context::current().user_id(),
    })
    .await?;

    let details = audit_context(password).await?;
    audit_log::record("approval_password.changed", &*password, details).await?;

    Ok(())
}

pub async fn remove(password: &ApprovalPassword) -> laravel::Result<()> {
    authorize("delete").await?;

    let details = audit_context(password).await?;
    ApprovalPassword::scoped()
        .await?
        .filter(ApprovalPassword::id.eq(password.id))
        .delete()
        .await?;
    audit_log::record("approval_password.removed", password, details).await?;

    Ok(())
}

/// Records that a password approved something just now.
pub async fn mark_used(password: &mut ApprovalPassword) -> laravel::Result<()> {
    let now = clock::now();
    if password.last_used_at == Some(now) {
        return Ok(());
    }

    shared::table("approval_passwords")
        .filter(col("id").eq(password.id))
        .update(stamps::touch(values! { last_used_at: now }))
        .await?;
    password.last_used_at = Some(now);
    password.updated_at = Some(now);

    Ok(())
}

/// What an audit entry says about a password: whose it is, and its category.
pub async fn audit_context(password: &ApprovalPassword) -> laravel::Result<Value> {
    let holder = lazy::one_with_trashed(password.user.try_loaded(), password.user_id).await?;

    Ok(json!({
        "holder": holder.map(|user| user.name),
        "holder_id": password.user_id,
        "category": password.category_label(),
    }))
}

/// The digits of what was typed.
pub fn normalise(input: &str) -> String {
    input.chars().filter(char::is_ascii_digit).collect()
}

/// The hash to store for a new password, once it is known to be free in its category.
async fn unique_hash(password: &str, category: &str, ignore_id: Option<u64>) -> laravel::Result<String> {
    let password = php::trim(password);
    let digits = password.bytes().all(|byte| byte.is_ascii_digit());
    if !digits || !(MIN_LENGTH..=MAX_LENGTH).contains(&password.len()) {
        let length = if MIN_LENGTH == MAX_LENGTH {
            format!("{MAX_LENGTH} digits")
        } else {
            format!("{MIN_LENGTH} to {MAX_LENGTH} digits")
        };

        return Err(exceptions::invalid(
            "password",
            format!("The password must be {length}, so it can be keyed on the till."),
        ));
    }

    let hash = hash(password);
    // A password names one person within its category. The same digits may name someone else, or
    // the same person, in another category.
    let mut same = ApprovalPassword::scoped()
        .await?
        .filter(ApprovalPassword::category.eq(category))
        .filter(ApprovalPassword::password_hash.eq(&hash));
    if let Some(id) = ignore_id {
        same = same.filter(ApprovalPassword::id.ne(id));
    }
    if same.exists().await? {
        return Err(exceptions::invalid(
            "password",
            "That password cannot be used. Choose another.",
        ));
    }

    Ok(hash)
}

/// Keyed with the application key: a copy of the database alone must not be enough to try every
/// password against it.
fn hash(digits: &str) -> String {
    let tenant_id = context::current().tenant_id();
    let tenant_id = tenant_id.map(|id| id.to_string()).unwrap_or_default();

    digest::keyed(&format!("approval|{tenant_id}|{digits}"))
}

async fn validated_active_till_ids(till_ids: &Value) -> laravel::Result<Vec<u64>> {
    let unknown = || exceptions::invalid("till_ids", "Choose active tills.");
    let given: Vec<&Value> = match till_ids {
        Value::Array(items) => items.iter().collect(),
        Value::Object(map) => map.values().collect(),
        _ => return Err(unknown()),
    };

    let mut ids = Vec::new();
    for id in given {
        // An id that is no till's, such as -1, becomes 0, which is nobody's either.
        let id = match id {
            Value::Number(number) if !number.is_f64() => number.as_u64().unwrap_or(0),
            Value::String(text) if !text.is_empty() && text.bytes().all(|byte| byte.is_ascii_digit()) => {
                text.parse().unwrap_or(0)
            }
            _ => return Err(unknown()),
        };
        if !ids.contains(&id) {
            ids.push(id);
        }
    }

    let available = available_active_till_ids().await?;
    if ids.iter().any(|id| !available.contains(id)) {
        return Err(exceptions::invalid(
            "till_ids",
            "Choose only active tills available to you.",
        ));
    }

    Ok(ids)
}

/// `$password->tills()`.
async fn tills_of(password: &ApprovalPassword, without: Without) -> laravel::Result<Builder<Till>> {
    Ok(Till::scoped_without(without)
        .await?
        .join(
            "approval_password_tills",
            col("tills.id").eq(col("approval_password_tills.till_id")),
        )
        .filter(col("approval_password_tills.approval_password_id").eq(password.id))
        .filter(col("approval_password_tills.tenant_id").eq(context::current().tenant_id())))
}

/// `$password->tills()->syncWithPivotValues($tillIds, ['tenant_id' => ..])`: a till that the
/// password already works on is stamped as updated.
async fn sync_tills(password: &ApprovalPassword, till_ids: &[u64]) -> laravel::Result<()> {
    let tenant_id = context::current().tenant_id();
    let links = || {
        shared::table("approval_password_tills")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("approval_password_id").eq(password.id))
    };
    let current: Vec<u64> = links().pluck("till_id").await?;
    let dropped: Vec<u64> = current.iter().copied().filter(|id| !till_ids.contains(id)).collect();
    if !dropped.is_empty() {
        links().filter(col("till_id").is_in(dropped)).delete().await?;
    }

    let now = clock::now();
    for till_id in till_ids {
        if current.contains(till_id) {
            links()
                .filter(col("till_id").eq(*till_id))
                .update(values! { updated_at: now })
                .await?;
        } else {
            shared::table("approval_password_tills")
                .insert(values! {
                    tenant_id: tenant_id,
                    approval_password_id: password.id,
                    till_id: *till_id,
                    created_at: now,
                    updated_at: now,
                })
                .await?;
        }
    }

    Ok(())
}

/// `abort_unless(.., 403)`.
async fn authorize(action: &str) -> laravel::Result<()> {
    let allowed = match context::current().user() {
        Some(user) => user.has_permission_to(&format!("{MODULE}.{action}")).await?,
        None => false,
    };

    laravel::abort_unless(allowed, 403)
}
