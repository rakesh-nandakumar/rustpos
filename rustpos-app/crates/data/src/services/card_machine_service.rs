//! `App\Services\CardMachineService`: what each card machine should pay out. Every card payment,
//! refund, correction and settlement is a movement in its ledger, and the balance is their sum.
//!
//! It lives in this crate because the hooks of [`Transaction`] call it.

use std::collections::BTreeMap;

use laravel::db::{self, col};
use laravel::model::create;
use laravel::numeric::Decimal;
use laravel::time::civil::DateTime;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::models::lookups::PaymentMethod;
use crate::models::returns::ReturnDoc;
use crate::models::sales::{CardMachine, CardMachineMovement, CardMachineSettlement, Invoice, PosSession, Transaction};
use crate::services::{audit_log, document_number_service};
use crate::support::json::truthy;
use crate::support::reason_options::{self, Options};
use crate::support::{clock, exceptions, mixed, php, shared};
use crate::tenancy::{Scoped, context};

const LEDGER: &str = "card_machine_movements";

/// Whether a branch has card machines, so that a card payment must say which one took it.
pub async fn requires_machine(branch_id: Option<u64>) -> laravel::Result<bool> {
    let Some(branch_id) = branch_id else {
        return Ok(false);
    };

    Ok(!CardMachine::active_for_branch(branch_id).await?.is_empty())
}

/// The machine that a card was paid on. `required` refuses a payment without one, when the branch
/// has any.
pub async fn machine_for_payment(
    machine_id: &Value,
    branch_id: Option<u64>,
    required: bool,
) -> laravel::Result<Option<CardMachine>> {
    let id = match machine_id {
        Value::String(text) => php::int(text),
        id => mixed::float(id) as i64,
    };
    if id == 0 {
        if required && requires_machine(branch_id).await? {
            return Err(exceptions::runtime("Choose the card machine the card was paid on."));
        }

        return Ok(None);
    }

    let machine = CardMachine::everywhere()
        .await?
        .find(u64::try_from(id).unwrap_or_default())
        .await?
        .ok_or_else(|| exceptions::runtime("That card machine no longer exists. Choose another one."))?;
    if branch_id.is_some_and(|branch_id| machine.branch_id != Some(branch_id)) {
        return Err(exceptions::runtime(format!(
            "Card machine {} belongs to another branch. Choose one of this branch's machines.",
            machine.name
        )));
    }

    Ok(Some(machine))
}

