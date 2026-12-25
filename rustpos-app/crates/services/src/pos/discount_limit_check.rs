//! `App\Services\Pos\DiscountLimitCheck`: holds one till sale to the price levels of its goods.
//!
//! - Down to the Cashier Discount Limit, a discount is the cashier's own to give.
//! - Down to the Minimum Selling Price, it needs a discount authorization code, or an approval
//!   password that covers it.
//! - Below that, it's refused, with or without a code.
//!
//! Only what a cashier chooses is held: a line discount, a changed unit price, a discount on the
//! bill. Deals, "Spend & Save" rules, bundle prices, vouchers and points never need a code by
//! themselves, but a manual discount on top of one starts from the price that it already left.
//!
//! A discount on the bill belongs to no item. Its part that falls on the governed goods, by value,
//! must fit in the room that those goods still have between them.

use std::collections::{BTreeSet, HashMap};

use serde::Serialize;
use serde_json::{Value, json};

use super::CheckoutRejected;
use crate::invoice_service::{LineTotals, SaleLine};
use crate::models::User;
use crate::models::catalog::Product;
use crate::models::inventory::StockBatch;
use crate::models::promotions::{DiscountAuthorization, DiscountAuthorizationUse};
use crate::models::sales::Invoice;
use crate::models::settings::ApprovalPassword;
use crate::support::exceptions::{self, Exception};
use crate::support::pricing::PriceLevels;
use crate::support::{lazy, php};
use crate::tenancy::Scoped;
use crate::tenancy::scope::Without;
use crate::{approval_passwords, audit_log, discount_authorization_service, discount_limits};

/// A percentage of an odd price rarely lands on the cent.
const TOLERANCE: f64 = 0.01;

/// A discount that goes below what the cashier may give.
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(untagged)]
pub enum BelowLimit {
    Goods {
        product_id: u64,
        product: String,
        quantity: f64,
        selling: Option<f64>,
        limit: Option<f64>,
        minimum: Option<f64>,
        charged: f64,
        below: f64,
    },
    /// The discount on the bill.
    Bill {
        /// Always `None`.
        product_id: Option<u64>,
        bill_discount: f64,
        most: f64,
        below: f64,
    },
}

impl BelowLimit {
    fn product_id(&self) -> Option<u64> {
        match self {
            Self::Goods { product_id, .. } => Some(*product_id),
            Self::Bill { .. } => None,
        }
    }

    fn below(&self) -> f64 {
        match self {
            Self::Goods { below, .. } | Self::Bill { below, .. } => *below,
        }
    }

    /// The question for a code or a password.
    fn request(&self) -> String {
        match self {
            Self::Bill {
                bill_discount, most, ..
            } => format!(
                "The bill discount of {} is more than a cashier may give on these items ({}). Enter an approval \
                 password or an authorization code.",
                money(*bill_discount),
                money(*most)
            ),
            Self::Goods {
                product,
                charged,
                limit,
                ..
            } => format!(
                "“{product}” at {} is below the cashier discount limit of {}. Enter an approval password or an \
                 authorization code.",
                money(*charged),
                money(limit.unwrap_or(0.0))
            ),
        }
    }

    /// How low the goods may go gives away what they cost, so only `may_know` is told.
    fn refusal(&self, may_know: bool) -> String {
        match self {
            Self::Bill { bill_discount, .. } if !may_know => format!(
                "The bill discount of {} takes these items below their minimum selling price, which no code can allow.",
                money(*bill_discount)
            ),
            Self::Goods { product, charged, .. } if !may_know => format!(
                "“{product}” at {} is below its minimum selling price, which no code can allow.",
                money(*charged)
            ),
            Self::Bill {
                bill_discount, most, ..
            } => format!(
                "The bill discount of {} takes these items below their minimum selling price. The most that can be \
                 given on this bill is {}.",
                money(*bill_discount),
                money(*most)
            ),
            Self::Goods {
                product,
                charged,
                minimum,
                ..
            } => format!(
                "“{product}” cannot be sold at {}: its minimum selling price is {}.",
                money(*charged),
                money(minimum.unwrap_or(0.0))
            ),
        }
    }

