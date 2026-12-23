//! `App\Services\VoucherService`: every check of a voucher, what it takes off, and what is
//! written when it's sold, spent, given back or cashed out.

use std::cmp::Ordering;

use laravel::db::values;
use laravel::model::{create, update};
use laravel::numeric::Decimal;
use laravel::str;
use laravel::time::civil::{Date, DateTime};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::models::lookups::{DiscountType, Status, VoucherType};
use crate::models::sales::{CashMovement, Invoice, PosSession};
use crate::models::vouchers::{Voucher, VoucherEncashment, VoucherRedemption};
use crate::support::{clock, exceptions, lazy, mixed, php, shared, text};
use crate::tenancy::scope::Without;
use crate::tenancy::{Scoped, context, stamps};
use crate::{audit_log, cash_movement_service, pos_session_service, pos_settings, till_cash};

/// The most vouchers that one bulk run may create.
pub const BULK_LIMIT: i64 = 10_000;

/// The characters that a voucher code may use.
pub const CODE_PATTERN: &str = r"^[A-Za-z0-9\-_\/]+$";

/// What a new voucher, or every voucher of a bulk run, carries. A field that PHP's callers leave
/// out has the column's default.
#[derive(Clone, Debug, Serialize, Deserialize)]
#[serde(default)]
pub struct VoucherAttributes {
    /// For [`generate`]: the code that an operator typed, or that is printed on the voucher.
    pub code: Option<String>,
    pub name: String,
    pub voucher_type_id: u64,
    pub discount_type_id: Option<u64>,
    pub discount_value: Option<f64>,
    pub initial_balance: Option<f64>,
    /// For [`generate`]. A bulk run starts with the whole initial balance.
    pub remaining_balance: Option<f64>,
    pub minimum_purchase: Option<f64>,
    pub maximum_discount: Option<f64>,
    pub usage_limit: Option<u32>,
    pub is_partial_redemption: bool,
    pub is_stackable: bool,
    pub is_active: bool,
    /// For [`generate`].
    pub customer_id: Option<u64>,
    pub branch_id: Option<u64>,
    pub valid_from: Option<DateTime>,
    pub valid_until: Option<DateTime>,
    pub notes: Option<String>,
    /// For [`generate`]: the signed-in user, when it's `None`.
    pub created_by: Option<u64>,
}

impl Default for VoucherAttributes {
    fn default() -> Self {
        Self {
            code: None,
            name: String::new(),
            voucher_type_id: 0,
            discount_type_id: None,
            discount_value: None,
            initial_balance: None,
            remaining_balance: None,
            minimum_purchase: None,
            maximum_discount: None,
            usage_limit: None,
            is_partial_redemption: false,
            is_stackable: false,
            is_active: true,
            customer_id: None,
            branch_id: None,
            valid_from: None,
            valid_until: None,
            notes: None,
            created_by: None,
        }
    }
}

/// What [`bulk_create`] made.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct BulkCreated {
    pub count: i64,
    pub first: String,
    pub last: String,
    pub batch: String,
    pub not_issued: bool,
}

/// What a gift voucher is issued with.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct GiftTerms {
    pub balance_based: bool,
    pub value: Option<f64>,
    pub discount_type: Option<String>,
    pub maximum_discount: Option<f64>,
    pub minimum_purchase: Option<f64>,
    /// `Y-m-d`.
    pub valid_until: Option<String>,
}

/// What cashing a voucher out pays.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct EncashQuote {
    pub face_value: f64,
    pub commission: f64,
    pub payout: f64,
    pub commission_type: Option<String>,
    pub commission_rate: f64,
    pub commission_label: String,
}