/// Adds a card payment to its machine's balance.
pub async fn record_payment(transaction: &Transaction, invoice: Option<&Invoice>) -> laravel::Result<()> {
    let amount = php::float(transaction.amount.clone());
    let Some(card_machine_id) = transaction.card_machine_id.filter(|_| amount > 0.001) else {
        return Ok(());
    };

    create!(CardMachineMovement {
        card_machine_id,
        r#type: CardMachineMovement::IN,
        source: CardMachineMovement::SOURCE_SALE,
        amount: money(amount)?,
        transaction_id: transaction.id,
        invoice_id: invoice.map(|invoice| invoice.id),
        pos_session_id: invoice
            .and_then(|invoice| invoice.pos_session_id)
            .or(transaction.pos_session_id),
        reference: transaction.reference.clone(),
        note: match invoice {
            Some(invoice) => format!("Sale {}", invoice.invoice_number),
            None => format!("Payment {}", transaction.transaction_number),
        },
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await?;

    Ok(())
}

/// Takes a deleted payment off its machine.
pub async fn reverse_transaction(transaction: &Transaction) -> laravel::Result<()> {
    sync(transaction, true, false).await
}

/// Puts a restored payment back on its machine.
pub async fn restore_transaction(transaction: &Transaction) -> laravel::Result<()> {
    sync(transaction, false, false).await
}

/// Moves the balance after a payment's amount, method or machine was changed.
pub async fn sync_corrected(transaction: &Transaction) -> laravel::Result<()> {
    sync(transaction, false, true).await
}

/// Writes the movements that take each machine from what the ledger holds for the payment to what
/// it should hold now.
async fn sync(transaction: &Transaction, is_gone: bool, is_corrected: bool) -> laravel::Result<()> {
    let is_gone = is_gone || transaction.deleted_at.is_some();
    let method = PaymentMethod::scoped()
        .await?
        .find(transaction.payment_method_id)
        .await?;
    let is_card = method.is_some_and(|method| method.code == PaymentMethod::CARD);
    let amount = php::float(transaction.amount.clone());
    let should = transaction
        .card_machine_id
        .filter(|_| !is_gone && is_card && amount > 0.001)
        .map(|machine_id| (machine_id, php::round(amount, 2)));
    let standing = standing_by_machine(transaction).await?;

    // The payment's first entry names the sale and the shift it belongs to, so a correction counts
    // for the same shift.
    let original = CardMachineMovement::scoped()
        .await?
        .filter(CardMachineMovement::transaction_id.eq(transaction.id))
        .filter(CardMachineMovement::source.eq(CardMachineMovement::SOURCE_SALE))
        .order_by(CardMachineMovement::id.asc())
        .first()
        .await?;
    let what = if is_gone {
        "reversed"
    } else if original.is_none() {
        "taken"
    } else if is_corrected {
        "corrected"
    } else {
        "restored"
    };
    let original_note = original
        .as_ref()
        .and_then(|original| original.note.as_deref())
        .filter(|note| !php::empty(Some(note)))
        .map(|note| format!(" ({note})"))
        .unwrap_or_default();

    let mut machine_ids: Vec<u64> = standing.keys().copied().collect();
    machine_ids.extend(should.map(|(id, _)| id).filter(|id| !standing.contains_key(id)));
    for machine_id in machine_ids {
        let target = should
            .filter(|(id, _)| *id == machine_id)
            .map_or(0.0, |(_, amount)| amount);
        let difference = php::round(target - standing.get(&machine_id).copied().unwrap_or_default(), 2);
        if difference.abs() <= 0.001 {
            continue;
        }

        let is_in = difference > 0.0;
        create!(CardMachineMovement {
            card_machine_id: machine_id,
            r#type: if is_in {
                CardMachineMovement::IN
            } else {
                CardMachineMovement::OUT
            },
            source: if is_in {
                CardMachineMovement::SOURCE_SALE
            } else {
                CardMachineMovement::SOURCE_REVERSAL
            },
            amount: money(difference.abs())?,
            transaction_id: transaction.id,
            invoice_id: original.as_ref().and_then(|original| original.invoice_id),
            pos_session_id: original
                .as_ref()
                .and_then(|original| original.pos_session_id)
                .or(transaction.pos_session_id),
            reference: transaction.reference.clone(),
            note: format!("Payment {} {what}{original_note}", transaction.transaction_number),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
    }

    Ok(())
}

/// What the ledger holds for a payment on each machine.
async fn standing_by_machine(transaction: &Transaction) -> laravel::Result<BTreeMap<u64, f64>> {
    let rows: Vec<(u64, Option<Decimal>)> = shared::table(LEDGER)
        .filter(col("transaction_id").eq(transaction.id))
        .group_by(["card_machine_id"])
        .select([
            db::raw!("card_machine_id"),
            db::raw!(
                "SUM(CASE WHEN source = 'sale' THEN amount ELSE 0 END) \
                 - SUM(CASE WHEN source = 'reversal' THEN amount ELSE 0 END)"
            ),
        ])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .map(|(id, standing)| (id, php::round(sum(standing), 2)))
        .collect())
}

/// Takes money given back on a card off the machine it was given back with.
pub async fn record_refund(
    return_doc: &ReturnDoc,
    machine: &CardMachine,
    amount: f64,
    pos_session_id: Option<u64>,
) -> laravel::Result<()> {
    if amount <= 0.001 {
        return Ok(());
    }

    create!(CardMachineMovement {
        card_machine_id: machine.id,
        r#type: CardMachineMovement::OUT,
        source: CardMachineMovement::SOURCE_REFUND,
        amount: money(amount)?,
        return_id: return_doc.id,
        pos_session_id,
        note: format!("Return {}", return_doc.return_number),
        created_by: context::current().user_id(),
        created_at: clock::now(),
    })
    .await?;

    Ok(())
}

/// Undoes the card refunds of a deleted return.
pub async fn reverse_refund(return_doc: &ReturnDoc) -> laravel::Result<()> {
    let refunds: Vec<(u64, Option<Decimal>)> = shared::table(LEDGER)
        .filter(col("return_id").eq(return_doc.id))
        .filter(col("source").eq(CardMachineMovement::SOURCE_REFUND))
        .group_by(["card_machine_id"])
        .select([
            db::raw!("card_machine_id"),
            db::raw!("SUM(CASE WHEN type = 'out' THEN amount ELSE -amount END)"),
        ])
        .get()
        .await?;

    for (card_machine_id, standing) in refunds {
        let standing = sum(standing);
        if standing <= 0.001 {
            continue;
        }

        create!(CardMachineMovement {
            card_machine_id,
            r#type: CardMachineMovement::IN,
            source: CardMachineMovement::SOURCE_REFUND,
            amount: money(standing)?,
            return_id: return_doc.id,
            note: format!("Return {} deleted — card refund reversed", return_doc.return_number),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
    }

    Ok(())
}

/// Corrects a machine's balance by hand. `direction` is `in` or `out`.
pub async fn adjust(
    machine: &CardMachine,
    direction: &str,
    amount: f64,
    reason: Option<&str>,
    note: Option<&str>,
) -> laravel::Result<CardMachineMovement> {
    if ![CardMachineMovement::IN, CardMachineMovement::OUT].contains(&direction) {
        return Err(exceptions::runtime(
            "Choose whether the adjustment adds to the machine or takes off it.",
        ));
    }
    let amount = php::round(amount, 2);
    if amount <= 0.0 {
        return Err(exceptions::runtime("The adjustment must be greater than zero."));
    }
    let options = reason_options::card_machine_adjustment();
    let (reason, note) = explained(reason, note, options, "Choose why the balance is being adjusted.")?;

    shared::transaction(async |_| {
        let machine = lock(machine).await?;
        if direction == CardMachineMovement::OUT {
            let available = expected_balance(machine.id, None).await?;
            if amount > available + 0.001 {
                return Err(exceptions::runtime(format!(
                    "Cannot take off more than the machine's expected balance of {}.",
                    php::number_format(available, 2)
                )));
            }
        }

        let movement = create!(CardMachineMovement {
            card_machine_id: machine.id,
            r#type: direction,
            source: CardMachineMovement::SOURCE_ADJUSTMENT,
            amount: money(amount)?,
            reason: reason.clone(),
            note: reason_options::combine(reason.as_deref(), note.as_deref(), options),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
        audit_log::record(
            "card_machine.adjusted",
            &machine,
            json!({
                "direction": direction,
                "amount": php::float_to_string(amount),
                "reason": movement.note,
                "balance_after": php::float_to_string(expected_balance(machine.id, None).await?),
            }),
        )
        .await?;

        Ok(movement)
    })
    .await
}

/// Records what the bank paid out for a machine's batch. `data` is what the form sent.
pub async fn settle(machine: &CardMachine, data: &Value) -> laravel::Result<CardMachineSettlement> {
    let settled = php::round(mixed::float(&data["settled_amount"]), 2);
    let fee = php::round(mixed::float(&data["fee_amount"]), 2);
    if settled < 0.0 {
        return Err(exceptions::runtime("The settled amount cannot be negative."));
    }
    if fee < 0.0 || fee > settled + 0.001 {
        return Err(exceptions::runtime(
            "The bank commission must be between zero and the settled amount.",
        ));
    }

    shared::transaction(async |_| {
        let machine = lock(machine).await?;

        settle_locked(&machine, data, settled, fee).await
    })
    .await
}

async fn settle_locked(
    machine: &CardMachine,
    data: &Value,
    settled: f64,
    fee: f64,
) -> laravel::Result<CardMachineSettlement> {
    let options = reason_options::card_machine_variance();
    let expected = expected_balance(machine.id, None).await?;
    if settled <= 0.001 && expected.abs() <= 0.001 {
        return Err(exceptions::runtime(format!(
            "Card machine {} has nothing to settle.",
            machine.name
        )));
    }

    let mut variance = php::round(settled - expected, 2);
    let mut reason = None;
    let mut note = filled(&data["note"]);
    if variance.abs() > 0.001 {
        let missing = format!(
            "The settled amount ({}) does not match the expected balance ({}). Choose a reason for the {}.",
            php::number_format(settled, 2),
            php::number_format(expected, 2),
            if variance > 0.0 { "surplus" } else { "shortfall" }
        );
        (reason, note) = explained(Some(&mixed::text(&data["reason"])), note.as_deref(), options, &missing)?;
    } else {
        variance = 0.0;
    }
    // Only a shortfall can wait for the next batch. A surplus is money the ledger never knew
    // about, so it's always explained now.
    let carried = if variance < 0.0 && truthy(&data["carry_forward"]) {
        php::round(-variance, 2)
    } else {
        0.0
    };

    let settlement = create!(CardMachineSettlement {
        settlement_number: document_number_service::next("card_settlement").await?,
        card_machine_id: machine.id,
        branch_id: machine.branch_id,
        batch_number: filled(&data["batch_number"]),
        expected_amount: money(expected)?,
        settled_amount: money(settled)?,
        variance: money(variance)?,
        carried_forward: money(carried)?,
        fee_amount: money(fee)?,
        net_amount: money(settled - fee)?,
        reason: reason.clone(),
        note: note.clone(),
        bank_reference: filled(&data["bank_reference"]),
        settled_at: settled_at(&data["settled_at"])?,
        settled_by: context::current().user_id(),
    })
    .await?;
    let reference = settlement
        .batch_number
        .as_ref()
        .filter(|number| !php::empty(Some(number)))
        .map(|number| format!("Batch {number}"));

    if settled > 0.001 {
        create!(CardMachineMovement {
            card_machine_id: machine.id,
            r#type: CardMachineMovement::OUT,
            source: CardMachineMovement::SOURCE_SETTLEMENT,
            amount: money(settled)?,
            settlement_id: settlement.id,
            reference: reference.clone(),
            note: format!("Settlement {}", settlement.settlement_number),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
    }
    let explanation = reason_options::combine(reason.as_deref(), note.as_deref(), options);
    if variance.abs() > 0.001 && carried <= 0.001 {
        create!(CardMachineMovement {
            card_machine_id: machine.id,
            r#type: if variance > 0.0 {
                CardMachineMovement::IN
            } else {
                CardMachineMovement::OUT
            },
            source: CardMachineMovement::SOURCE_VARIANCE,
            amount: money(variance.abs())?,
            settlement_id: settlement.id,
            reason,
            reference,
            note: explanation.clone(),
            created_by: context::current().user_id(),
            created_at: clock::now(),
        })
        .await?;
    }

    audit_log::record(
        "card_machine.settled",
        machine,
        json!({
            "settlement": settlement.settlement_number,
            "expected": php::float_to_string(expected),
            "settled": php::float_to_string(settled),
            "variance": php::float_to_string(variance),
            "carried_forward": php::float_to_string(carried),
            "fee": php::float_to_string(fee),
            "reason": explanation,
        }),
    )
    .await?;

    Ok(settlement)
}

/// What the bank should still pay out for a machine, or what it was before `as_of`.
pub async fn expected_balance(machine_id: u64, as_of: Option<DateTime>) -> laravel::Result<f64> {
    let mut movements = shared::table(LEDGER).filter(col("card_machine_id").eq(machine_id));
    if let Some(as_of) = as_of {
        movements = movements.filter(col("created_at").lt(as_of));
    }
    let sums: Option<(Option<Decimal>, Option<Decimal>)> = movements
        .select([
            db::raw!("SUM(CASE WHEN type = 'in' THEN amount ELSE 0 END)"),
            db::raw!("SUM(CASE WHEN type = 'out' THEN amount ELSE 0 END)"),
        ])
        .first()
        .await?;
    let (money_in, money_out) = sums.unwrap_or_default();

    Ok(php::round(sum(money_in) - sum(money_out), 2))
}

/// [`expected_balance`] of several machines, by id.
pub async fn expected_balances(machine_ids: &[u64]) -> laravel::Result<BTreeMap<u64, f64>> {
    let mut balances: BTreeMap<u64, f64> = machine_ids.iter().map(|id| (*id, 0.0)).collect();
    if machine_ids.is_empty() {
        return Ok(balances);
    }

    let rows: Vec<(u64, Option<Decimal>)> = shared::table(LEDGER)
        .filter(col("card_machine_id").is_in(machine_ids.to_vec()))
        .group_by(["card_machine_id"])
        .select([
            db::raw!("card_machine_id"),
            db::raw!("SUM(CASE WHEN type = 'in' THEN amount ELSE -amount END)"),
        ])
        .get()
        .await?;
    balances.extend(rows.into_iter().map(|(id, balance)| (id, php::round(sum(balance), 2))));

    Ok(balances)
}

/// A machine's ledger over a period, added up by kind.
#[derive(Clone, Copy, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Statement {
    pub opening: f64,
    pub sales: f64,
    pub reversals: f64,
    pub refunds: f64,
    pub net_sales: f64,
    pub adjustments_in: f64,
    pub adjustments_out: f64,
    pub settlements: f64,
    pub variance_in: f64,
    pub variance_out: f64,
    pub closing: f64,
    pub count: i64,
}

pub async fn statement(
    machine: &CardMachine,
    from: Option<DateTime>,
    to: Option<DateTime>,
) -> laravel::Result<Statement> {
    let mut movements = shared::table(LEDGER).filter(col("card_machine_id").eq(machine.id));
    if let Some(from) = from {
        movements = movements.filter(col("created_at").ge(from));
    }
    if let Some(to) = to {
        movements = movements.filter(col("created_at").le(to));
    }
    let rows: Vec<(String, String, i64, Option<Decimal>)> = movements
        .group_by(["source", "type"])
        .select([
            db::raw!("source"),
            db::raw!("type"),
            db::raw!("COUNT(*)"),
            db::raw!("SUM(amount)"),
        ])
        .get()
        .await?;

    let total = |source: Option<&str>, kind: Option<&str>| -> f64 {
        rows.iter()
            .filter(|row| source.is_none_or(|source| row.0 == source) && kind.is_none_or(|kind| row.1 == kind))
            .map(|row| sum(row.3.clone()))
            .sum()
    };
    let of = |source: &str, kind: Option<&str>| php::round(total(Some(source), kind), 2);
    let (money_in, money_out) = (Some(CardMachineMovement::IN), Some(CardMachineMovement::OUT));
    let opening = match from {
        Some(from) => expected_balance(machine.id, Some(from)).await?,
        None => 0.0,
    };
    let sales = of(CardMachineMovement::SOURCE_SALE, None);
    let reversals = of(CardMachineMovement::SOURCE_REVERSAL, None);
    // When its return is deleted, a refund comes back in as another refund.
    let refunds = php::round(
        of(CardMachineMovement::SOURCE_REFUND, money_out) - of(CardMachineMovement::SOURCE_REFUND, money_in),
        2,
    );

    Ok(Statement {
        opening: php::round(opening, 2),
        sales,
        reversals,
        refunds,
        net_sales: php::round(sales - reversals - refunds, 2),
        adjustments_in: of(CardMachineMovement::SOURCE_ADJUSTMENT, money_in),
        adjustments_out: of(CardMachineMovement::SOURCE_ADJUSTMENT, money_out),
        settlements: of(CardMachineMovement::SOURCE_SETTLEMENT, None),
        variance_in: of(CardMachineMovement::SOURCE_VARIANCE, money_in),
        variance_out: of(CardMachineMovement::SOURCE_VARIANCE, money_out),
        closing: php::round(opening + total(None, money_in) - total(None, money_out), 2),
        count: rows.iter().map(|row| row.2).sum(),
    })
}

/// What has built up on a machine since it was last settled.
#[derive(Clone, Debug)]
pub struct SinceSettlement {
    pub last: Option<CardMachineSettlement>,
    pub brought_forward: f64,
    pub sales: f64,
    pub reversals: f64,
    pub refunds: f64,
    pub adjustments: f64,
    pub expected: f64,
    pub since: Option<DateTime>,
    /// The number of card sales.
    pub count: i64,
}

pub async fn since_last_settlement(machine: &CardMachine) -> laravel::Result<SinceSettlement> {
    let last = CardMachineSettlement::unscoped()
        .filter(CardMachineSettlement::card_machine_id.eq(machine.id))
        .order_by(CardMachineSettlement::id.desc())
        .first()
        .await?;
    let settled_until = match &last {
        Some(last) => CardMachineMovement::scoped()
            .await?
            .filter(CardMachineMovement::settlement_id.eq(last.id))
            .order_by(CardMachineMovement::id.desc())
            .first()
            .await?
            .map_or(0, |movement| movement.id),
        None => 0,
    };

    let ledger = || shared::table(LEDGER).filter(col("card_machine_id").eq(machine.id));
    let signed = || db::raw!("SUM(CASE WHEN type = 'in' THEN amount ELSE -amount END)");
    let brought_forward = if settled_until > 0 {
        let balance: Option<(Option<Decimal>,)> = ledger()
            .filter(col("id").le(settled_until))
            .select([signed()])
            .first()
            .await?;

        php::round(sum(balance.and_then(|balance| balance.0)), 2)
    } else {
        0.0
    };
    let rows: Vec<(String, i64, Option<Decimal>, Option<DateTime>)> = ledger()
        .filter(col("id").gt(settled_until))
        .group_by(["source"])
        .select([
            db::raw!("source"),
            db::raw!("COUNT(*)"),
            signed(),
            db::raw!("MIN(created_at)"),
        ])
        .get()
        .await?;
    let net = |source: &str| {
        let row = rows.iter().find(|row| row.0 == source);

        php::round(sum(row.and_then(|row| row.2.clone())), 2)
    };

    Ok(SinceSettlement {
        last,
        brought_forward,
        sales: net(CardMachineMovement::SOURCE_SALE),
        reversals: -net(CardMachineMovement::SOURCE_REVERSAL),
        refunds: -net(CardMachineMovement::SOURCE_REFUND),
        adjustments: net(CardMachineMovement::SOURCE_ADJUSTMENT),
        expected: expected_balance(machine.id, None).await?,
        since: rows.iter().filter_map(|row| row.3).min(),
        count: rows
            .iter()
            .find(|row| row.0 == CardMachineMovement::SOURCE_SALE)
            .map_or(0, |row| row.1),
    })
}

/// What a till's shift took on one card machine, which is what the machine's slip should show.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct SessionMachine {
    pub name: String,
    pub sales: f64,
    pub refunds: f64,
    pub net: f64,
    pub count: i64,
}

/// The card takings of a till's shift, machine by machine.
pub async fn session_breakdown(session: &PosSession) -> laravel::Result<Vec<SessionMachine>> {
    let rows: Vec<(u64, String, Option<Decimal>, Option<Decimal>)> = shared::table(LEDGER)
        .filter(col("pos_session_id").eq(session.id))
        .filter(col("source").is_in([
            CardMachineMovement::SOURCE_SALE,
            CardMachineMovement::SOURCE_REVERSAL,
            CardMachineMovement::SOURCE_REFUND,
        ]))
        .group_by(["card_machine_id", "source"])
        .select([
            db::raw!("card_machine_id"),
            db::raw!("source"),
            db::raw!("SUM(CASE WHEN type = 'in' THEN 1 ELSE 0 END)"),
            db::raw!("SUM(CASE WHEN type = 'out' THEN amount ELSE -amount END)"),
        ])
        .get()
        .await?;

    let mut by_machine: Vec<(u64, SessionMachine)> = Vec::new();
    for (machine_id, source, count, total) in rows {
        let at = by_machine
            .iter()
            .position(|(id, _)| *id == machine_id)
            .unwrap_or_else(|| {
                by_machine.push((machine_id, SessionMachine::default()));

                by_machine.len() - 1
            });
        let machine = &mut by_machine[at].1;
        // The total counts money out, so a sale is negative.
        if source == CardMachineMovement::SOURCE_SALE {
            machine.sales -= sum(total);
            machine.count += sum(count) as i64;
        } else {
            machine.refunds += sum(total);
        }
    }

    let ids: Vec<u64> = by_machine.iter().map(|(id, _)| *id).collect();
    let machines = CardMachine::unscoped().filter(CardMachine::id.is_in(ids)).get().await?;
    let mut breakdown: Vec<SessionMachine> = by_machine
        .into_iter()
        .map(|(id, machine)| SessionMachine {
            name: machines
                .iter()
                .find(|named| named.id == id)
                .map_or_else(|| format!("Card machine #{id}"), CardMachine::label),
            sales: php::round(machine.sales, 2),
            refunds: php::round(machine.refunds, 2),
            net: php::round(machine.sales - machine.refunds, 2),
            count: machine.count,
        })
        .collect();
    breakdown.sort_by(|a, b| a.name.cmp(&b.name));

    Ok(breakdown)
}

async fn lock(machine: &CardMachine) -> laravel::Result<CardMachine> {
    CardMachine::everywhere()
        .await?
        .lock_for_update()
        .find_or_fail(machine.id)
        .await
}

/// The reason and the note of a change, tidied. `missing` is the message when there is neither.
fn explained(
    reason: Option<&str>,
    note: Option<&str>,
    options: &Options,
    missing: &str,
) -> laravel::Result<(Option<String>, Option<String>)> {
    let tidy = |text: Option<&str>| text.map(php::trim).filter(|text| !text.is_empty()).map(str::to_owned);
    let (reason, note) = (tidy(reason), tidy(note));

    let refusal = match reason.as_deref() {
        None if note.is_none() => missing,
        Some(reason) if !options.iter().any(|(key, _)| *key == reason) => "Choose one of the listed reasons.",
        Some(reason_options::OTHER) if note.is_none() => "Describe the reason.",
        _ => return Ok((reason, note)),
    };

    Err(exceptions::runtime(refusal))
}

/// `trim((string) $value) ?: null`.
fn filled(value: &Value) -> Option<String> {
    let text = mixed::text(value);

    Some(php::trim(&text).to_owned()).filter(|text| !php::empty(Some(text)))
}

fn settled_at(value: &Value) -> laravel::Result<DateTime> {
    if !truthy(value) {
        return Ok(clock::now());
    }
    let text = mixed::text(value);

    php::trim(&text)
        .parse()
        .map_err(|_| exceptions::invalid_argument(format!("\"{text}\" is not a date and time.")))
}

fn sum(sum: Option<Decimal>) -> f64 {
    sum.map_or(0.0, php::float)
}

fn money(amount: f64) -> laravel::Result<Decimal> {
    php::decimal(php::round(amount, 2))
}
