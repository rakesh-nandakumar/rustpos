//! What each line sells at: its lot's price, a quotation's, and the deal of the moment.

use std::collections::{BTreeMap, BTreeSet, HashMap};

use laravel::time::civil::DateTime;

use super::lines::{LineTotals, SaleLine};
use super::refuse;
use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::support::php;
use crate::tenancy::{Scoped, context};
use crate::{batch_service, deal_service, negative_stock_lots, pos_settings, vat_settings};

/// Lines as a sale would price them, with their totals.
#[derive(Clone, Debug, Default)]
pub struct QuotedLines {
    pub lines: Vec<SaleLine>,
    pub totals: Vec<LineTotals>,
}

/// Which lots a sale may take.
#[derive(Clone, Copy, Debug, Default)]
pub(super) struct LotRules {
    pub allow_lot_override: bool,
    pub allow_negative_stock: bool,
    /// Whether a product that never arrived here gets a lot, or only a draft of one.
    pub open_missing_lots: bool,
}

/// The lines as [`super::create`] would price and discount them, without selling anything. It's what
/// a discount is checked against before the sale.
///
/// A line whose price the cashier changed (`_pos_price_override`) keeps it: the change only reaches
/// its lot with the sale.
pub async fn quote_lines(
    lines: &[SaleLine],
    branch_id: u64,
    allow_lot_override: bool,
    quoted_prices: Option<&BTreeMap<usize, f64>>,
) -> laravel::Result<QuotedLines> {
    let rules = LotRules {
        allow_lot_override,
        allow_negative_stock: quoted_prices.is_some() || pos_settings::allow_negative_stock().await?,
        open_missing_lots: false,
    };
    let mut priced = with_lot_prices(lines.to_vec(), branch_id, rules).await?;
    for (line, sent) in priced.iter_mut().zip(lines) {
        if line.has("_pos_price_override") {
            line.set("unit_price", php::round(sent.float("unit_price"), 2));
        }
    }
    if let Some(prices) = quoted_prices {
        set_quoted_prices(&mut priced, prices);
    }
    attach_deals(&mut priced, None).await?;

    let vat_enabled = vat_settings::enabled().await?;
    let mut totals = Vec::with_capacity(priced.len());
    for line in &priced {
        totals.push(line.totals(vat_enabled).await?);
    }

    Ok(QuotedLines { lines: priced, totals })
}

/// Sets the prices that a quotation agreed, by the line's place. The mark they leave keeps deals
/// away, and tells the till's discount limits that the price was approved with the quotation.
pub(super) fn set_quoted_prices(lines: &mut [SaleLine], prices: &BTreeMap<usize, f64>) {
    for (index, price) in prices {
        if let Some(line) = lines.get_mut(*index).filter(|line| line.has("product_id")) {
            line.set("unit_price", php::round(*price, 2));
            line.set("_quoted_unit_price", php::round(*price, 2));
        }
    }
}

/// Gives every product line its live deal, and takes away any deal that the caller sent. A sale that
/// was made earlier gets the deals of then: that's what the customer was charged.
pub(super) async fn attach_deals(lines: &mut [SaleLine], sold_at: Option<DateTime>) -> laravel::Result<()> {
    let product_ids: Vec<u64> = lines.iter().map(|line| line.id("product_id")).collect();
    let deals = deal_service::active_deals_for_products(&product_ids, sold_at).await?;

    for line in lines {
        // A bundle has its own price, and a quoted price is the negotiated one already.
        let takes_deals = line.is_product() && !line.has("_bundle_id") && line.quoted_price().is_none();
        let deal = Some(line.id("product_id"))
            .filter(|_| takes_deals)
            .and_then(|id| deals.get(&id));
        let Some(deal) = deal else {
            line.forget(&["deal_id", "deal_name", "deal_discount_amount"]);
            continue;
        };

        let quantity = line.float("quantity");
        let gross = quantity * line.float("unit_price");
        let left = (gross - line.manual_discount(gross)).max(0.0);
        let amount = deal_service::compute_discount(deal, gross, quantity).await?;
        line.set("deal_id", deal.id);
        line.set("deal_name", deal.name.as_str());
        line.set("deal_discount_amount", php::round(amount.max(0.0).min(left), 2));
    }

    Ok(())
}