/// Finds the voucher with this code and checks that it can be used right now. Each reason why it
/// can't has its own message for the operator.
pub async fn validate(
    code: &str,
    customer_id: Option<u64>,
    branch_id: Option<u64>,
    cart_total: f64,
) -> laravel::Result<Voucher> {
    if !pos_settings::vouchers_enabled().await? {
        return refuse("Vouchers are disabled for this workspace.");
    }

    let voucher = Voucher::scoped()
        .await?
        .with(Voucher::r#type)
        .with(Voucher::status)
        .filter(text::eq("vouchers.code", code)?)
        .first()
        .await?;
    let Some(voucher) = voucher else {
        return refuse(format!("Voucher code '{code}' was not found."));
    };
    if !voucher.is_usable().await? {
        // A voucher that was switched off must not read as "Active" just because its status is
        // the active one.
        if !voucher.is_active {
            return refuse(format!("Voucher '{code}' is inactive."));
        }
        let status = voucher.current_status().await?;

        return refuse(match status.as_ref().map(|status| status.code.as_str()) {
            Some(Status::VOUCHER_NOT_ISSUED) => {
                format!("Gift voucher '{code}' has not been issued yet. Sell it at the till first.")
            }
            Some(Status::VOUCHER_REDEEMED) => {
                format!("Gift voucher '{code}' has already been redeemed and cannot be used again.")
            }
            _ => format!("Voucher '{code}' is {}.", name_of(status.as_ref())),
        });
    }

    let now = clock::now();
    if voucher.valid_from.is_some_and(|from| now < from) {
        return refuse(format!("Voucher '{code}' is not valid yet."));
    }
    if voucher.valid_until.is_some_and(|until| now > until) {
        return refuse(format!("Voucher '{code}' has expired."));
    }
    if is_used_up(&voucher) {
        return refuse(format!("Voucher '{code}' has reached its usage limit."));
    }
    if voucher.is_balance_based().await? && remaining(&voucher) <= 0.0 {
        return refuse(format!("Voucher '{code}' has no remaining balance."));
    }
    if voucher.customer_id.is_some() && voucher.customer_id != customer_id {
        return refuse(format!("Voucher '{code}' is not valid for this customer."));
    }
    if voucher.branch_id.is_some() && voucher.branch_id != branch_id {
        return refuse(format!("Voucher '{code}' is not valid at this branch."));
    }
    if cart_total < php::float(voucher.minimum_purchase.clone()) {
        return refuse(format!(
            "Voucher '{code}' requires a minimum purchase of {}.",
            voucher.minimum_purchase.round(2)
        ));
    }

    Ok(voucher)
}

/// What this voucher would take off the given eligible amount.
pub async fn compute_discount(voucher: &Voucher, eligible_amount: f64) -> laravel::Result<f64> {
    if voucher.is_balance_based().await? {
        return Ok(remaining(voucher).min(eligible_amount));
    }

    let value = php::float(voucher.discount_value.clone());
    let kind = voucher.discount_kind().await?;
    let mut amount = if kind.is_some_and(|kind| kind.code == DiscountType::PERCENTAGE) {
        eligible_amount * (value / 100.0)
    } else {
        value
    };
    if let Some(maximum) = voucher.maximum_discount.clone() {
        amount = amount.min(php::float(maximum));
    }

    Ok(php::round(amount.min(eligible_amount), 2))
}

/// Spends a voucher on an invoice: lowers its balance or counts the use, writes the redemption,
/// and marks the voucher exhausted when it's spent or its limit is reached.
pub async fn apply(voucher: &mut Voucher, invoice: &Invoice, amount: f64) -> laravel::Result<VoucherRedemption> {
    shared::transaction(async |_| {
        let balance_before = voucher.remaining_balance.clone();
        let mut balance_after = None;
        let used_count = voucher.used_count + 1;

        let exhausted = if voucher.is_balance_based().await? {
            let after = php::round(remaining(voucher) - amount, 2);
            balance_after = Some(after);
            update!(voucher {
                remaining_balance: money(after.max(0.0))?,
                used_count,
            })
            .await?;

            after <= 0.001
        } else {
            update!(voucher { used_count }).await?;

            voucher.usage_limit.is_some_and(|limit| used_count >= limit)
        };

        // A gift voucher is spent once: what the bill didn't use of it isn't kept for another.
        if voucher.voucher_type().await?.is_some_and(|kind| kind.is_gift()) {
            update!(voucher {
                status_id: status_id(Status::VOUCHER_REDEEMED).await?,
            })
            .await?;
        } else if exhausted {
            update!(voucher {
                status_id: status_id(Status::VOUCHER_EXHAUSTED).await?,
            })
            .await?;
        }

        let redemption = create!(VoucherRedemption {
            voucher_id: voucher.id,
            invoice_id: invoice.id,
            customer_id: invoice.customer_id,
            redeemed_amount: money(amount)?,
            balance_before,
            balance_after: balance_after.map(money).transpose()?,
            redeemed_by: context::current().user_id(),
            redeemed_at: clock::now(),
        })
        .await?;

        audit_log::record(
            "voucher.redeemed",
            &*voucher,
            json!({
                "code": voucher.code,
                "invoice": invoice.invoice_number,
                "amount": php::float_to_string(amount),
            }),
        )
        .await?;

        Ok(redemption)
    })
    .await
}

/// Takes a redemption back: the voucher gets its balance and its use again, and is active again
/// if that had ended it.
pub async fn reverse(redemption: &mut VoucherRedemption, reason: &str) -> laravel::Result<()> {
    if redemption.is_reversed {
        return Ok(());
    }

    shared::transaction(async |_| {
        let voucher = lazy::one(redemption.voucher.try_loaded(), redemption.voucher_id).await?;
        let mut voucher = voucher
            .ok_or_else(|| exceptions::exception("Error", "Call to a member function isBalanceBased() on null"))?;

        if voucher.is_balance_based().await? {
            let balance = remaining(&voucher) + php::float(redemption.redeemed_amount.clone());
            update!(voucher {
                remaining_balance: money(balance)?,
            })
            .await?;
        }
        update!(voucher {
            used_count: voucher.used_count.saturating_sub(1),
        })
        .await?;

        let status = voucher.current_status().await?;
        if status.is_some_and(|status| [Status::VOUCHER_EXHAUSTED, Status::VOUCHER_REDEEMED].contains(&&*status.code)) {
            update!(voucher {
                status_id: status_id(Status::VOUCHER_ACTIVE).await?,
            })
            .await?;
        }

        update!(redemption {
            is_reversed: true,
            reversed_at: clock::now(),
            reversed_by: context::current().user_id(),
            reverse_reason: reason,
        })
        .await?;

        audit_log::record("voucher.redemption_reversed", &voucher, json!({ "reason": reason })).await?;

        Ok(())
    })
    .await
}

/// Creates a voucher, with the given code or else a random one that no other voucher has.
pub async fn generate(attributes: &VoucherAttributes) -> laravel::Result<Voucher> {
    let code = attributes.code.clone().filter(|code| php::filled(Some(code)));
    let random = loop {
        let code = format!("V-{}", str::random(8).to_uppercase());
        if !code_exists(&code, None).await? {
            break code;
        }
    };

    let voucher = create!(Voucher {
        code: code.unwrap_or(random),
        name: attributes.name.clone(),
        voucher_type_id: attributes.voucher_type_id,
        discount_type_id: attributes.discount_type_id,
        discount_value: money(attributes.discount_value.unwrap_or_default())?,
        initial_balance: attributes.initial_balance.map(money).transpose()?,
        remaining_balance: attributes.remaining_balance.map(money).transpose()?,
        minimum_purchase: money(attributes.minimum_purchase.unwrap_or_default())?,
        maximum_discount: attributes.maximum_discount.map(money).transpose()?,
        usage_limit: attributes.usage_limit,
        is_partial_redemption: attributes.is_partial_redemption,
        is_stackable: attributes.is_stackable,
        is_active: attributes.is_active,
        customer_id: attributes.customer_id,
        branch_id: attributes.branch_id,
        valid_from: attributes.valid_from,
        valid_until: attributes.valid_until,
        status_id: status_id(Status::VOUCHER_ACTIVE).await?,
        notes: attributes.notes.clone(),
        created_by: attributes.created_by,
    })
    .await?;

    audit_log::record("voucher.generated", &voucher, json!({ "code": voucher.code })).await?;

    Ok(voucher)
}

/// A code as it's stored and looked up: trimmed, in upper case, and `None` when blank.
pub fn normalise_code(code: Option<&str>) -> Option<String> {
    Some(php::trim(code.unwrap_or_default()).to_uppercase()).filter(|code| !code.is_empty())
}

/// Whether a voucher of this business already uses the code. Codes are unique per business, so
/// other branches' vouchers and deleted ones count too.
pub async fn code_exists(code: &str, ignore_id: Option<u64>) -> laravel::Result<bool> {
    let mut query = any_voucher().await?.filter(text::eq("vouchers.code", code)?);
    if let Some(id) = ignore_id.filter(|id| *id != 0) {
        query = query.filter(Voucher::id.ne(id));
    }

    query.exists().await
}

/// The codes of a run: the prefix and each number from `from` to `to`, padded with zeros to
/// `digits`. SV with 6000 to 6002 gives SV6000, SV6001, SV6002; with 6 digits SV006000, ...
pub fn range_codes(prefix: &str, from: i64, to: i64, digits: Option<i64>) -> Vec<String> {
    let prefix = normalise_code(Some(prefix)).unwrap_or_default();
    let width = digits
        .and_then(|digits| usize::try_from(digits).ok())
        .unwrap_or_default();

    (from..=to)
        .map(|number| format!("{prefix}{:0>width$}", number.to_string()))
        .collect()
}

/// Creates one voucher for each code of a run, all alike: a printed book of vouchers numbered
/// SV6000 to SV8000 is saved in one go. When any code is already used, nothing is created.
pub async fn bulk_create(
    attributes: &VoucherAttributes,
    prefix: &str,
    from: i64,
    to: i64,
    digits: Option<i64>,
    batch_reference: Option<&str>,
) -> laravel::Result<BulkCreated> {
    let prefix = normalise_code(Some(prefix)).unwrap_or_default();
    if !prefix.chars().all(|c| c.is_ascii_alphanumeric() || "-_/".contains(c)) {
        return refuse("The prefix may only use letters, numbers, -, _ and /.");
    }
    if from < 0 || to < from {
        return refuse("The last number must not be lower than the first.");
    }
    if to - from >= BULK_LIMIT {
        return refuse(format!(
            "At most {} vouchers can be created at a time. Split the range.",
            php::number_format(BULK_LIMIT as f64, 0)
        ));
    }

    let codes = range_codes(&prefix, from, to, digits);
    if codes.iter().any(|code| code.len() > 50) {
        return refuse("Voucher codes can be at most 50 characters long.");
    }

    let mut taken = Vec::new();
    for chunk in codes.chunks(500) {
        let used = any_voucher().await?.filter(text::is_in("vouchers.code", chunk)?);
        taken.extend(used.pluck(Voucher::code).await?);
    }
    if !taken.is_empty() {
        taken.sort_by(|a, b| compare(a, b));

        return refuse(match &taken[..] {
            [code] => format!("The code {code} is already used by another voucher. Nothing was created."),
            taken => format!(
                "{} of these codes are already used ({}{}). Nothing was created.",
                php::number_format(taken.len() as f64, 0),
                taken[..taken.len().min(5)].join(", "),
                if taken.len() > 5 { ", …" } else { "" }
            ),
        });
    }

    let (first, last) = (codes[0].clone(), codes[codes.len() - 1].clone());
    let batch = match php::trim(batch_reference.unwrap_or_default()) {
        batch if !php::empty(Some(batch)) => batch.to_owned(),
        _ if first == last => first.clone(),
        _ => format!("{first}-{last}"),
    };
    let batch = text::limit(&batch, 60);

    let now = clock::now();
    let actor_id = context::current().web_user().map(|user| user.id);
    let kind = VoucherType::scoped().await?.find(attributes.voucher_type_id).await?;

    // Gift vouchers are printed as not issued. The value, discount and dates that the run is given
    // are only its defaults: the till shows them, to confirm or change, when each one is sold
    // (`gift_terms`, `issue_gift`), and until then none can be spent. Each is spent once.
    let is_gift = kind.is_some_and(|kind| kind.is_gift());
    let initial_balance = attributes.initial_balance.filter(|balance| !is_gift || *balance > 0.0);
    let initial_balance = initial_balance.map(money).transpose()?;
    let remaining_balance = initial_balance.clone().filter(|_| !is_gift);
    let discount_value = money(attributes.discount_value.unwrap_or_default())?;
    let minimum_purchase = money(attributes.minimum_purchase.unwrap_or_default())?;
    let maximum_discount = attributes.maximum_discount.map(money).transpose()?;
    let usage_limit = if is_gift { Some(1) } else { attributes.usage_limit };
    let status = status_id(if is_gift {
        Status::VOUCHER_NOT_ISSUED
    } else {
        Status::VOUCHER_ACTIVE
    })
    .await?;
    let tenant_id = context::current().tenant_id();

    // Inserted in plain batches, because saving and auditing thousands of models one by one would
    // take minutes. One audit entry records the run instead.
    shared::transaction(async |_| {
        for chunk in codes.chunks(200) {
            let rows: Vec<_> = chunk
                .iter()
                .map(|code| {
                    values! {
                        tenant_id: tenant_id,
                        name: attributes.name.clone(),
                        voucher_type_id: attributes.voucher_type_id,
                        discount_type_id: attributes.discount_type_id,
                        discount_value: discount_value.clone(),
                        initial_balance: initial_balance.clone(),
                        remaining_balance: remaining_balance.clone(),
                        minimum_purchase: minimum_purchase.clone(),
                        maximum_discount: maximum_discount.clone(),
                        usage_limit: usage_limit,
                        used_count: 0,
                        is_partial_redemption: attributes.is_partial_redemption && !is_gift,
                        is_stackable: attributes.is_stackable,
                        is_active: attributes.is_active,
                        branch_id: attributes.branch_id,
                        valid_from: attributes.valid_from,
                        valid_until: attributes.valid_until,
                        status_id: status,
                        notes: attributes.notes.clone(),
                        batch_reference: batch.clone(),
                        created_by: actor_id,
                        updated_by: actor_id,
                        created_at: now,
                        updated_at: now,
                        uuid: str::ulid().to_string(),
                        code: code.clone(),
                    }
                })
                .collect();
            shared::table("vouchers").insert(rows).await?;
        }

        Ok(())
    })
    .await?;

    let count = codes.len() as i64;
    audit_log::record(
        "voucher.bulk_created",
        audit_log::Subject::NONE,
        json!({
            "batch": batch,
            "count": count,
            "first": first,
            "last": last,
            "type": attributes.name,
            "active": attributes.is_active,
            "not_issued": is_gift,
        }),
    )
    .await?;

    Ok(BulkCreated {
        count,
        first,
        last,
        batch,
        not_issued: is_gift,
    })
}

/// The vouchers this user can see whose code is the prefix and a number from `from` to `to`,
/// however the number was padded: SV600 and SV0600 both count as 600.
pub async fn in_range(prefix: &str, from: i64, to: i64) -> laravel::Result<Vec<Voucher>> {
    let prefix = normalise_code(Some(prefix)).unwrap_or_default();
    let mut query = Voucher::scoped().await?;
    if !prefix.is_empty() {
        query = query.filter(Voucher::code.starts_with(prefix.as_str()));
    }

    let mut vouchers = query.get().await?;
    vouchers.retain(|voucher| {
        let code = voucher.code.to_uppercase();

        code.strip_prefix(&prefix).is_some_and(|number| {
            !number.is_empty()
                && number.bytes().all(|byte| byte.is_ascii_digit())
                && (from..=to).contains(&php::int(number))
        })
    });

    Ok(vouchers)
}

/// Switches every voucher given on or off, such as a printed book that is activated as it's sold.
/// Returns how many changed.
pub async fn bulk_set_active(vouchers: &[Voucher], active: bool, description: Option<&str>) -> laravel::Result<i64> {
    let ids: Vec<u64> = vouchers
        .iter()
        .filter(|voucher| voucher.is_active != active)
        .map(|voucher| voucher.id)
        .collect();
    if ids.is_empty() {
        return Ok(0);
    }

    let updated_by = context::current().web_user().map(|user| user.id);
    for chunk in ids.chunks(500) {
        Voucher::scoped()
            .await?
            .filter(Voucher::id.is_in(chunk.to_vec()))
            .update_values(stamps::touch(values! { is_active: active, updated_by: updated_by }))
            .await?;
    }

    audit_log::record(
        if active {
            "voucher.bulk_activated"
        } else {
            "voucher.bulk_deactivated"
        },
        audit_log::Subject::NONE,
        json!({
            "count": ids.len(),
            "codes": describe_codes(vouchers),
            "selection": description,
        }),
    )
    .await?;

    Ok(ids.len() as i64)
}

/// Voids every voucher given that isn't void already. Returns how many changed.
pub async fn bulk_void(vouchers: &[Voucher], reason: &str, description: Option<&str>) -> laravel::Result<i64> {
    let void_id = status_id(Status::VOUCHER_VOID).await?;
    let ids: Vec<u64> = vouchers
        .iter()
        .filter(|voucher| voucher.status_id != void_id)
        .map(|voucher| voucher.id)
        .collect();
    if ids.is_empty() {
        return Ok(0);
    }

    let updated_by = context::current().web_user().map(|user| user.id);
    for chunk in ids.chunks(500) {
        Voucher::scoped()
            .await?
            .filter(Voucher::id.is_in(chunk.to_vec()))
            .update_values(stamps::touch(values! { status_id: void_id, updated_by: updated_by }))
            .await?;
    }

    audit_log::record(
        "voucher.bulk_voided",
        audit_log::Subject::NONE,
        json!({
            "count": ids.len(),
            "codes": describe_codes(vouchers),
            "selection": description,
            "reason": reason,
        }),
    )
    .await?;

    Ok(ids.len() as i64)
}

/// "SV6000 … SV8000 (2001)", for an audit entry.
fn describe_codes(vouchers: &[Voucher]) -> String {
    let mut codes: Vec<&str> = vouchers.iter().map(|voucher| voucher.code.as_str()).collect();
    codes.sort_by(|a, b| compare_naturally(a.as_bytes(), b.as_bytes()));

    match &codes[..] {
        [first, .., last] if codes.len() > 3 => format!("{first} … {last} ({})", codes.len()),
        codes => codes.join(", "),
    }
}

/// The gift voucher with this code, when a till of this branch can sell it now: switched on, not
/// issued yet, and good at the branch. `lock` keeps it for the sale that issues it.
pub async fn gift_for_issue(code: &str, branch_id: Option<u64>, lock: bool) -> laravel::Result<Voucher> {
    if !pos_settings::vouchers_enabled().await? {
        return refuse("Vouchers are disabled for this workspace.");
    }

    let code = normalise_code(Some(code)).unwrap_or_default();
    let mut query = in_any_branch()
        .await?
        .with(Voucher::r#type)
        .with(Voucher::status)
        .filter(text::eq("vouchers.code", &code)?);
    if lock {
        query = query.lock_for_update();
    }
    let Some(voucher) = query.first().await? else {
        return refuse(format!("Voucher '{code}' was not found."));
    };

    let kind = voucher.voucher_type().await?;
    if !kind.as_ref().is_some_and(VoucherType::is_gift) {
        let name = kind.map(|kind| kind.name).unwrap_or_default();

        return refuse(format!("Voucher '{code}' is a {name}, not a gift voucher."));
    }
    match voucher.current_status().await?.map(|status| status.code).as_deref() {
        Some(Status::VOUCHER_NOT_ISSUED) => {}
        Some(Status::VOUCHER_REDEEMED) => {
            return refuse(format!("Gift voucher '{code}' has already been redeemed."));
        }
        _ => return refuse(format!("Gift voucher '{code}' has already been issued.")),
    }
    if !voucher.is_active {
        return refuse(format!("Gift voucher '{code}' is switched off."));
    }
    if belongs_elsewhere(&voucher, branch_id) {
        return refuse(format!("Gift voucher '{code}' belongs to another branch."));
    }

    Ok(voucher)
}

/// What a gift voucher will be issued with unless the cashier changes it: the values that its
/// print run was given, or else its type's.
pub async fn gift_terms(voucher: &Voucher) -> laravel::Result<GiftTerms> {
    let kind = voucher.voucher_type().await?;
    let kind = kind.as_ref();
    let balance_based = kind.is_some_and(|kind| kind.is_balance_based);
    let default_value = kind.and_then(|kind| positive(Some(&kind.default_value)));

    let discount_type = match voucher.discount_kind().await? {
        _ if balance_based => None,
        Some(discount) => Some(discount.code),
        None => {
            let discount = match kind {
                Some(kind) => kind.discount_kind().await?,
                None => None,
            };

            Some(discount.map_or_else(|| DiscountType::FIXED.to_owned(), |discount| discount.code))
        }
    };
    let valid_until = voucher
        .valid_until
        .map(|until| until.date())
        .or_else(|| kind.and_then(VoucherType::valid_until));

    Ok(GiftTerms {
        balance_based,
        value: if balance_based {
            positive(voucher.initial_balance.as_ref())
        } else {
            positive(Some(&voucher.discount_value))
        }
        .or(default_value),
        discount_type,
        maximum_discount: if balance_based {
            None
        } else {
            positive(voucher.maximum_discount.as_ref())
                .or_else(|| kind.and_then(|kind| positive(kind.maximum_discount.as_ref())))
        },
        minimum_purchase: positive(Some(&voucher.minimum_purchase))
            .or_else(|| kind.and_then(|kind| positive(Some(&kind.minimum_purchase)))),
        valid_until: valid_until.map(|date| date.to_string()),
    })
}

/// Checks the terms that a gift voucher is about to be issued with. `price` is what the customer
/// pays for it.
///
/// `terms` is what the till sent, an object with the keys of [`GiftTerms`]. A key that it leaves
/// out has the value of [`gift_terms`]; a key that is null doesn't.
pub async fn settle_gift_terms(voucher: &Voucher, price: f64, terms: Option<&Value>) -> laravel::Result<GiftTerms> {
    let defaults = gift_terms(voucher).await?;
    let sent = |key: &str| terms.and_then(|terms| terms.get(key));
    let amount = |key: &str, default: Option<f64>| match sent(key) {
        Some(value) => amount_of(value),
        None => default.map(|value| php::round(value, 2)),
    };
    let code = &voucher.code;

    let settled = GiftTerms {
        balance_based: defaults.balance_based,
        // A balance voucher is worth what was paid for it.
        value: if defaults.balance_based {
            Some(php::round(price, 2))
        } else {
            amount("value", defaults.value)
        },
        discount_type: match sent("discount_type") {
            _ if defaults.balance_based => None,
            Some(Value::Null) => Some(DiscountType::FIXED.to_owned()),
            Some(kind) => Some(mixed::text(kind)),
            None => Some(defaults.discount_type.unwrap_or_else(|| DiscountType::FIXED.to_owned())),
        },
        maximum_discount: if defaults.balance_based {
            None
        } else {
            amount("maximum_discount", defaults.maximum_discount)
        },
        minimum_purchase: amount("minimum_purchase", defaults.minimum_purchase),
        valid_until: match sent("valid_until") {
            Some(until) => Some(until).filter(|until| !mixed::blank(until)).map(mixed::text),
            None => defaults.valid_until,
        },
    };

    if !settled.balance_based {
        let kind = settled.discount_type.as_deref().unwrap_or_default();
        if ![DiscountType::FIXED, DiscountType::PERCENTAGE].contains(&kind) {
            return refuse(format!(
                "Choose whether gift voucher {code} takes an amount or a percentage off."
            ));
        }
        let value = settled.value.unwrap_or_default();
        if value.partial_cmp(&0.0) != Some(Ordering::Greater) || value > HIGHEST_AMOUNT {
            return refuse(format!("Enter the discount gift voucher {code} gives."));
        }
        if kind == DiscountType::PERCENTAGE && value > 100.0 {
            return refuse(format!("Gift voucher {code} cannot take more than 100% off."));
        }
    }
    for (value, label) in [
        (settled.minimum_purchase, "minimum purchase"),
        (settled.maximum_discount, "maximum discount"),
    ] {
        if value.is_some_and(|value| !(0.0..=HIGHEST_AMOUNT).contains(&value)) {
            return refuse(format!("The {label} of gift voucher {code} is not a valid amount."));
        }
    }
    if let Some(until) = settled.valid_until.as_deref() {
        let Some(until) = parse_date(until) else {
            return refuse(format!("The expiry date of gift voucher {code} is not a date."));
        };
        if until < clock::today() {
            return refuse(format!(
                "Gift voucher {code} would expire before today. Change its expiry date."
            ));
        }
    }

    Ok(settled)
}

/// Issues a gift voucher that `invoice` sold for `price`, on the terms that the cashier confirmed
/// ([`settle_gift_terms`]): from now on it can be spent, once, from today until it expires.
pub async fn issue_gift(
    voucher: &mut Voucher,
    price: f64,
    invoice: &Invoice,
    terms: Option<&Value>,
) -> laravel::Result<Voucher> {
    let terms = settle_gift_terms(voucher, price, terms).await?;
    let value = terms.value.map(money).transpose()?;
    let (balance, discount) = if terms.balance_based {
        (value, None)
    } else {
        (None, value)
    };
    let discount_type_id = match terms.discount_type.as_deref() {
        Some(kind) if !terms.balance_based => DiscountType::id_of(kind).await?,
        _ => None,
    };
    let valid_until = terms.valid_until.as_deref().and_then(parse_date);

    update!(voucher {
        status_id: status_id(Status::VOUCHER_ACTIVE).await?,
        initial_balance: balance.clone(),
        remaining_balance: balance,
        discount_type_id,
        discount_value: discount.unwrap_or_default().round(2),
        maximum_discount: terms.maximum_discount.map(money).transpose()?,
        minimum_purchase: money(terms.minimum_purchase.unwrap_or_default())?,
        usage_limit: 1_u32,
        used_count: 0_u32,
        is_partial_redemption: false,
        valid_from: clock::today().at(0, 0, 0, 0),
        valid_until: valid_until.map(|date| date.at(23, 59, 59, 0)),
        issued_by_invoice_id: invoice.id,
        updated_by: context::current().user_id(),
    })
    .await?;

    audit_log::record(
        "voucher.issued",
        &*voucher,
        json!({
            "code": voucher.code,
            "price": php::float_to_string(php::round(price, 2)),
            "value": terms.value.map(php::float_to_string).unwrap_or_default(),
            "discount_type": terms.discount_type,
            "valid_until": terms.valid_until,
            "invoice": invoice.invoice_number,
        }),
    )
    .await?;

    Ok(voucher.clone())
}

/// `invoice` is being voided: the gift vouchers it sold are not issued again, to be sold once
/// more. A voucher that has been spent can't be taken back, and so neither can the sale.
pub async fn unissue_gifts_of(invoice: &Invoice) -> laravel::Result<()> {
    let sold = in_any_branch()
        .await?
        .with(Voucher::r#type)
        .filter(Voucher::issued_by_invoice_id.eq(invoice.id))
        .lock_for_update()
        .get()
        .await?;
    let mut vouchers = Vec::with_capacity(sold.len());
    for voucher in sold {
        if voucher.voucher_type().await?.is_some_and(|kind| kind.is_gift()) {
            vouchers.push(voucher);
        }
    }

    for voucher in &vouchers {
        let spent = voucher.used_count > 0
            || VoucherRedemption::scoped()
                .await?
                .filter(VoucherRedemption::voucher_id.eq(voucher.id))
                .filter(VoucherRedemption::is_reversed.eq(false))
                .exists()
                .await?;
        if spent {
            return refuse(format!(
                "Gift voucher {}, sold on this bill, has already been spent, so the bill cannot be voided.",
                voucher.code
            ));
        }
    }

    for mut voucher in vouchers {
        // What it was issued with stays on it, as the defaults that the till offers when it's
        // sold again (`gift_terms`).
        update!(voucher {
            status_id: status_id(Status::VOUCHER_NOT_ISSUED).await?,
            remaining_balance: None,
            used_count: 0_u32,
            valid_from: None,
            issued_by_invoice_id: None,
            updated_by: context::current().user_id(),
        })
        .await?;

        audit_log::record(
            "voucher.unissued",
            &voucher,
            json!({ "code": voucher.code, "invoice": invoice.invoice_number }),
        )
        .await?;
    }

    Ok(())
}

/// Checks that a till of this branch can cash this voucher out right now.
pub async fn assert_encashable(voucher: &Voucher, branch_id: Option<u64>) -> laravel::Result<()> {
    let code = &voucher.code;
    let kind = voucher.voucher_type().await?;
    let status = voucher.current_status().await?;
    let now = clock::now();

    if !kind.as_ref().is_some_and(VoucherType::can_encash) {
        let name = kind.map(|kind| kind.name).unwrap_or_default();

        return refuse(format!(
            "Voucher '{code}' is a {name} — that type cannot be cashed out. (Voucher Types → \"Can be cashed out\")"
        ));
    }
    if !voucher.is_active {
        return refuse(format!("Voucher '{code}' is inactive."));
    }
    if status
        .as_ref()
        .is_none_or(|status| status.code != Status::VOUCHER_ACTIVE)
    {
        return refuse(format!("Voucher '{code}' is {}.", name_of(status.as_ref())));
    }
    if voucher.valid_from.is_some_and(|from| now < from) {
        return refuse(format!("Voucher '{code}' is not valid yet."));
    }
    if voucher.valid_until.is_some_and(|until| now > until) {
        return refuse(format!("Voucher '{code}' has expired."));
    }
    if is_used_up(voucher) {
        return refuse(format!("Voucher '{code}' has already been used."));
    }
    if remaining(voucher) <= 0.0 {
        return refuse(format!("Voucher '{code}' has no value left to cash out."));
    }
    if belongs_elsewhere(voucher, branch_id) {
        return refuse(format!("Voucher '{code}' is not valid at this branch."));
    }

    Ok(())
}

/// What cashing this voucher out pays: its remaining value, less the commission its type keeps.
pub async fn encash_quote(voucher: &Voucher) -> laravel::Result<EncashQuote> {
    let kind = voucher.voucher_type().await?;
    let kind = kind.as_ref();
    let face_value = php::round(remaining(voucher), 2);
    let commission = kind.map_or(0.0, |kind| kind.encashment_commission(face_value));

    Ok(EncashQuote {
        face_value,
        commission,
        payout: php::round(face_value - commission, 2),
        commission_type: kind.and_then(|kind| kind.encashment_commission_type.clone()),
        commission_rate: kind.map_or(0.0, |kind| php::float(kind.encashment_commission_value.clone())),
        commission_label: kind.map_or_else(|| "No commission".to_owned(), |kind| kind.describe_commission(None)),
    })
}

/// Cashes a voucher out at a till: the holder is paid its remaining value less the commission,
/// from the drawer of `session`. The voucher is spent, the cash leaves the drawer as a `voucher`
/// cash movement (so that the till balances), and the encashment records the face value, the
/// commission and the payout, for the claim to the issuer and the reports.
pub async fn encash(
    voucher: &Voucher,
    session: &PosSession,
    holder_name: Option<&str>,
    note: Option<&str>,
    approved_by: Option<u64>,
) -> laravel::Result<VoucherEncashment> {
    if !session.is_open().await? {
        return refuse("Open the till before cashing out a voucher.");
    }

    shared::transaction(async |_| {
        let session = pos_session_service::lock_cashier_open(session.id).await?;
        // Locked, and checked again under the lock: two tills must not both pay out the same
        // voucher.
        let mut voucher = in_any_branch()
            .await?
            .with(Voucher::r#type)
            .with(Voucher::status)
            .lock_for_update()
            .find_or_fail(voucher.id)
            .await?;
        assert_encashable(&voucher, Some(session.branch_id)).await?;
        let quote = encash_quote(&voucher).await?;

        let available = cash_movement_service::expected_balance(&session).await?;
        if quote.payout > available + 0.001 {
            return refuse(if till_cash::visible_to(None).await? {
                format!(
                    "The till holds {}, not enough to pay out {}.",
                    php::number_format(available, 2),
                    php::number_format(quote.payout, 2)
                )
            } else {
                "There is not enough cash in the till to pay this voucher out.".to_owned()
            });
        }

        let user_id = context::current().user_id();
        let movement = if quote.payout > 0.0 {
            let movement = create!(CashMovement {
                pos_session_id: session.id,
                r#type: CashMovement::OUT,
                source: CashMovement::SOURCE_VOUCHER,
                amount: money(quote.payout)?,
                note: format!("Voucher {} cashed out", voucher.code),
                created_by: user_id,
                created_at: clock::now(),
            });

            Some(movement.await?.id)
        } else {
            None
        };

        update!(voucher {
            remaining_balance: money(0.0)?,
            used_count: voucher.used_count + 1,
            status_id: status_id(Status::VOUCHER_EXHAUSTED).await?,
        })
        .await?;

        let shortened = |text: Option<&str>, width| {
            text.filter(|text| php::filled(Some(text)))
                .map(|text| self::text::limit(php::trim(text), width))
        };
        let encashment = create!(VoucherEncashment {
            voucher_id: voucher.id,
            pos_session_id: session.id,
            cash_movement_id: movement,
            branch_id: session.branch_id,
            face_value: money(quote.face_value)?,
            commission_type: quote.commission_type.filter(|_| quote.commission_rate > 0.0),
            commission_rate: money(quote.commission_rate)?,
            commission_amount: money(quote.commission)?,
            payout_amount: money(quote.payout)?,
            holder_name: shortened(holder_name, 150),
            note: shortened(note, 500),
            encashed_by: user_id,
            approved_by,
            encashed_at: clock::now(),
        })
        .await?;

        audit_log::record(
            "voucher.encashed",
            &voucher,
            json!({
                "code": voucher.code,
                "face_value": php::float_to_string(quote.face_value),
                "commission": php::float_to_string(quote.commission),
                "payout": php::float_to_string(quote.payout),
                "till_session_id": session.id,
                "holder": encashment.holder_name,
            }),
        )
        .await?;

        Ok(encashment)
    })
    .await
}

/// Marks the active vouchers whose last day has passed as expired. Returns how many there were.
pub async fn expire_due() -> laravel::Result<i64> {
    let expired = Status::id_of(Status::CTX_VOUCHER, Status::VOUCHER_EXPIRED).await?;
    let active = Status::id_of(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE).await?;
    let (Some(expired), Some(active)) = (expired, active) else {
        return Ok(0);
    };

    let count = Voucher::scoped()
        .await?
        .filter(Voucher::status_id.eq(active))
        .filter(Voucher::valid_until.is_not_null())
        .filter(Voucher::valid_until.lt(clock::now()))
        .update_values(stamps::touch(values! { status_id: expired }))
        .await?;

    Ok(count as i64)
}

/// The most that an amount of a gift voucher's terms can be.
const HIGHEST_AMOUNT: f64 = 99_999_999.99;

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}

/// `Voucher::withoutGlobalScope(NullableBranchScope::class)`.
async fn in_any_branch() -> laravel::Result<laravel::db::Builder<Voucher>> {
    Voucher::scoped_without(Without {
        branch: true,
        ..Default::default()
    })
    .await
}

/// The same, with the deleted ones.
async fn any_voucher() -> laravel::Result<laravel::db::Builder<Voucher>> {
    Voucher::scoped_without(Without {
        branch: true,
        soft_deletes: true,
        ..Default::default()
    })
    .await
}

async fn status_id(code: &str) -> laravel::Result<u64> {
    Status::id_of(Status::CTX_VOUCHER, code)
        .await?
        .ok_or_else(|| exceptions::runtime(format!("There is no voucher status \"{code}\".")))
}

fn name_of(status: Option<&Status>) -> &str {
    status.map_or("", |status| &status.name)
}

/// A calculated amount as the `decimal:2` columns hold it.
fn money(amount: f64) -> laravel::Result<Decimal> {
    Ok(php::decimal(amount)?.round(2))
}

fn remaining(voucher: &Voucher) -> f64 {
    voucher.remaining_balance.clone().map_or(0.0, php::float)
}

fn is_used_up(voucher: &Voucher) -> bool {
    voucher.usage_limit.is_some_and(|limit| voucher.used_count >= limit)
}

fn belongs_elsewhere(voucher: &Voucher, branch_id: Option<u64>) -> bool {
    matches!((voucher.branch_id, branch_id), (Some(own), Some(here)) if own != here)
}

fn positive(amount: Option<&Decimal>) -> Option<f64> {
    amount
        .cloned()
        .map(php::float)
        .filter(|amount| *amount > 0.0)
        .map(|amount| php::round(amount, 2))
}

/// `$value === null || $value === '' ? null : round((float) $value, 2)`.
fn amount_of(value: &Value) -> Option<f64> {
    let amount = match value {
        Value::Null => return None,
        Value::String(text) if text.is_empty() => return None,
        Value::String(text) => php::float_from_str(text),
        Value::Number(number) => number.as_f64().unwrap_or_default(),
        Value::Bool(value) => f64::from(u8::from(*value)),
        Value::Array(items) => f64::from(u8::from(!items.is_empty())),
        Value::Object(map) => f64::from(u8::from(!map.is_empty())),
    };

    Some(php::round(amount, 2))
}

/// A date written exactly as `Y-m-d`.
fn parse_date(text: &str) -> Option<Date> {
    let date: Date = text.parse().ok()?;

    (date.to_string() == text).then_some(date)
}

/// PHP's `$a <=> $b` for two strings, as `sort()` uses it: numbers compare as numbers.
fn compare(a: &str, b: &str) -> Ordering {
    if php::is_numeric(a) && php::is_numeric(b) {
        let ordering = php::float_from_str(a).partial_cmp(&php::float_from_str(b));

        return ordering.unwrap_or(Ordering::Equal);
    }

    a.cmp(b)
}

/// PHP's `strnatcmp($a, $b)`, which puts SV9 before SV10.
fn compare_naturally(a: &[u8], b: &[u8]) -> Ordering {
    let digit = |text: &[u8], at: usize| text.get(at).is_some_and(u8::is_ascii_digit);
    let space = |text: &[u8], at: usize| text.get(at).is_some_and(|byte| matches!(byte, b' ' | b'\t'..=b'\r'));
    if a.is_empty() || b.is_empty() {
        return a.len().cmp(&b.len());
    }

    // Leading zeros count only where both texts start.
    let zeros = |text: &[u8]| (0..).take_while(|&at| text[at] == b'0' && digit(text, at + 1)).count();
    let (mut i, mut j) = (zeros(a), zeros(b));
    loop {
        while space(a, i) {
            i += 1;
        }
        while space(b, j) {
            j += 1;
        }

        if digit(a, i) && digit(b, j) {
            // After a zero the digits are a fraction, so the first difference decides. Otherwise
            // the longer number is the greater one.
            let fraction = a[i] == b'0' || b[j] == b'0';
            let mut difference = Ordering::Equal;
            loop {
                match (digit(a, i), digit(b, j)) {
                    (false, false) => break,
                    (false, true) => return Ordering::Less,
                    (true, false) => return Ordering::Greater,
                    (true, true) => difference = difference.then(a[i].cmp(&b[j])),
                }
                if fraction && difference.is_ne() {
                    break;
                }
                i += 1;
                j += 1;
            }
            if difference.is_ne() {
                return difference;
            }
            if i == a.len() || j == b.len() {
                return (a.len() - i).cmp(&(b.len() - j));
            }
        }

        // A text that ends in spaces is compared by its end.
        match a.get(i).cmp(&b.get(j)) {
            Ordering::Equal => {}
            ordering => return ordering,
        }
        i += 1;
        j += 1;
        if i >= a.len() || j >= b.len() {
            return (i < a.len()).cmp(&(j < b.len()));
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The answers are PHP 8.2's.
    #[test]
    fn codes_sort_as_in_php() {
        for (a, b, natural, plain) in [
            ("SV9", "SV10", Ordering::Less, Ordering::Greater),
            ("SV0600", "SV600", Ordering::Less, Ordering::Less),
            ("0600", "600", Ordering::Equal, Ordering::Equal),
            ("SV-2", "SV 2", Ordering::Less, Ordering::Greater),
            ("9", "10", Ordering::Less, Ordering::Less),
        ] {
            assert_eq!(compare_naturally(a.as_bytes(), b.as_bytes()), natural, "{a} {b}");
            assert_eq!(compare(a, b), plain, "{a} {b}");
        }
    }
}