    /// For a person to read, so without ids: they mean nothing in another installation.
    fn details(&self, names: &HashMap<u64, String>) -> Value {
        match self {
            Self::Goods {
                product_id,
                product,
                quantity,
                selling,
                limit,
                minimum,
                charged,
                ..
            } => json!({
                "product": names.get(product_id).unwrap_or(product),
                "quantity": quantity,
                "selling": selling,
                "limit": limit,
                "minimum": minimum,
                "charged": charged,
            }),
            Self::Bill { bill_discount, .. } => json!({ "bill_discount": bill_discount }),
        }
    }
}

/// The discounts of a cart that need a code, and those that no code can allow.
#[derive(Clone, Debug, Default, PartialEq, Serialize)]
pub struct Evaluation {
    pub approval: Vec<BelowLimit>,
    pub refused: Vec<BelowLimit>,
}

pub struct DiscountLimitCheck {
    cashier: User,
    branch_id: u64,
    code: Option<String>,
    amended_from_invoice_id: Option<u64>,
    /// By lot, as they are before this sale changes any price.
    levels: HashMap<u64, PriceLevels>,
    authorization: Option<DiscountAuthorization>,
    carried_over: bool,
    approver: Option<ApprovalPassword>,
    below_limit_total: f64,
    approved: Vec<BelowLimit>,
}

impl DiscountLimitCheck {
    /// `code` is an authorization code or an approval password. The check of a sale that replaces
    /// another one names that invoice, whose code covers this sale too.
    pub fn new(cashier: User, branch_id: u64, code: Option<String>, amended_from_invoice_id: Option<u64>) -> Self {
        Self {
            cashier,
            branch_id,
            code,
            amended_from_invoice_id,
            levels: HashMap::new(),
            authorization: None,
            carried_over: false,
            approver: None,
            below_limit_total: 0.0,
            approved: Vec::new(),
        }
    }

    /// Reads the price levels of the goods. Call it before a price change of the same sale is saved
    /// to its lot, or a lower price would lower the levels that it's held to.
    pub async fn snapshot(&mut self, lines: &[SaleLine]) -> laravel::Result<()> {
        let goods = || lines.iter().filter(|line| is_goods(line));
        let product_ids: BTreeSet<u64> = goods().map(|line| line.id("product_id")).collect();
        if product_ids.is_empty() {
            return Ok(());
        }
        let lot_ids: BTreeSet<u64> = goods()
            .filter(|line| line.has("batch_id"))
            .map(|line| line.id("batch_id"))
            .collect();

        let lots = StockBatch::everywhere()
            .await?
            .filter(StockBatch::branch_id.eq(self.branch_id))
            .filter(StockBatch::product_id.is_in(product_ids))
            .filter(StockBatch::id.is_in(lot_ids) | StockBatch::active().await?)
            .get()
            .await?;
        for (lot_id, levels) in discount_limits::for_lots(&lots).await? {
            self.levels.entry(lot_id).or_insert(levels);
        }

        Ok(())
    }

    /// What a cart would need. It decides nothing. The lines are priced from their lots, and
    /// `totals` are theirs.
    pub async fn evaluate(
        &mut self,
        lines: &[SaleLine],
        totals: &[LineTotals],
        bill_discount: f64,
    ) -> laravel::Result<Evaluation> {
        let mut evaluation = Evaluation::default();
        let (mut bill_net, mut governed_net, mut limit_room, mut floor_room) = (0.0, 0.0, 0.0, 0.0);

        for (line, total) in lines.iter().zip(totals) {
            let net = total.line_total;
            bill_net += net;

            let Some(levels) = self.levels_for(line).await? else {
                continue;
            };
            let Some(limit_price) = levels.limit else {
                continue;
            };
            // The price of a quotation was approved when it was confirmed. Only a discount that
            // the cashier adds on top of it is theirs to answer for.
            let has_discount = total.discount_amount > 0.0001;
            if line.quoted_price().is_some() && !has_discount {
                continue;
            }

            let quantity = line.float("quantity");
            let limit = php::round(limit_price * quantity, 2);
            let floor = php::round(levels.minimum.unwrap_or(0.0) * quantity, 2);
            governed_net += net;
            limit_room += (net - limit).max(0.0);
            floor_room += (net - floor).max(0.0);

            let is_reduced = has_discount || line.float("unit_price") < levels.selling.unwrap_or(0.0) - 0.005;
            if !is_reduced || net + TOLERANCE >= limit {
                continue;
            }
            let entry = BelowLimit::Goods {
                product_id: line.id("product_id"),
                product: line.text("product_name").unwrap_or_else(|| "Item".to_owned()),
                quantity,
                selling: levels.selling,
                limit: levels.limit,
                minimum: levels.minimum,
                charged: if quantity > 0.0 {
                    php::round(net / quantity, 2)
                } else {
                    0.0
                },
                below: php::round(limit - net, 2),
            };
            if net + TOLERANCE < floor {
                evaluation.refused.push(entry);
            } else {
                evaluation.approval.push(entry);
            }
        }

        if bill_discount > 0.0001 && governed_net > 0.0 && bill_net > 0.0 {
            let share = php::round(bill_discount * (governed_net / bill_net).min(1.0), 2);
            let entry = |room: f64| BelowLimit::Bill {
                product_id: None,
                bill_discount: php::round(bill_discount, 2),
                most: (room * bill_net / governed_net * 100.0).floor() / 100.0,
                below: php::round((share - limit_room).max(0.0), 2),
            };
            if share > floor_room + TOLERANCE {
                evaluation.refused.push(entry(floor_room));
            } else if share > limit_room + TOLERANCE {
                evaluation.approval.push(entry(limit_room));
            }
        }

        Ok(evaluation)
    }

