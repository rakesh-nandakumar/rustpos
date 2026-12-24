//! What the cheque writer draws on a leaf: PHP's `ChequeAccount::sealText()`, `defaultSeal()` and
//! `forBrowser()`, and `Cheque::forBrowser()`. They need the business name of the invoices, which the
//! `data` crate doesn't have.

use serde_json::{Value, json};

use crate::documents::invoice_business;
use crate::models::cheques::{Cheque, ChequeAccount};
use crate::support::{exceptions, lazy, php};
use crate::tenancy::context;

/// The company seal of an account: its own text, or the name of the business.
pub async fn seal_text(account: &ChequeAccount) -> laravel::Result<String> {
    match account.seal_text.as_deref().filter(|text| !php::blank(Some(text))) {
        Some(text) => Ok(text.to_owned()),
        None => default_seal().await,
    }
}

pub async fn default_seal() -> laravel::Result<String> {
    let tenant = context::current().tenant().await?;
    let business = invoice_business::for_tenant(tenant.as_deref()).await?;
    let name = tenant.as_ref().map(|tenant| tenant.name.as_str());

    Ok(format!("For {}", business.display_name(name)))
}

/// The account as the page's script reads it.
pub async fn account_for_browser(account: &ChequeAccount) -> laravel::Result<Value> {
    let is_known = ChequeAccount::FEEDS.iter().any(|(feed, _)| *feed == account.feed);

    Ok(json!({
        "id": account.id,
        "bank_key": account.bank_key,
        "bank_name": account.bank_name,
        "branch_name": account.branch_name.as_deref().unwrap_or(""),
        "account_number": account.account_number,
        "label": account.label(),
        "seal_text": seal_text(account).await?,
        "last_number": account.last_cheque_number.as_deref().unwrap_or(""),
        "next_number": account.next_cheque_number(),
        "century_printed": account.century_printed,
        "feed": if is_known { account.feed.as_str() } else { "cheque" },
        "offset_x": php::float(account.offset_x.clone()),
        "offset_y": php::float(account.offset_y.clone()),
        "nudges": account.nudges(),
    }))
}

/// The cheque as the page's script reads it.
pub async fn cheque_for_browser(cheque: &Cheque) -> laravel::Result<Value> {
    let seal = if cheque.has_company_seal {
        let account = lazy::one(cheque.account.try_loaded(), cheque.cheque_account_id).await?;
        let account =
            account.ok_or_else(|| exceptions::exception("Error", "Call to a member function sealText() on null"))?;

        seal_text(&account).await?
    } else {
        String::new()
    };

    Ok(json!({
        "date": cheque.cheque_date.to_string(),
        "payee": cheque.payee,
        "amount": php::number_format_with(php::float(cheque.amount.clone()), 2, ".", ""),
        "words": cheque.amount_in_words,
        "account_payee": cheque.is_account_payee,
        "crossed": cheque.is_crossed,
        "seal": seal,
        "four_digit_year": cheque.four_digit_year,
    }))
}
