//! `App\Services\DealService`: the promotions on single products ("Deals").
//!
//! A deal takes a discount off each of its products in a cart while it's live. The POS catalogue,
//! the credit estimate at checkout, the held-sale summary and the prices of an invoice's lines all
//! ask here which deals are live and for which products, so the screen never shows a discount that
//! the invoice wouldn't have. Which products a deal covers is for `DealCoverage` to say.

use std::collections::{BTreeMap, BTreeSet};

use laravel::db::{Builder, col};
use laravel::time::civil::DateTime;
use serde::{Deserialize, Serialize};
use sha1::{Digest, Sha1};

use crate::models::catalog::Product;
use crate::models::lookups::DiscountType;
use crate::models::promotions::Deal;
use crate::support::deals::ids_condition;
use crate::support::{clock, php};
use crate::tenancy::Scoped;

/// Above this many products, a deal's whole list is read and looked up in memory.
const LOOKUP_LIMIT: usize = 500;

/// A deal as the terminal reads it off a product.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct TerminalDeal {
    pub id: u64,
    pub name: String,
    pub discount_type: Option<String>,
    pub discount_value: f64,
}

/// The deals live at a moment, or without one now: switched on, and inside their dates. A date
/// left empty is no limit. `at` is in the workspace's own time, as the dates are.
pub async fn active_deals(at: Option<DateTime>) -> laravel::Result<Vec<Deal>> {
    let at = at.unwrap_or_else(clock::now);

    running_between(at, Some(at))
        .await?
        .with(Deal::discount_type)
        .with(Deal::groups)
        .order_by(Deal::id)
        .get()
        .await
}

/// The live deal of each of these products that has one. Of several, the one with the lowest id
/// wins. `at` is when the sale was rung up, for one that is posted later.
pub async fn active_deals_for_products(
    product_ids: &[u64],
    at: Option<DateTime>,
) -> laravel::Result<BTreeMap<u64, Deal>> {
    let wanted: BTreeSet<u64> = product_ids.iter().copied().filter(|id| *id != 0).collect();
    let mut by_product = BTreeMap::new();
    if wanted.is_empty() {
        return Ok(by_product);
    }

    let listed: Vec<u64> = wanted.iter().copied().collect();
    for deal in active_deals(at).await? {
        let mut products = deal.coverage().await?.covered().await?;
        if listed.len() <= LOOKUP_LIMIT {
            products = products.filter(ids_condition("products.id", &listed));
        }
        for id in products.pluck(Product::id).await? {
            if wanted.contains(&id) {
                by_product.entry(id).or_insert_with(|| deal.clone());
            }
        }
    }

    Ok(by_product)
}

/// The live deal of a product, if it has one.
pub async fn deal_for_product(product_id: u64) -> laravel::Result<Option<Deal>> {
    Ok(active_deals_for_products(&[product_id], None)
        .await?
        .remove(&product_id))
}

pub async fn for_terminal(deal: &Deal) -> laravel::Result<TerminalDeal> {
    Ok(TerminalDeal {
        id: deal.id,
        name: deal.name.clone(),
        discount_type: deal.discount_kind().await?.map(|kind| kind.code),
        discount_value: php::float(deal.discount_value.clone()),
    })
}

/// Changes whenever what the tills should charge may have: a deal starts, ends, is switched or is
/// saved. The deal form touches the deal, as its product groups are rows of their own. `deals`
/// are the live ones.
pub fn version(deals: &[Deal]) -> String {
    let versions: Vec<String> = deals
        .iter()
        .map(|deal| {
            let updated_at = deal.updated_at.map(|at| clock::timestamp(at).to_string());

            format!("{}@{}", deal.id, updated_at.unwrap_or_default())
        })
        .collect();

    Sha1::digest(versions.join("|"))
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

/// The products that each live deal is applied to, by deal id, for a till that has the catalogue
/// already. A product in several deals is listed under the one that wins. `deals` are the live
/// ones, lowest id first.
pub async fn product_ids_by_deal(deals: &[Deal]) -> laravel::Result<BTreeMap<u64, Vec<u64>>> {
    let mut taken = BTreeSet::new();
    let mut by_deal = BTreeMap::new();
    for deal in deals {
        let mut ids = deal
            .coverage()
            .await?
            .covered()
            .await?
            .filter(Product::is_active.eq(true))
            .pluck(Product::id)
            .await?;
        ids.retain(|id| taken.insert(*id));
        by_deal.insert(deal.id, ids);
    }

    Ok(by_deal)
}

/// The other deals that are on at some moment while a deal with these dates is.
pub async fn overlapping(
    starts_at: Option<DateTime>,
    ends_at: Option<DateTime>,
    except_id: Option<u64>,
) -> laravel::Result<Vec<Deal>> {
    let now = clock::now();
    let from = starts_at.filter(|starts| *starts > now).unwrap_or(now);
    let until = ends_at.map(|ends| ends.date().at(23, 59, 59, 0));

    let mut deals = running_between(from, until).await?;
    if let Some(id) = except_id.filter(|id| *id != 0) {
        deals = deals.filter(Deal::id.ne(id));
    }

    deals.with(Deal::groups).order_by(Deal::id).get().await
}

/// What the deal takes off a line. A fixed discount is per unit: Rs. 100 off is Rs. 200 for a
/// line of two. Never more than the line's gross total.
pub async fn compute_discount(deal: &Deal, gross_total: f64, quantity: f64) -> laravel::Result<f64> {
    if gross_total <= 0.0 {
        return Ok(0.0);
    }

    let value = php::float(deal.discount_value.clone());
    let kind = deal.discount_kind().await?;
    let discount = if kind.is_some_and(|kind| kind.code == DiscountType::PERCENTAGE) {
        gross_total * (value / 100.0)
    } else {
        value * quantity
    };

    Ok(php::round(discount.max(0.0).min(gross_total), 2))
}

/// The switched-on deals whose dates touch these. Without `until` the end is open.
async fn running_between(from: DateTime, until: Option<DateTime>) -> laravel::Result<Builder<Deal>> {
    let (starts_at, ends_at) = (col("deals.starts_at"), col("deals.ends_at"));
    let mut deals = Deal::scoped().await?.filter(Deal::is_active.eq(true));
    if let Some(until) = until {
        deals = deals.filter(starts_at.clone().is_null() | starts_at.le(until));
    }

    Ok(deals.filter(ends_at.clone().is_null() | ends_at.ge(from)))
}
