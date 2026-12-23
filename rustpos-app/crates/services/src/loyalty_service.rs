//! `App\Services\LoyaltyService`: earns, redeems, claws back and expires loyalty points, and
//! moves customers between tiers. It's the only code that writes `customer_loyalty_balances`.
//!
//! Every rate and limit comes from the loyalty program and its tiers and earn rules.

use std::collections::HashMap;

use laravel::db::{self, values};
use laravel::model::{create, update};
use laravel::numeric::Decimal;
use laravel::time::ToSpan;
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::models::customers::Customer;
use crate::models::lookups::{LoyaltyTransactionType, Status};
use crate::models::loyalty::{
    CustomerLoyaltyBalance, LoyaltyEarnRule, LoyaltyPointTransaction, LoyaltyProgram, LoyaltyTier,
};
use crate::models::returns::{ReturnDoc, ReturnItem};
use crate::models::sales::{Invoice, InvoiceItem};
use crate::support::{clock, exceptions, lazy, php, shared};
use crate::tenancy::{Scoped, context, stamps};
use crate::{audit_log, pos_settings};

/// What the till needs to estimate the points of a sale.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct EarnConfig {
    pub base_rate: f64,
    pub min_purchase: f64,
    pub trigger: String,
    pub rules: Vec<EarnConfigRule>,
}

/// A rule of an [`EarnConfig`].
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct EarnConfigRule {
    pub scope_type: String,
    pub scope_id: Option<u64>,
    pub mode: String,
    pub multiplier: f64,
}

/// The program in effect now: switched on, and inside its dates. Every earning and redeeming goes
/// through here, so a program that is switched off or out of its dates stops at once.
///
/// Its last day is a midnight, so the program stops when that day begins.
pub async fn active_program() -> laravel::Result<Option<LoyaltyProgram>> {
    let now = clock::now();
    let (started_at, ended_at) = (db::col("started_at"), db::col("ended_at"));

    LoyaltyProgram::scoped()
        .await?
        .filter(LoyaltyProgram::is_active.eq(true))
        .filter(started_at.clone().is_null() | started_at.le(now))
        .filter(ended_at.clone().is_null() | ended_at.ge(now))
        // MySQL puts a program without a start last, PostgreSQL would put it first.
        .order_by(db::raw!("started_at IS NULL"))
        .order_by(LoyaltyProgram::started_at.desc())
        .order_by(LoyaltyProgram::id)
        .first()
        .await
}