    /// Lets the sale go on, or refuses it with a [`CheckoutRejected`]. It locks the row of a code
    /// that is needed, so that two tills can't spend it at once.
    pub async fn assert_allowed(
        &mut self,
        lines: &[SaleLine],
        totals: &[LineTotals],
        bill_discount: f64,
    ) -> laravel::Result<()> {
        let Evaluation { approval, refused } = self.evaluate(lines, totals, bill_discount).await?;

        if !refused.is_empty() {
            let mut may_know = false;
            if php::filled(self.code.as_deref()) {
                let all: Vec<BelowLimit> = approval.iter().chain(&refused).cloned().collect();
                may_know = self.authorization_for(&all).await?.is_some() || self.approver.is_some();
            }

            return Err(CheckoutRejected::new(
                refused.iter().map(|entry| entry.refusal(may_know)).collect(),
                CheckoutRejected::DISCOUNT_LIMIT,
                json!({ "needs_code": false }),
            )
            .into());
        }
        if approval.is_empty() {
            return Ok(());
        }

        self.authorization = self.authorization_for(&approval).await?;
        self.below_limit_total = approval.iter().map(BelowLimit::below).sum();
        self.approved = approval;

        Ok(())
    }

    /// Records the code or the password that allowed the sale with its invoice, if one was needed.
    pub async fn spend(&mut self, invoice: &Invoice) -> laravel::Result<()> {
        if self.authorization.is_none() && self.approver.is_none() {
            return Ok(());
        }

        // As the catalogue names them, not as the till sent them.
        let names: Vec<(u64, String)> = Product::with_trashed()
            .await?
            .filter(Product::id.is_in(self.approved.iter().filter_map(BelowLimit::product_id)))
            .select_column(Product::id)
            .add_select(["name"])
            .get()
            .await?;
        let names: HashMap<u64, String> = names.into_iter().collect();
        let details: Vec<Value> = self.approved.iter().map(|entry| entry.details(&names)).collect();
        let details = Value::from(details);

        // A password isn't used up. The audit log is the record of who approved what.
        if let Some(approver) = &mut self.approver {
            approval_passwords::mark_used(approver).await?;
            let mut context = approval_passwords::audit_context(approver).await?;
            context["purpose"] = approval_passwords::purpose_label(approval_passwords::POS_DISCOUNT).into();
            context["invoice"] = invoice.invoice_number.as_str().into();
            context["below_limit_total"] = php::round(self.below_limit_total, 2).into();
            context["details"] = details;
            audit_log::record_with("approval_password.used", invoice, context, Some(self.cashier.id), None).await?;

            return Ok(());
        }
        if let Some(authorization) = &mut self.authorization {
            discount_authorization_service::spend(
                authorization,
                invoice,
                &self.cashier,
                self.below_limit_total,
                &details,
                self.carried_over,
            )
            .await?;
        }

        Ok(())
    }

    pub fn authorization(&self) -> Option<&DiscountAuthorization> {
        self.authorization.as_ref()
    }

    /// Whose approval password allowed the sale, instead of a code.
    pub fn approver(&self) -> Option<&ApprovalPassword> {
        self.approver.as_ref()
    }