/// Prices every product line from its lot, so that nobody can sell a product at a price they made
/// up. A line without a lot gets the next one to sell. The lot must belong to the product and the
/// branch, be active, have stock and have a price.
///
/// The branch isn't checked by the usual scope: `branch_id` is the caller's word. Lots of another
/// workspace are never found.
pub(super) async fn with_lot_prices(
    mut lines: Vec<SaleLine>,
    branch_id: u64,
    rules: LotRules,
) -> laravel::Result<Vec<SaleLine>> {
    let product_ids: BTreeSet<u64> = lines
        .iter()
        .filter(|line| line.is_product() && !line.has("_bundle_id"))
        .map(|line| line.id("product_id"))
        .collect();
    if product_ids.is_empty() {
        return Ok(lines);
    }
    let shelf = Shelf::read(&lines, &product_ids, branch_id, rules).await?;

    for line in lines.iter_mut().filter(|line| line.is_product()) {
        let lot = if shelf.batch_tracked.contains(&line.id("product_id")) {
            shelf.lot_for(line).await?
        } else {
            shelf.pool_for(line.id("product_id")).await?
        };

        if lot.id == 0 {
            line.set("batch_id", ());
        } else {
            line.set("batch_id", lot.id);
        }
        line.set("unit_price", lot.sale_price.clone().map_or(0.0, php::float));
        // The caller may have worked these out from its own price.
        line.forget(&["line_total", "vat_amount", "gross_total"]);
        if lot.id == 0 {
            line.unopened_lot = Some(Box::new(lot));
        }
    }

    Ok(lines)
}

/// What a branch has of the products of one sale.
struct Shelf {
    branch_id: u64,
    rules: LotRules,
    batch_tracked: BTreeSet<u64>,
    /// The lots that the lines name.
    named: HashMap<u64, StockBatch>,
    /// The lots that can be sold, by product.
    sellable: HashMap<u64, Vec<StockBatch>>,
    /// The next lot to sell, by product.
    front: HashMap<u64, u64>,
    /// Whether the user has to take the next lot.
    needs_front_lot: bool,
}

impl Shelf {
    async fn read(
        lines: &[SaleLine],
        product_ids: &BTreeSet<u64>,
        branch_id: u64,
        rules: LotRules,
    ) -> laravel::Result<Self> {
        let products = Product::scoped()
            .await?
            .filter(Product::id.is_in(product_ids.iter().copied()))
            .get()
            .await?;
        let mut batch_tracked = BTreeSet::new();
        let mut expiry_tracked = BTreeSet::new();
        for product in &products {
            let tracking = product.tracking().await?;
            if tracking.is_batch_tracked {
                batch_tracked.insert(product.id);
            }
            if tracking.is_expiry_tracked {
                expiry_tracked.insert(product.id);
            }
        }

        let named: BTreeSet<u64> = lines
            .iter()
            .filter(|line| line.has("product_id") && line.has("batch_id"))
            .map(|line| line.id("batch_id"))
            .collect();
        let named = if named.is_empty() {
            Vec::new()
        } else {
            StockBatch::everywhere()
                .await?
                .with(StockBatch::status)
                .filter(StockBatch::id.is_in(named))
                .get()
                .await?
        };

        let mut lots = StockBatch::everywhere()
            .await?
            .with(StockBatch::status)
            .filter(StockBatch::product_id.is_in(product_ids.iter().copied()))
            .filter(StockBatch::branch_id.eq(branch_id))
            .filter(StockBatch::active().await?)
            .filter(StockBatch::sale_price.is_not_null());
        if !rules.allow_negative_stock {
            lots = lots.filter(StockBatch::available_quantity.gt(php::decimal(0.0)?));
        }
        let mut sellable: HashMap<u64, Vec<StockBatch>> = HashMap::new();
        for lot in lots.get().await? {
            sellable.entry(lot.product_id).or_default().push(lot);
        }

        let mut front = HashMap::new();
        for id in product_ids {
            let is_expiry_tracked = Some(expiry_tracked.contains(id));
            let lot_id =
                batch_service::front_lot_id(*id, branch_id, is_expiry_tracked, rules.allow_negative_stock).await?;
            if let Some(lot_id) = lot_id {
                front.insert(*id, lot_id);
            }
        }

        let may_override = match context::current().web_user() {
            _ if rules.allow_lot_override => true,
            Some(user) => user.has_permission_to("inventory_batches.override").await?,
            None => false,
        };

        Ok(Self {
            branch_id,
            rules,
            batch_tracked,
            named: named.into_iter().map(|lot| (lot.id, lot)).collect(),
            sellable,
            front,
            needs_front_lot: !may_override,
        })
    }