/// Earns points on a completed sale. Nothing happens when loyalty is switched off, when there is
/// no active program, or when the sale is below the program's minimum purchase.
pub async fn earn(customer: &Customer, invoice: &Invoice) -> laravel::Result<Option<LoyaltyPointTransaction>> {
    if !pos_settings::loyalty_enabled().await? {
        return Ok(None);
    }
    let Some(program) = active_program().await? else {
        return Ok(None);
    };
    let is_too_small = php::float(invoice.net_total.clone()) < php::float(program.minimum_purchase_to_earn.clone());
    if is_too_small || invoice.is_legacy || (program.earns_when_paid() && !is_fully_paid(invoice)) {
        return Ok(None);
    }

    shared::transaction(async |_| {
        balance_for(customer, &program).await?;
        // Locked, so that two calls for one invoice don't both earn.
        let mut balance = match locked_balance(customer.id, program.id).await? {
            Some(balance) => balance,
            None => balance_for(customer, &program).await?,
        };

        let earn_type_id = lookup_type(LoyaltyTransactionType::EARN).await?;
        let already_earned = LoyaltyPointTransaction::scoped()
            .await?
            .filter(LoyaltyPointTransaction::invoice_id.eq(invoice.id))
            .filter(LoyaltyPointTransaction::loyalty_transaction_type_id.eq(earn_type_id))
            .filter(LoyaltyPointTransaction::is_reversed.eq(false))
            .exists()
            .await?;
        if already_earned {
            return Ok(None);
        }

        let tier = lazy::one(balance.tier.try_loaded(), balance.tier_id).await?;
        let (points, per_line) = compute_earn(invoice, &program, tier.as_ref()).await?;
        if points <= 0.0 {
            return Ok(None);
        }
        for (item_id, line_points) in per_line {
            InvoiceItem::scoped()
                .await?
                .filter(InvoiceItem::id.eq(item_id))
                .update_values(stamps::touch(values! { loyalty_points: php::decimal(line_points)? }))
                .await?;
        }

        let points_balance = php::float(balance.points_balance.clone()) + points;
        let lifetime_points = php::float(balance.lifetime_points.clone()) + points;
        update!(balance {
            points_balance: decimal(points_balance)?,
            lifetime_points: decimal(lifetime_points)?,
        })
        .await?;

        let validity = program.points_validity_days.filter(|days| *days > 0);
        let transaction = create!(LoyaltyPointTransaction {
            customer_id: customer.id,
            program_id: program.id,
            invoice_id: invoice.id,
            loyalty_transaction_type_id: earn_type_id,
            points: decimal(points)?,
            balance_after: decimal(points_balance)?,
            expires_at: validity.map(|days| clock::today().saturating_add(i64::from(days).days())),
            description: format!("Earned on invoice {}", invoice.invoice_number),
            created_by: context::current().user_id(),
        })
        .await?;

        evaluate_fresh_tier(&balance).await?;

        audit_log::record(
            "loyalty.earned",
            &transaction,
            json!({ "points": php::float_to_string(points), "invoice": invoice.invoice_number }),
        )
        .await?;

        Ok(Some(transaction))
    })
    .await
}

/// The points an invoice earns, in total and per line.
async fn compute_earn(
    invoice: &Invoice,
    program: &LoyaltyProgram,
    tier: Option<&LoyaltyTier>,
) -> laravel::Result<(f64, Vec<(u64, f64)>)> {
    let tier_multiplier = tier.map_or(1.0, |tier| php::float(tier.earn_multiplier.clone()));
    let base_rate = php::float(program.base_earn_rate.clone());

    // Of two rules for the same thing, the last one counts.
    let rules: HashMap<(String, u64), LoyaltyEarnRule> = active_rules(program)
        .await?
        .into_iter()
        .map(|rule| ((rule.scope_type.clone(), rule.scope_id.unwrap_or_default()), rule))
        .collect();
    let items = InvoiceItem::scoped()
        .await?
        .with(InvoiceItem::product)
        .filter(InvoiceItem::invoice_id.eq(invoice.id))
        .get()
        .await?;

    // Discounts on the whole bill are spread over the lines by value.
    let value_of = |item: &InvoiceItem| php::float(item.line_total.clone()) + php::float(item.vat_amount.clone());
    let total_line_value = items.iter().fold(0.0, |total, item| total + value_of(item));
    let payable_ratio = if total_line_value > 0.0 {
        php::float(invoice.net_total.clone()) / total_line_value
    } else {
        0.0
    };

    let mut per_line = Vec::with_capacity(items.len());
    let mut total_points = 0.0;
    for item in &items {
        // Parts of a bundle and unlisted lines earn nothing.
        let is_part = item.product_bundle_id.is_some_and(|id| id != 0);
        let product = item.product.try_loaded().and_then(Option::as_ref);
        let Some(product) = product.filter(|_| !is_part && item.product_id.is_some_and(|id| id != 0)) else {
            per_line.push((item.id, 0.0));
            continue;
        };

        // The rule for the product itself comes first, then the one for its sub category, then
        // the one for its main category.
        let rule = [
            (LoyaltyEarnRule::SCOPE_PRODUCT, Some(product.id)),
            (LoyaltyEarnRule::SCOPE_SUB_CATEGORY, product.sub_category_id),
            (LoyaltyEarnRule::SCOPE_MAIN_CATEGORY, product.main_category_id),
        ]
        .into_iter()
        .filter_map(|(scope, id)| rules.get(&(scope.to_owned(), id.filter(|id| *id != 0)?)))
        .find(|rule| rule.is_currently_active());
        let rule_multiplier = match rule {
            Some(rule) if rule.mode == LoyaltyEarnRule::MODE_EXCLUDE => 0.0,
            Some(rule) => php::float(rule.multiplier.clone()),
            None => 1.0,
        };

        let line_value = value_of(item) * payable_ratio;
        let points = php::round(line_value * base_rate * rule_multiplier * tier_multiplier, 4);
        per_line.push((item.id, points));
        total_points += points;
    }

    Ok((php::round(total_points, 2), per_line))
}