    /// The code that allows these discounts. `None` when an approval password was entered instead,
    /// which becomes the [`Self::approver`].
    async fn authorization_for(&mut self, approval: &[BelowLimit]) -> laravel::Result<Option<DiscountAuthorization>> {
        let Some(code) = self.code.clone().filter(|code| php::filled(Some(code))) else {
            if let Some(carried) = self.carried_authorization(approval).await? {
                self.carried_over = true;

                return Ok(Some(carried));
            }

            return Err(CheckoutRejected::new(
                approval.iter().map(BelowLimit::request).collect(),
                CheckoutRejected::DISCOUNT_LIMIT,
                json!({ "needs_code": true }),
            )
            .into());
        };

        self.approver = discount_authorization_service::approver_for(&code, &self.cashier)
            .await
            .map_err(needs_code)?;
        if self.approver.is_some() {
            return Ok(None);
        }
        let authorization = discount_authorization_service::verify(&code, &self.cashier, self.branch_id, true)
            .await
            .map_err(needs_code)?;

        let covers = |entry: &BelowLimit| entry.product_id() == authorization.product_id;
        if authorization.product_id.is_some() && !approval.iter().all(covers) {
            let product: Option<Product> =
                lazy::one_with_trashed(authorization.product.try_loaded(), authorization.product_id).await?;
            let name = product.map_or_else(|| "one product".to_owned(), |product| product.name);

            return Err(refuse_code(format!(
                "That discount authorization code only covers “{name}”."
            )));
        }

        Ok(Some(authorization))
    }

    /// The code that allowed the sale that this one replaces, unless this one goes further below
    /// the limits than that one was allowed to.
    async fn carried_authorization(&self, approval: &[BelowLimit]) -> laravel::Result<Option<DiscountAuthorization>> {
        let Some(invoice_id) = self.amended_from_invoice_id else {
            return Ok(None);
        };
        let spent = DiscountAuthorizationUse::scoped()
            .await?
            .filter(DiscountAuthorizationUse::invoice_id.eq(invoice_id))
            .order_by(DiscountAuthorizationUse::id.desc())
            .first()
            .await?;
        let Some(spent) = spent else {
            return Ok(None);
        };
        let below: f64 = approval.iter().map(BelowLimit::below).sum();
        if below > php::float(spent.below_limit_total.clone()) + TOLERANCE * approval.len() as f64 {
            return Ok(None);
        }

        DiscountAuthorization::scoped_without(Without {
            branch: true,
            ..Default::default()
        })
        .await?
        .find(spent.discount_authorization_id)
        .await
    }

    async fn levels_for(&mut self, line: &SaleLine) -> laravel::Result<Option<PriceLevels>> {
        if !is_goods(line) {
            return Ok(None);
        }
        if !line.has("batch_id") {
            // A quote for a product that never arrived here is held to the lot that its sale would
            // open, which has no id yet.
            return match &line.unopened_lot {
                Some(lot) => Ok(discount_limits::for_lots([lot.as_ref()]).await?.into_values().next()),
                None => Ok(None),
            };
        }

        let lot_id = line.id("batch_id");
        if let Some(levels) = self.levels.get(&lot_id) {
            return Ok(Some(*levels));
        }
        let Some(lot) = StockBatch::everywhere().await?.find(lot_id).await? else {
            return Ok(None);
        };
        let levels = discount_limits::for_lot(&lot).await?;
        self.levels.insert(lot_id, levels);

        Ok(Some(levels))
    }
}

/// A product sold from stock: not a bundle or a part of one, and not an unlisted item.
fn is_goods(line: &SaleLine) -> bool {
    line.has("product_id") && !line.has("product_bundle_id") && !line.has("_bundle_id")
}

/// PHP's `catch (RuntimeException $e)` around the code's own checks.
fn needs_code(error: laravel::Error) -> laravel::Error {
    match error.downcast_ref::<Exception>() {
        Some(exception) if exceptions::is(&error, "RuntimeException") => refuse_code(exception.message.clone()),
        _ => error,
    }
}

fn refuse_code(message: String) -> laravel::Error {
    CheckoutRejected::because(CheckoutRejected::DISCOUNT_LIMIT, message)
        .with_context(json!({ "needs_code": true }))
        .into()
}

fn money(amount: f64) -> String {
    php::number_format(amount, 2)
}
