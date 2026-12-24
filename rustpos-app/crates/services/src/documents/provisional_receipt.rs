//! Port of `App\Support\Invoice\ProvisionalReceipt`: what a till needs to print a receipt without
//! the server.

use serde::{Deserialize, Serialize};

use super::invoice_business::{self, InvoiceBusiness, LabelValue};
use crate::models::Branch;
use crate::support::php;
use crate::tenancy::{Scoped, context};

/// The letterhead of a sale made at a branch.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct Letterhead {
    pub name: String,
    pub description: Option<String>,
    pub address: Option<String>,
    pub branch_address: Option<String>,
    pub contacts: Vec<LabelValue>,
    pub registration: Vec<LabelValue>,
    pub logo: Option<String>,
    pub currency: String,
    pub vat_enabled: bool,
}

pub async fn letterhead(branch_id: Option<u64>) -> laravel::Result<Letterhead> {
    let context = context::current();
    let business = invoice_business::for_tenant(context.tenant().await?.as_deref()).await?;
    let branch = match branch_id.filter(|id| *id != 0) {
        Some(id) => Branch::scoped().await?.find(id).await?,
        None => None,
    };

    Ok(Letterhead {
        name: business.display_name(None),
        branch_address: branch_address(&business, branch.as_ref()),
        contacts: business.contact_lines(),
        registration: business.registration_lines(),
        currency: context.currency_symbol().await?,
        vat_enabled: business.vat_enabled,
        description: business.description,
        address: business.address,
        logo: business.logo,
    })
}

/// The 80mm receipt stylesheet, the very one the real receipt includes.
pub fn css() -> String {
    include_str!("thermal80_style.html").to_owned()
}

/// The branch line under the shop address: the landlord's row for the branch, else its record.
fn branch_address(business: &InvoiceBusiness, branch: Option<&Branch>) -> Option<String> {
    let branch = branch.filter(|branch| php::filled(Some(&branch.name)))?;
    let needle = |text: &str| {
        text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
            .to_ascii_lowercase()
    };
    let filled = |text: Option<&str>| text.filter(|text| php::filled(Some(text))).map(str::to_owned);

    let row = business
        .branches
        .iter()
        .find(|row| needle(row.label.as_deref().unwrap_or_default()) == needle(&branch.name));

    match row {
        Some(row) => filled(row.address.as_deref()),
        None => filled(branch.address.as_deref()),
    }
}