/// Takes back what an invoice earned, when it's deleted or no longer paid.
pub async fn reverse_earn(invoice: &Invoice) -> laravel::Result<()> {
    let earned = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::invoice_id.eq(invoice.id))
        .filter(
            LoyaltyPointTransaction::loyalty_transaction_type_id.eq(lookup_type(LoyaltyTransactionType::EARN).await?),
        )
        .filter(LoyaltyPointTransaction::is_reversed.eq(false))
        .get()
        .await?;

    for transaction in earned {
        reverse_transaction(transaction).await?;
    }

    Ok(())
}

/// Earns an invoice's points again after its total changed.
pub async fn resync(invoice: &Invoice) -> laravel::Result<()> {
    let Some(customer) = customer_of(invoice).await?.filter(|_| !invoice.is_legacy) else {
        return Ok(());
    };
    reverse_earn(invoice).await?;
    earn(&customer, invoice).await?;

    Ok(())
}

/// Earns or takes back points as an invoice becomes paid or stops being paid, for a program that
/// earns on payment. `from` and `to` are payment status codes.
pub async fn on_payment_status_changed(invoice: &Invoice, from: Option<&str>, to: &str) -> laravel::Result<()> {
    // A walk-in sale has nobody to earn points.
    let Some(customer) = customer_of(invoice).await? else {
        return Ok(());
    };
    if !active_program().await?.is_some_and(|program| program.earns_when_paid()) {
        return Ok(());
    }

    match (from == Some(Status::PAID), to == Status::PAID) {
        (false, true) => {
            earn(&customer, invoice).await?;
        }
        (true, false) => reverse_earn(invoice).await?,
        _ => {}
    }

    Ok(())
}

/// Takes back the points that the returned goods had earned.
pub async fn clawback_for_return(return_doc: &ReturnDoc) -> laravel::Result<()> {
    let customer = lazy::one_with_trashed(return_doc.customer.try_loaded(), return_doc.customer_id).await?;
    let Some(customer) = customer else {
        return Ok(());
    };
    let Some(program) = active_program().await? else {
        return Ok(());
    };

    shared::transaction(async |_| {
        balance_for(&customer, &program).await?;
        let Some(mut balance) = locked_balance(customer.id, program.id).await? else {
            return Ok(());
        };

        let clawbacks = clawbacks(return_doc, &program).await?;
        for &(invoice_id, points) in &clawbacks {
            if points <= 0.001 {
                continue;
            }
            let points = php::round(points, 2);
            let points_balance = php::float(balance.points_balance.clone()) - points;
            let lifetime_points = php::float(balance.lifetime_points.clone()) - points;
            update!(balance {
                points_balance: decimal(points_balance)?,
                lifetime_points: decimal(lifetime_points.max(0.0))?,
            })
            .await?;

            create!(LoyaltyPointTransaction {
                customer_id: customer.id,
                program_id: program.id,
                invoice_id,
                loyalty_transaction_type_id: lookup_type(LoyaltyTransactionType::CLAWBACK).await?,
                points: decimal(-points)?,
                balance_after: decimal(points_balance)?,
                reference_type: ReturnDoc::PHP_CLASS,
                reference_id: return_doc.id,
                description: format!("Clawback for return {}", return_doc.return_number),
                created_by: context::current().user_id(),
            })
            .await?;

            evaluate_fresh_tier(&balance).await?;
        }

        let invoice_ids: Vec<u64> = clawbacks.iter().map(|(invoice_id, _)| *invoice_id).collect();
        audit_log::record("loyalty.clawback", return_doc, json!({ "invoice_ids": invoice_ids })).await?;

        Ok(())
    })
    .await
}

