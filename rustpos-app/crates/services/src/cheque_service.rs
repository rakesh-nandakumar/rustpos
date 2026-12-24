//! `App\Services\ChequeService`: writes, prints and cancels cheques, and keeps the accounts they are
//! drawn on. It's only a register: it moves no ledger, supplier payment or till cash.

use laravel::db::{self, col, values};
use laravel::model::{create, update};
use serde_json::{Map, Value, json};

use crate::audit_log;
use crate::form_rules::{Rules, form_date, sent};
use crate::models::User;
use crate::models::cheques::{Cheque, ChequeAccount};
use crate::support::cheque::{amount_in_words, sri_lankan_banks};
use crate::support::json::{PhpJson, truthy};
use crate::support::{clock, exceptions, mixed, php, shared};
use crate::tenancy::{Scoped, context, stamps};

const CHEQUE_FLAGS: [&str; 4] = ["is_account_payee", "is_crossed", "has_company_seal", "four_digit_year"];

/// Records a cheque from its form, as it will be printed. The leaf's number may only be used once
/// on an account, unless the cheque that has it was cancelled.
pub async fn write(data: &Value) -> laravel::Result<Cheque> {
    authorize(Cheque::MODULE, "create").await?;

    let mut data = blanks_to_null(data);
    let amount = mixed::text(&data["amount"]).replace([',', ' '], "");
    data["amount"] = amount.clone().into();
    check_cheque(&data)?;
    let number = mixed::text(&data["cheque_number"]);
    let date = data["cheque_date"]
        .as_str()
        .and_then(form_date)
        .expect("the rules accept only a date");

    let written = shared::transaction(async |_| {
        let account = match mixed::id(&data["cheque_account_id"]) {
            Some(id) => ChequeAccount::scoped().await?.lock_for_update().find(id).await?,
            None => None,
        };
        let Some(mut account) = account.filter(|account| account.is_active) else {
            return Err(exceptions::invalid(
                "cheque_account_id",
                "Choose an active account from this business.",
            ));
        };

        // The database's own defaults: a cheque is crossed and for the payee's account unless said otherwise.
        let flag = |name: &str, default: bool| data.get(name).map_or(default, truthy);
        let cheque = create!(Cheque {
            cheque_account_id: account.id,
            bank_key: account.bank_key.clone(),
            bank_name: account.bank_name.clone(),
            branch_name: account.branch_name.clone(),
            account_number: account.account_number.clone(),
            cheque_number: number.clone(),
            active_number: Some(number.clone()),
            cheque_date: date,
            payee: php::trim(&mixed::text(&data["payee"])).to_owned(),
            amount: php::decimal(php::float_from_str(&amount))?,
            amount_in_words: amount_in_words::make(&amount)?,
            details: data["details"].as_str().map(str::to_owned),
            is_account_payee: flag("is_account_payee", true),
            is_crossed: flag("is_crossed", true),
            has_company_seal: flag("has_company_seal", false),
            four_digit_year: flag("four_digit_year", false),
            status: Cheque::ISSUED,
            print_count: 0,
        })
        .await?;
        update!(account {
            last_cheque_number: Some(number.clone())
        })
        .await?;

        audit_log::record(
            "cheque.written",
            &cheque,
            json!({
                "cheque_number": data["cheque_number"],
                "account": account.label(),
                "payee": cheque.payee,
                "amount": php::number_format_with(php::float(cheque.amount.clone()), 2, ".", ""),
            }),
        )
        .await?;

        Ok(cheque)
    })
    .await;

    match written {
        Err(error) if db::is_unique_violation(&error) => Err(exceptions::invalid(
            "cheque_number",
            format!(
                "Cheque {number} was already written on this account. Check the number on the leaf, or cancel the \
                 earlier one first."
            ),
        )),
        written => written,
    }
}

fn check_cheque(data: &Value) -> laravel::Result<()> {
    let mut rules = Rules::new(data);
    rules
        .field("cheque_account_id")
        .required_message("Choose the account the cheque is drawn on.")
        .required()
        .integer();
    rules
        .field("cheque_date")
        .message("Enter the date to print on the cheque.")
        .required()
        .date();
    rules
        .field("payee")
        .required_message("Enter who the cheque is paid to.")
        .required()
        .text()
        .max(150.0);
    rules
        .field("amount")
        .message("Enter an amount above zero, with up to two decimals.")
        .required()
        .check("format is invalid", is_cheque_amount)
        .above_zero();
    rules
        .field("cheque_number")
        .message("Enter the number printed on the cheque leaf (digits only).")
        .required()
        .digits_between(1, 12);
    rules.field("details").nullable().text().max(255.0);
    for flag in CHEQUE_FLAGS {
        rules.field(flag).boolean();
    }

    rules.finish()
}

/// `/^\d{1,10}(\.\d{1,2})?$/`.
fn is_cheque_amount(value: &Value) -> bool {
    let text = mixed::text(value);
    let (whole, cents) = text.split_once('.').unwrap_or((&text, "0"));
    let is_digits =
        |text: &str, max: usize| (1..=max).contains(&text.len()) && text.bytes().all(|byte| byte.is_ascii_digit());

    is_digits(whole, 10) && is_digits(cents, 2)
}

