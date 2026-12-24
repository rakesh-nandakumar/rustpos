//! `App\Services\CashierMaxDiscount`: the discount the till takes off an item as soon as it's rung
//! up. It is the product's Max. Cashier Discount for the supplier that the lot came from.
//!
//! It never goes below the lot's Cashier Discount Limit, so ringing an item up never needs an
//! approval. A lot without a receipt takes the product's discount only when one supplier has one.
//! It's always an amount off each unit: a percentage is worked out on the lot's Selling Price.

use std::collections::{BTreeSet, HashMap};

use data::models::catalog::ProductSupplier;
use data::models::inventory::StockBatch;
use data::services::price_settings;
use data::support::{mixed, php, shared};
use data::tenancy::Scoped;
use laravel::db::col;
use laravel::numeric::Decimal;

use crate::discount_limits;

/// What the discount depends on in a lot, which the till reads without loading the lot itself.
#[derive(Clone, Copy, Debug, Default, PartialEq)]
pub struct Lot {
    pub product_id: u64,
    pub grn_id: Option<u64>,
    pub sale_price: Option<f64>,
}

impl From<&StockBatch> for Lot {
    fn from(lot: &StockBatch) -> Self {
        Self {
            product_id: lot.product_id,
            grn_id: lot.grn_id,
            sale_price: mixed::decimal(&lot.sale_price),
        }
    }
}

/// The discounts of a set of lots, from [`resolver`].
#[derive(Clone, Debug, Default)]
pub struct Resolver {
    /// By product id.
    rules: HashMap<u64, Vec<ProductSupplier>>,
    /// By receipt (GRN) id.
    suppliers: HashMap<u64, Option<u64>>,
}

impl Resolver {
    /// The amount off each unit of a lot, given its Cashier Discount Limit.
    pub fn amount(&self, lot: impl Into<Lot>, limit: Option<f64>) -> Option<f64> {
        let lot = lot.into();
        let rules = self.rules.get(&lot.product_id)?;
        let supplier = lot
            .grn_id
            .and_then(|grn_id| self.suppliers.get(&grn_id).copied().flatten());
        let rule = match (supplier, &rules[..]) {
            (Some(supplier), rules) => rules.iter().find(|rule| rule.supplier_id == supplier),
            (None, [only]) => Some(only),
            (None, _) => None,
        }?;

        amount(rule, lot.sale_price.unwrap_or_default(), limit)
    }
}

/// Reads what the discounts of these lots depend on. While tills aren't held to discount limits,
/// or costs are entered instead of calculated, no lot has a discount.
pub async fn resolver(lots: impl IntoIterator<Item: Into<Lot>>) -> laravel::Result<Resolver> {
    let lots: Vec<Lot> = lots.into_iter().map(Into::into).collect();
    if lots.is_empty() || !discount_limits::enabled().await? || !price_settings::cost_calculated().await? {
        return Ok(Resolver::default());
    }

    let product_ids: BTreeSet<u64> = lots.iter().map(|lot| lot.product_id).collect();
    let mut rules: HashMap<u64, Vec<ProductSupplier>> = HashMap::new();
    for rule in ProductSupplier::scoped()
        .await?
        .filter(ProductSupplier::product_id.is_in(product_ids))
        .filter(ProductSupplier::sale_price.is_not_null())
        .filter(ProductSupplier::max_discount.gt(Decimal::from(0)))
        .get()
        .await?
    {
        rules.entry(rule.product_id).or_default().push(rule);
    }
    let grn_ids: BTreeSet<u64> = lots.iter().filter_map(|lot| lot.grn_id).collect();
    if rules.is_empty() || grn_ids.is_empty() {
        return Ok(Resolver {
            rules,
            suppliers: HashMap::new(),
        });
    }

    // The lots come from this workspace, so their receipts do too.
    let suppliers = shared::table("grns")
        .filter(col("id").is_in(grn_ids))
        .select(["id", "supplier_id"])
        .get::<(u64, Option<u64>)>()
        .await?
        .into_iter()
        .collect();

    Ok(Resolver { rules, suppliers })
}

/// The discount of each lot, by lot id. Lots with none are left out.
pub async fn for_lots(lots: &[StockBatch]) -> laravel::Result<HashMap<u64, f64>> {
    let resolver = resolver(lots).await?;
    if resolver.rules.is_empty() {
        return Ok(HashMap::new());
    }
    let levels = discount_limits::for_lots(lots).await?;

    Ok(lots
        .iter()
        .filter_map(|lot| {
            let limit = levels.get(&lot.id).and_then(|levels| levels.limit);

            Some((lot.id, resolver.amount(lot, limit)?))
        })
        .collect())
}

/// The amount off each unit, kept inside the room down to the limit.
fn amount(rule: &ProductSupplier, selling: f64, limit: Option<f64>) -> Option<f64> {
    if selling <= 0.0 {
        return None;
    }

    let value = mixed::decimal(&rule.max_discount).unwrap_or_default();
    let amount = if rule.max_discount_type == "percentage" {
        selling * value / 100.0
    } else {
        value
    };
    let room = limit.map_or(selling, |limit| selling - limit);
    let amount = php::round(amount.min(room), 2);

    (amount > 0.0).then_some(amount)
}