/// The points to take back per invoice, in the order of the returned lines.
async fn clawbacks(return_doc: &ReturnDoc, program: &LoyaltyProgram) -> laravel::Result<Vec<(u64, f64)>> {
    let items = match return_doc.items.try_loaded() {
        Some(items) => items.to_vec(),
        None => {
            ReturnItem::scoped()
                .await?
                .filter(ReturnItem::return_id.eq(return_doc.id))
                .get()
                .await?
        }
    };

    let mut clawbacks: Vec<(u64, f64)> = Vec::new();
    for item in &items {
        let Some(invoice_id) = item.invoice_id.filter(|id| *id != 0) else {
            continue;
        };
        let index = clawbacks
            .iter()
            .position(|(known, _)| *known == invoice_id)
            .unwrap_or_else(|| {
                clawbacks.push((invoice_id, 0.0));
                clawbacks.len() - 1
            });

        if let Some(source_id) = item.invoice_item_id.filter(|id| *id != 0) {
            // The line's own points, for the part of it that came back.
            let source = InvoiceItem::scoped().await?.find(source_id).await?;
            let sold = source.and_then(|source| source.loyalty_points.map(|points| (points, source.quantity)));
            if let Some((points, sold)) = sold {
                let (sold, returned) = (php::float(sold), php::float(item.quantity.clone()));
                if sold > 0.0 {
                    clawbacks[index].1 += php::float(points) * (returned / sold);
                }
            }
        } else if let Some(invoice) = Invoice::scoped().await?.find(invoice_id).await? {
            // Without the line, by value.
            let invoice_total = php::float(invoice.net_total);
            let return_total = php::float(item.grand_total.clone());
            if invoice_total > 0.0 {
                clawbacks[index].1 +=
                    return_total * php::float(program.base_earn_rate.clone()) * (return_total / invoice_total);
            }
        }
    }

    Ok(clawbacks)
}

/// Gives back what [`clawback_for_return`] took, when the return is deleted.
pub async fn restore_clawback(return_doc: &ReturnDoc) -> laravel::Result<()> {
    let clawback_type_id = lookup_type(LoyaltyTransactionType::CLAWBACK).await?;
    let taken = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::reference_type.eq(ReturnDoc::PHP_CLASS))
        .filter(LoyaltyPointTransaction::reference_id.eq(return_doc.id))
        .filter(LoyaltyPointTransaction::loyalty_transaction_type_id.eq(clawback_type_id))
        .filter(LoyaltyPointTransaction::is_reversed.eq(false))
        .get()
        .await?;

    for mut transaction in taken {
        shared::transaction(async |_| {
            let balance = locked_balance(transaction.customer_id, transaction.program_id).await?;
            let Some(mut balance) = balance else {
                return Ok(());
            };

            // The points of a clawback are negative.
            let points = php::float(transaction.points.clone());
            update!(balance {
                points_balance: decimal(php::float(balance.points_balance.clone()) - points)?,
                lifetime_points: decimal(php::float(balance.lifetime_points.clone()) - points)?,
            })
            .await?;
            mark_reversed(&mut transaction).await?;

            evaluate_fresh_tier(&balance).await
        })
        .await?;
    }

    Ok(())
}