/// Cancels a cheque and frees its number. A cancelled one stays as it is.
pub async fn cancel(cheque: &Cheque, reason: &str) -> laravel::Result<Cheque> {
    authorize(Cheque::MODULE, "cancel").await?;

    shared::transaction(async |_| {
        let mut cheque = Cheque::scoped()
            .await?
            .lock_for_update()
            .find_or_fail(cheque.id)
            .await?;
        if cheque.is_cancelled() {
            return Ok(cheque);
        }

        update!(cheque {
            status: Cheque::CANCELLED,
            active_number: None,
            cancel_reason: Some(php::trim(reason).to_owned()),
            cancelled_at: Some(clock::now()),
            cancelled_by: context::current().user_id(),
        })
        .await?;
        audit_log::record(
            "cheque.cancelled",
            &cheque,
            json!({ "cheque_number": cheque.cheque_number, "reason": cheque.cancel_reason }),
        )
        .await?;

        Ok(cheque)
    })
    .await
}

/// Whether the user may send the cheque to the printer: anyone who may reprint, and whoever wrote it,
/// once.
pub async fn can_print(cheque: &Cheque) -> laravel::Result<bool> {
    let Some(user) = context::current().user().filter(|_| !cheque.is_cancelled()) else {
        return Ok(false);
    };
    if may(&user, Cheque::MODULE, "reprint").await? {
        return Ok(true);
    }

    Ok(cheque.print_count == 0 && cheque.created_by == Some(user.id) && may(&user, Cheque::MODULE, "create").await?)
}

pub async fn mark_printed(cheque: &Cheque) -> laravel::Result<()> {
    Cheque::scoped()
        .await?
        .filter(Cheque::id.eq(cheque.id))
        .update_values(stamps::touch(values! {
            print_count: col("print_count") + 1,
            last_printed_at: clock::now(),
        }))
        .await?;

    if cheque.print_count > 0 {
        audit_log::record(
            "cheque.reprinted",
            cheque,
            json!({ "cheque_number": cheque.cheque_number, "times": cheque.print_count + 1 }),
        )
        .await?;
    }

    Ok(())
}

/// Saves an account from its form, or a new one when `account` is `None`. A field that wasn't sent
/// keeps its value.
pub async fn save_account(account: Option<&ChequeAccount>, data: &Value) -> laravel::Result<ChequeAccount> {
    let action = if account.is_some() { "edit" } else { "create" };
    authorize(ChequeAccount::MODULE, action).await?;

    let mut data = blanks_to_null(data);
    let known = |column: fn(&ChequeAccount) -> &String| account.map(column).cloned();
    let number = match &data["account_number"] {
        Value::Null => known(|account| &account.account_number).unwrap_or_default(),
        number => mixed::text(number),
    };
    data["account_number"] = php::trim(&number).into();
    for (field, column) in [
        ("bank_key", known(|account| &account.bank_key)),
        ("bank_name", known(|account| &account.bank_name)),
    ] {
        if data.get(field).is_none() {
            data[field] = column.into();
        }
    }
    check_account(&data)?;

    let mut fields = sent(
        &data,
        &[
            "bank_key",
            "bank_name",
            "branch_name",
            "account_number",
            "account_name",
            "seal_text",
            "last_cheque_number",
            "century_printed",
            "feed",
            "is_active",
        ],
    );
    let bank_key = mixed::text(&fields["bank_key"]);
    // Whether the leaf has "20" printed on it is up to the bank, until somebody says otherwise.
    if account.is_none() && !fields.contains_key("century_printed") {
        let has_century = sri_lankan_banks::has_century_printed(&bank_key);
        fields.insert("century_printed".to_owned(), has_century.into());
    }
    if is_saved_twice(account, &bank_key, &mixed::text(&fields["account_number"])).await? {
        return Err(exceptions::invalid(
            "account_number",
            "This account is already saved for this bank.",
        ));
    }

    let saved = fill_account(account, &fields).await?;
    let action = if account.is_some() {
        "cheque_account.updated"
    } else {
        "cheque_account.created"
    };
    audit_log::record(action, &saved, json!({ "account": saved.label() })).await?;

    Ok(saved)
}

fn check_account(data: &Value) -> laravel::Result<()> {
    let feeds: Vec<&str> = ChequeAccount::FEEDS.iter().map(|(feed, _)| *feed).collect();
    let mut rules = Rules::new(data);
    rules
        .field("bank_key")
        .message("Choose a bank.")
        .required()
        .one_of(&sri_lankan_banks::keys());
    rules
        .field("bank_name")
        .required_message("Type the name of the bank.")
        .nullable()
        .required_if("bank_key", &[sri_lankan_banks::OTHER])
        .text()
        .max(100.0);
    rules.field("branch_name").nullable().text().max(100.0);
    rules
        .field("account_number")
        .required_message("Enter the account number.")
        .required()
        .text()
        .max(40.0);
    rules.field("account_name").nullable().text().max(100.0);
    rules.field("seal_text").nullable().text().max(200.0);
    rules
        .field("last_cheque_number")
        .message("Enter digits only.")
        .nullable()
        .digits_between(1, 12);
    rules.field("century_printed").boolean();
    rules.field("feed").one_of(&feeds);
    rules.field("is_active").boolean();

    rules.finish()
}