    fn sellable(&self, product_id: u64) -> &[StockBatch] {
        self.sellable.get(&product_id).map_or(&[], Vec::as_slice)
    }

    /// The lot of a product without batch tracking, whose lots are one pool. The newest sets the
    /// price, and of those made in the same second the last one.
    async fn pool_for(&self, product_id: u64) -> laravel::Result<StockBatch> {
        let lots = self.sellable(product_id);
        let newest = lots.iter().max_by_key(|lot| (lot.created_at, lot.id)).cloned();
        let lot = match newest {
            Some(lot) => Some(lot),
            None => batch_service::unified_batch_for(product_id, self.branch_id).await?,
        };
        let lot = self.or_negative_stock_lot(lot, product_id).await?;

        let held: f64 = lots.iter().map(available).sum();
        self.check(&lot, product_id, held).await?;

        Ok(lot)
    }

    /// The lot that a line of a batch-tracked product names, or else the next one to sell.
    async fn lot_for(&self, line: &SaleLine) -> laravel::Result<StockBatch> {
        let product_id = line.id("product_id");
        let lot = if line.id("batch_id") > 0 {
            match self.named.get(&line.id("batch_id")) {
                Some(lot) => lot.clone(),
                None => return no_lot(product_id),
            }
        } else {
            let lots = self.sellable(product_id);
            let front = self.front.get(&product_id);
            let next = lots.iter().find(|lot| Some(&lot.id) == front).or(lots.first());

            self.or_negative_stock_lot(next.cloned(), product_id).await?
        };
        self.check(&lot, product_id, available(&lot)).await?;

        let is_next = self.front.get(&product_id).is_none_or(|front| *front == lot.id);
        if self.needs_front_lot && !is_next {
            return refuse(format!(
                "Lot {} is not the next lot to sell from. Selecting another lot requires the 'override batch \
                 selection' permission.",
                number(&lot)
            ));
        }

        Ok(lot)
    }

    /// A product that never arrived at this branch has no lot. A workspace that sells into negative
    /// stock prices it from its supplier prices.
    async fn or_negative_stock_lot(&self, lot: Option<StockBatch>, product_id: u64) -> laravel::Result<StockBatch> {
        let lot = match lot {
            None if self.rules.allow_negative_stock => {
                let open = self.rules.open_missing_lots;

                Box::pin(negative_stock_lots::lot_for(product_id, self.branch_id, open, None)).await?
            }
            lot => lot,
        };

        match lot {
            Some(lot) => Ok(lot),
            None => no_lot(product_id),
        }
    }

    async fn check(&self, lot: &StockBatch, product_id: u64, held: f64) -> laravel::Result<()> {
        if lot.product_id != product_id {
            return refuse(format!("Lot #{} does not belong to product #{product_id}.", lot.id));
        }
        if lot.branch_id != self.branch_id {
            return refuse(format!("Lot {} does not belong to this branch.", number(lot)));
        }
        if !lot.is_active().await? || (!self.rules.allow_negative_stock && held <= 0.0) {
            return refuse(format!("Lot {} is not available for sale.", number(lot)));
        }
        if lot.sale_price.is_none() {
            return refuse(format!("Lot {} has no price on file.", number(lot)));
        }

        Ok(())
    }
}

fn no_lot<T>(product_id: u64) -> laravel::Result<T> {
    refuse(format!(
        "Product #{product_id} cannot be sold: no sellable lot at this branch."
    ))
}

fn available(lot: &StockBatch) -> f64 {
    php::float(lot.available_quantity.clone())
}

fn number(lot: &StockBatch) -> &str {
    &lot.internal_batch_number
}