/// The customer's points that expire within the next `days` days.
pub async fn expiring_within(customer: &Customer, days: i64) -> laravel::Result<f64> {
    let Some(program) = active_program().await? else {
        return Ok(0.0);
    };
    let today = clock::today();
    let points: Option<Decimal> = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::customer_id.eq(customer.id))
        .filter(LoyaltyPointTransaction::program_id.eq(program.id))
        .filter(LoyaltyPointTransaction::is_reversed.eq(false))
        .filter(LoyaltyPointTransaction::expires_at.is_not_null())
        .filter(LoyaltyPointTransaction::expires_at.le(today.saturating_add(days.days())))
        .filter(LoyaltyPointTransaction::expires_at.ge(today))
        .sum(LoyaltyPointTransaction::points)
        .await?;

    Ok(points.map_or(0.0, php::float))
}

/// Spends points at checkout. Returns the money that they are worth.
pub async fn redeem(customer: &Customer, points: f64, invoice: Option<&Invoice>) -> laravel::Result<f64> {
    let program = program_or_fail().await?;
    if points < php::float(program.minimum_points_to_redeem.clone()) {
        return refuse(format!(
            "A minimum of {} points is required to redeem.",
            program.minimum_points_to_redeem.round(2)
        ));
    }

    shared::transaction(async |_| {
        let mut balance = balance_for(customer, &program).await?;
        if php::float(balance.points_balance.clone()) < points {
            return refuse("Insufficient loyalty points balance.");
        }

        let rate = php::float(program.redemption_rate.clone());
        if rate == 0.0 {
            return Err(exceptions::exception("DivisionByZeroError", "Division by zero"));
        }
        let value = php::round(points / rate, 2);
        let points_balance = php::float(balance.points_balance.clone()) - points;
        update!(balance {
            points_balance: decimal(points_balance)?,
        })
        .await?;

        create!(LoyaltyPointTransaction {
            customer_id: customer.id,
            program_id: program.id,
            invoice_id: invoice.map(|invoice| invoice.id),
            loyalty_transaction_type_id: lookup_type(LoyaltyTransactionType::REDEEM).await?,
            points: decimal(-points)?,
            balance_after: decimal(points_balance)?,
            description: match invoice {
                Some(invoice) => format!("Redeemed at checkout on invoice {}", invoice.invoice_number),
                None => "Manual redemption".to_owned(),
            },
            created_by: context::current().user_id(),
        })
        .await?;

        audit_log::record(
            "loyalty.redeemed",
            customer,
            json!({ "points": php::float_to_string(points), "value": php::float_to_string(value) }),
        )
        .await?;

        Ok(value)
    })
    .await
}

/// Takes back everything that a deleted invoice earned, and gives back what was redeemed on it.
pub async fn reverse(invoice: &Invoice) -> laravel::Result<()> {
    let transactions = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::invoice_id.eq(invoice.id))
        .filter(LoyaltyPointTransaction::is_reversed.eq(false))
        .get()
        .await?;

    for transaction in transactions {
        reverse_transaction(transaction).await?;
    }

    Ok(())
}

/// What the till needs to estimate the points of a sale, or `None` without an active program.
pub async fn earn_config() -> laravel::Result<Option<EarnConfig>> {
    let Some(program) = active_program().await? else {
        return Ok(None);
    };
    let rules = active_rules(&program).await?.into_iter().map(|rule| EarnConfigRule {
        scope_type: rule.scope_type,
        scope_id: rule.scope_id,
        mode: rule.mode,
        multiplier: php::float(rule.multiplier),
    });

    Ok(Some(EarnConfig {
        rules: rules.collect(),
        base_rate: php::float(program.base_earn_rate),
        min_purchase: php::float(program.minimum_purchase_to_earn),
        trigger: program.earn_trigger,
    }))
}