async fn is_saved_twice(account: Option<&ChequeAccount>, bank_key: &str, number: &str) -> laravel::Result<bool> {
    let mut accounts = ChequeAccount::scoped()
        .await?
        .filter(ChequeAccount::bank_key.eq(bank_key))
        .filter(ChequeAccount::account_number.eq(number));
    if let Some(account) = account {
        accounts = accounts.filter(ChequeAccount::id.ne(account.id));
    }

    accounts.exists().await
}

/// Writes the fields that were sent. A new account gets the table's defaults for the others.
async fn fill_account(account: Option<&ChequeAccount>, fields: &Map<String, Value>) -> laravel::Result<ChequeAccount> {
    let text = |field: &str| fields.get(field).map(|value| value.as_str().map(str::to_owned));
    let flag = |field: &str| fields.get(field).map(truthy);
    let required = |field: &str| mixed::text(&fields[field]);
    let last_number = fields
        .get("last_cheque_number")
        .map(|number| (!number.is_null()).then(|| mixed::text(number)));

    // Both builders have the same setters, but no trait in common.
    macro_rules! fill {
        ($changes:expr) => {{
            let mut changes = $changes
                .bank_key(required("bank_key"))
                .bank_name(required("bank_name"))
                .account_number(required("account_number"));
            if let Some(name) = text("branch_name") {
                changes = changes.branch_name(name);
            }
            if let Some(name) = text("account_name") {
                changes = changes.account_name(name);
            }
            if let Some(seal) = text("seal_text") {
                changes = changes.seal_text(seal);
            }
            if let Some(number) = last_number {
                changes = changes.last_cheque_number(number);
            }
            if let Some(is_printed) = flag("century_printed") {
                changes = changes.century_printed(is_printed);
            }
            if let Some(Some(feed)) = text("feed") {
                changes = changes.feed(feed);
            }
            if let Some(is_active) = flag("is_active") {
                changes = changes.is_active(is_active);
            }
            changes.await
        }};
    }

    match account {
        Some(account) => {
            let mut account = account.clone();
            fill!(account.update())?;

            Ok(account)
        }
        None => fill!(ChequeAccount::create()),
    }
}

/// How the printer takes this account's leaf: the feed, how far everything is moved, and how far each
/// part is, all in millimetres.
pub async fn save_printer_setup(account: &mut ChequeAccount, data: &Value) -> laravel::Result<()> {
    authorize(ChequeAccount::MODULE, "edit").await?;

    let feeds: Vec<&str> = ChequeAccount::FEEDS.iter().map(|(feed, _)| *feed).collect();
    let message = "Enter millimetres between -50 and 50.";
    let mut paths = vec!["offset_x".to_owned(), "offset_y".to_owned()];
    for (field, _) in ChequeAccount::FIELDS {
        paths.extend([format!("nudges.{field}.x"), format!("nudges.{field}.y")]);
    }
    let mut rules = Rules::new(data);
    rules.field("feed").required_message(message).required().one_of(&feeds);
    rules
        .field("century_printed")
        .required_message(message)
        .required()
        .boolean();
    for path in &paths {
        rules
            .field(path)
            .message(message)
            .required()
            .numeric()
            .between(-50.0, 50.0);
    }
    rules.finish()?;

    let nudges: Map<String, Value> = ChequeAccount::FIELDS
        .iter()
        .map(|(field, _)| {
            let nudge = &data["nudges"][field];

            ((*field).to_owned(), json!({ "x": nudge["x"], "y": nudge["y"] }))
        })
        .collect();
    let offset = |field: &str| php::decimal(mixed::float(&data[field])).map(|offset| offset.round(1));
    update!(account {
        feed: mixed::text(&data["feed"]),
        century_printed: truthy(&data["century_printed"]),
        offset_x: offset("offset_x")?,
        offset_y: offset("offset_y")?,
        field_offsets: Some(PhpJson(nudges.into())),
    })
    .await?;
    audit_log::record(
        "cheque_account.printer_setup",
        &*account,
        json!({ "account": account.label() }),
    )
    .await?;

    Ok(())
}

fn blanks_to_null(data: &Value) -> Value {
    let mut data = data.as_object().cloned().unwrap_or_default();
    for value in data.values_mut() {
        if value.as_str().is_some_and(|text| php::trim(text).is_empty()) {
            *value = Value::Null;
        }
    }

    data.into()
}

async fn may(user: &User, module: &str, action: &str) -> laravel::Result<bool> {
    user.has_permission_to(&format!("{module}.{action}")).await
}

/// `abort_unless(.., 403)`.
async fn authorize(module: &str, action: &str) -> laravel::Result<()> {
    let is_allowed = match context::current().user() {
        Some(user) => may(&user, module, action).await?,
        None => false,
    };

    laravel::abort_unless(is_allowed, 403)
}