/// Moves the balance to the highest tier that its lifetime points reach.
pub async fn evaluate_tier(balance: &mut CustomerLoyaltyBalance) -> laravel::Result<()> {
    let tier = LoyaltyTier::scoped()
        .await?
        .filter(LoyaltyTier::program_id.eq(balance.program_id))
        .filter(LoyaltyTier::min_lifetime_points.le(balance.lifetime_points.clone()))
        .order_by(LoyaltyTier::min_lifetime_points.desc())
        .first()
        .await?;
    let Some(tier) = tier.filter(|tier| Some(tier.id) != balance.tier_id) else {
        return Ok(());
    };

    update!(balance {
        tier_id: tier.id,
        tier_evaluated_at: clock::now(),
    })
    .await?;
    audit_log::record("loyalty.tier_changed", &*balance, json!({ "tier": tier.name })).await?;

    Ok(())
}

/// An administrator's correction, positive or negative.
pub async fn adjust(customer: &Customer, points: f64, description: &str) -> laravel::Result<()> {
    let program = program_or_fail().await?;

    shared::transaction(async |_| {
        let mut balance = balance_for(customer, &program).await?;
        let points_balance = (php::float(balance.points_balance.clone()) + points).max(0.0);
        let lifetime_points = php::float(balance.lifetime_points.clone()) + points.max(0.0);
        update!(balance {
            points_balance: decimal(points_balance)?,
            lifetime_points: decimal(lifetime_points)?,
        })
        .await?;

        create!(LoyaltyPointTransaction {
            customer_id: customer.id,
            program_id: program.id,
            loyalty_transaction_type_id: lookup_type(LoyaltyTransactionType::ADJUST).await?,
            points: decimal(points)?,
            balance_after: decimal(points_balance)?,
            description,
            created_by: context::current().user_id(),
        })
        .await?;

        evaluate_fresh_tier(&balance).await?;

        audit_log::record(
            "loyalty.adjusted",
            customer,
            json!({ "points": php::float_to_string(points), "reason": description }),
        )
        .await?;

        Ok(())
    })
    .await
}

/// Expires the points whose last day has passed. Returns how many earnings that were.
pub async fn expire_due() -> laravel::Result<i64> {
    let expire_type_id = lookup_type(LoyaltyTransactionType::EXPIRE).await?;
    let earn_type_id = lookup_type(LoyaltyTransactionType::EARN).await?;
    let due = LoyaltyPointTransaction::scoped()
        .await?
        .filter(LoyaltyPointTransaction::expires_at.is_not_null())
        .filter(LoyaltyPointTransaction::expires_at.lt(clock::today()))
        .filter(LoyaltyPointTransaction::is_reversed.eq(false))
        .filter(LoyaltyPointTransaction::loyalty_transaction_type_id.is_in([earn_type_id]))
        .get()
        .await?;

    let count = due.len() as i64;
    for mut earned in due {
        shared::transaction(async |_| {
            let Some(mut balance) = locked_balance(earned.customer_id, earned.program_id).await? else {
                return Ok(());
            };

            let available = php::float(balance.points_balance.clone());
            let expiring = php::float(earned.points.clone()).min(available);
            let points_balance = available - expiring;
            update!(balance {
                points_balance: decimal(points_balance)?,
            })
            .await?;

            create!(LoyaltyPointTransaction {
                customer_id: earned.customer_id,
                program_id: earned.program_id,
                loyalty_transaction_type_id: expire_type_id,
                points: decimal(-expiring)?,
                balance_after: decimal(points_balance)?,
                description: "Points expired",
            })
            .await?;

            mark_reversed(&mut earned).await
        })
        .await?;
    }

    Ok(count)
}

async fn program_or_fail() -> laravel::Result<LoyaltyProgram> {
    if !pos_settings::loyalty_enabled().await? {
        return refuse("Loyalty programs are disabled for this workspace.");
    }

    active_program()
        .await?
        .ok_or_else(|| exceptions::runtime("No active loyalty program."))
}

/// Undoes one ledger row. Undoing an earning also lowers the lifetime points.
async fn reverse_transaction(mut transaction: LoyaltyPointTransaction) -> laravel::Result<()> {
    shared::transaction(async |_| {
        let Some(mut balance) = locked_balance(transaction.customer_id, transaction.program_id).await? else {
            return Ok(());
        };

        let points = php::float(transaction.points.clone());
        let lifetime_points = php::float(balance.lifetime_points.clone()) - points.max(0.0);
        update!(balance {
            points_balance: decimal(php::float(balance.points_balance.clone()) - points)?,
            lifetime_points: decimal(lifetime_points.max(0.0))?,
        })
        .await?;
        mark_reversed(&mut transaction).await?;

        evaluate_fresh_tier(&balance).await
    })
    .await
}

async fn mark_reversed(transaction: &mut LoyaltyPointTransaction) -> laravel::Result<()> {
    update!(transaction {
        is_reversed: true,
        reversed_at: clock::now(),
    })
    .await?;

    Ok(())
}

/// `$this->evaluateTier($balance->fresh())`.
async fn evaluate_fresh_tier(balance: &CustomerLoyaltyBalance) -> laravel::Result<()> {
    let mut balance = CustomerLoyaltyBalance::unscoped().find_or_fail(balance.id).await?;

    evaluate_tier(&mut balance).await
}

async fn locked_balance(customer_id: u64, program_id: u64) -> laravel::Result<Option<CustomerLoyaltyBalance>> {
    CustomerLoyaltyBalance::scoped()
        .await?
        .filter(CustomerLoyaltyBalance::customer_id.eq(customer_id))
        .filter(CustomerLoyaltyBalance::program_id.eq(program_id))
        .lock_for_update()
        .first()
        .await
}

/// The customer's balance in the program, which starts at nothing.
async fn balance_for(customer: &Customer, program: &LoyaltyProgram) -> laravel::Result<CustomerLoyaltyBalance> {
    let find = async || {
        CustomerLoyaltyBalance::scoped()
            .await?
            .filter(CustomerLoyaltyBalance::customer_id.eq(customer.id))
            .filter(CustomerLoyaltyBalance::program_id.eq(program.id))
            .first()
            .await
    };
    if let Some(balance) = find().await? {
        return Ok(balance);
    }

    // In a savepoint, because another request may create it at the same moment.
    let created = shared::transaction(async |_| {
        create!(CustomerLoyaltyBalance {
            customer_id: customer.id,
            program_id: program.id,
            points_balance: decimal(0.0)?,
            lifetime_points: decimal(0.0)?,
        })
        .await
    })
    .await;
    match created {
        Err(error) if db::is_unique_violation(&error) => find().await?.ok_or(error),
        created => created,
    }
}

async fn active_rules(program: &LoyaltyProgram) -> laravel::Result<Vec<LoyaltyEarnRule>> {
    LoyaltyEarnRule::scoped()
        .await?
        .filter(LoyaltyEarnRule::program_id.eq(program.id))
        .filter(LoyaltyEarnRule::active())
        .order_by(LoyaltyEarnRule::sort_order)
        .get()
        .await
}

fn is_fully_paid(invoice: &Invoice) -> bool {
    php::float(invoice.balance.clone()) <= 0.001
}

async fn customer_of(invoice: &Invoice) -> laravel::Result<Option<Customer>> {
    lazy::one_with_trashed(invoice.customer.try_loaded(), invoice.customer_id).await
}

async fn lookup_type(code: &str) -> laravel::Result<u64> {
    LoyaltyTransactionType::id_of(code).await?.ok_or_else(|| {
        exceptions::runtime(format!(
            "Loyalty transaction type '{code}' not found. Run: php artisan db:seed --class=LookupSeeder"
        ))
    })
}

/// Calculated points as the `decimal:2` columns hold them.
fn decimal(points: f64) -> laravel::Result<Decimal> {
    Ok(php::decimal(points)?.round(2))
}

fn refuse<T>(message: impl Into<String>) -> laravel::Result<T> {
    Err(exceptions::runtime(message))
}
