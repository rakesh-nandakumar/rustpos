//! `App\Services\DocumentNumberService`: document numbers that two transactions never share.
//!
//! Each tenant has one counter row per kind, and per year or month for the kinds that restart.
//! [`next`] locks the row, so both apps can issue numbers at once.

use laravel::db::col;
use laravel::model::{create, update};
use laravel::time::civil::DateTime;

use crate::models::lookups::DocumentSequence;
use crate::support::{clock, exceptions, shared};
use crate::tenancy::{Scoped, context};

/// When a kind's counter starts again.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Restarts {
    Never,
    Yearly,
    Monthly,
}

struct Preset {
    kind: &'static str,
    /// `{year}`, `{yy}` and `{mm}` are the date, and `{seq:N}` is the counter, padded to N digits.
    format: &'static str,
    restarts: Restarts,
    /// The table and column that hold the numbers issued so far.
    source: Option<(&'static str, &'static str)>,
    /// Only numbers that start with this count as issued.
    prefix: Option<&'static str>,
}

const fn preset(
    kind: &'static str,
    format: &'static str,
    restarts: Restarts,
    source: Option<(&'static str, &'static str)>,
) -> Preset {
    Preset {
        kind,
        format,
        restarts,
        source,
        prefix: None,
    }
}

use Restarts::{Monthly, Never, Yearly};

/// In the order of PHP's `SOURCES`, which `resync` reports in. Kinds without a source come last.
const PRESETS: &[Preset] = &[
    preset(
        "supplier_payment",
        "SP-{year}{seq:5}",
        Yearly,
        Some(("supplier_payments", "payment_number")),
    ),
    preset(
        "invoice",
        "I{yy}{mm}{seq:6}",
        Monthly,
        Some(("invoices", "invoice_number")),
    ),
    preset(
        "quotation",
        "QT-{year}{seq:6}",
        Yearly,
        Some(("quotations", "quotation_number")),
    ),
    preset(
        "return",
        "RTN-{year}{seq:5}",
        Yearly,
        Some(("returns", "return_number")),
    ),
    preset(
        "repair",
        "RPR-{year}{seq:5}",
        Yearly,
        Some(("repairs", "repair_number")),
    ),
    preset(
        "credit_note",
        "CN-{year}{seq:5}",
        Yearly,
        Some(("credit_notes", "cn_number")),
    ),
    preset(
        "damage",
        "DMG-{year}{seq:5}",
        Yearly,
        Some(("damages", "damage_number")),
    ),
    preset(
        "transaction",
        "TRN-{seq:6}",
        Never,
        Some(("transactions", "transaction_number")),
    ),
    preset(
        "claim",
        "CLM-{seq:6}",
        Never,
        Some(("transaction_claims", "claim_number")),
    ),
    preset("grn", "DOC-{seq:5}", Never, Some(("grns", "grn_number"))),
    // The GRN Number: typed or issued. A typed "BOOK-77" must not make the next one GRN-00078.
    Preset {
        prefix: Some("GRN-"),
        ..preset("grn_reference", "GRN-{seq:5}", Never, Some(("grns", "reference")))
    },
    preset(
        "return_grn",
        "RGRN-{year}{seq:5}",
        Yearly,
        Some(("return_grns", "return_grn_number")),
    ),
    preset(
        "supplier_document",
        "DOC-{seq:5}",
        Never,
        Some(("supplier_documents", "document_number")),
    ),
    preset(
        "purchase_order",
        "PO-{year}{seq:5}",
        Yearly,
        Some(("purchase_orders", "po_number")),
    ),
    preset(
        "batch",
        "BATCH-{seq:6}",
        Never,
        Some(("stock_batches", "internal_batch_number")),
    ),
    preset("held_sale", "H-{seq:6}", Never, Some(("held_sales", "reference"))),
    preset(
        "sales_order",
        "SO-{year}{seq:5}",
        Yearly,
        Some(("sales_orders", "order_number")),
    ),
    preset("till", "TILL-{seq:5}", Never, Some(("tills", "identifier"))),
    preset(
        "card_machine",
        "CM-{seq:4}",
        Never,
        Some(("card_machines", "identifier")),
    ),
    preset(
        "card_settlement",
        "CMS-{year}{seq:5}",
        Yearly,
        Some(("card_machine_settlements", "settlement_number")),
    ),
    // Never restarts: a label stays stuck to its stock across a new year. The prefix must match
    // `BarcodeLabel::CODE_PREFIX`, by which the terminal knows a label scan.
    preset("barcode_label", "LBL-{seq:8}", Never, Some(("barcode_labels", "code"))),
    // The shape of the VISVAM supplier master, so a new supplier continues after the imported ones.
    preset("supplier", "SUP{seq:4}", Never, Some(("suppliers", "code"))),
    preset("sales_rep", "REP-{seq:4}", Never, None),
];

/// A number split into the part that stays fixed and its counter.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Parsed {
    pub prefix: String,
    pub number: u64,
    pub width: usize,
}

/// Issues the next number of a kind.
pub async fn next(kind: &str) -> laravel::Result<String> {
    let preset = find(kind)?;
    let now = clock::now();
    let key = preset.key(now);

    let value = shared::transaction(async |_| {
        let row = DocumentSequence::scoped()
            .await?
            .filter(DocumentSequence::sequence_key.eq(&key))
            .lock_for_update()
            .first()
            .await?;
        // A new counter starts after the numbers already on file, and a counter that fell
        // behind them catches up.
        let target = highest(preset, now).await? + 1;

        let mut row = match row {
            Some(mut row) => {
                if row.next_value < target {
                    update!(row { next_value: target }).await?;
                }
                row
            }
            None => {
                create!(DocumentSequence {
                    sequence_key: &key,
                    next_value: target,
                })
                .await?
            }
        };
        let current = row.next_value;
        update!(row {
            next_value: current + 1
        })
        .await?;

        Ok(current)
    })
    .await?;

    Ok(preset.number(value, now))
}

/// The counter's next value, without using it up or looking at the numbers on file.
pub async fn peek(kind: &str) -> laravel::Result<u64> {
    let preset = find(kind)?;

    Ok(counter(&preset.key(clock::now())).await?.unwrap_or(1))
}

/// The number [`next`] would issue now, for a form to suggest. Another user may take it first.
pub async fn preview(kind: &str) -> laravel::Result<String> {
    let preset = find(kind)?;
    let now = clock::now();
    let value = peek(kind).await?.max(highest(preset, now).await? + 1);

    Ok(preset.number(value, now))
}

/// The highest counter among the numbers on file, or 0. Kinds that restart look only at the
/// current year or month.
pub async fn highest_issued(kind: &str) -> laravel::Result<u64> {
    match find(kind) {
        Ok(preset) => highest(preset, clock::now()).await,
        Err(_) => Ok(0),
    }
}

/// Moves every counter that is behind the numbers on file past them, and returns the changed
/// keys with their new value. It never lowers a counter.
pub async fn resync() -> laravel::Result<Vec<(String, u64)>> {
    let mut changed = Vec::new();
    let now = clock::now();
    for preset in PRESETS.iter().filter(|preset| preset.source.is_some()) {
        let key = preset.key(now);
        let target = highest(preset, now).await? + 1;
        let row = DocumentSequence::scoped()
            .await?
            .filter(DocumentSequence::sequence_key.eq(&key))
            .first()
            .await?;

        match row {
            Some(row) if row.next_value >= target => continue,
            Some(mut row) => update!(row { next_value: target }).await?,
            None => {
                create!(DocumentSequence {
                    sequence_key: &key,
                    next_value: target,
                })
                .await?;
            }
        }
        changed.push((key, target));
    }

    Ok(changed)
}

/// Splits "I2611000012" into the prefix "I2611", the number 12 and the width 6. `None` when the
/// value wasn't issued in the kind's format.
pub fn parse(kind: &str, value: &str) -> Option<Parsed> {
    let preset = PRESETS.iter().find(|preset| preset.kind == kind)?;
    let (head, _) = preset.format.split_once("{seq")?;
    let width = preset.width();

    let mut rest = value;
    let mut head = head;
    while !head.is_empty() {
        let digits = [("{year}", 4), ("{yy}", 2), ("{mm}", 2)]
            .into_iter()
            .find_map(|(token, digits)| Some((head.strip_prefix(token)?, digits)));
        if let Some((after, digits)) = digits {
            let (number, tail) = rest.split_at_checked(digits)?;
            if !number.bytes().all(|byte| byte.is_ascii_digit()) {
                return None;
            }
            (head, rest) = (after, tail);
        } else {
            let literal = head.chars().next()?;
            rest = rest.strip_prefix(literal)?;
            head = &head[literal.len_utf8()..];
        }
    }
    if rest.len() < width.max(1) || !rest.bytes().all(|byte| byte.is_ascii_digit()) {
        return None;
    }

    Some(Parsed {
        prefix: value[..value.len() - rest.len()].to_owned(),
        number: rest.parse().ok()?,
        width,
    })
}

fn find(kind: &str) -> laravel::Result<&'static Preset> {
    PRESETS
        .iter()
        .find(|preset| preset.kind == kind)
        .ok_or_else(|| exceptions::invalid_argument(format!("Unknown document kind: {kind}")))
}

async fn counter(key: &str) -> laravel::Result<Option<u64>> {
    DocumentSequence::scoped()
        .await?
        .filter(DocumentSequence::sequence_key.eq(key))
        .value(DocumentSequence::next_value)
        .await
}

async fn highest(preset: &Preset, now: DateTime) -> laravel::Result<u64> {
    let Some((table, column)) = preset.source else {
        return Ok(0);
    };
    let mut query = shared::table(table).filter(!col(column).is_null());
    if let Some(prefix) = preset.prefix {
        query = query.filter(col(column).starts_with(prefix));
    }
    if let Some(tenant_id) = context::current().tenant_id() {
        query = query.filter(col("tenant_id").eq(tenant_id));
    }
    query = match preset.restarts {
        Never => query,
        Yearly => query.filter(col(column).contains(now.year().to_string())),
        Monthly => query.filter(col(column).contains(year_month(now))),
    };

    let width = preset.width();
    let numbers: Vec<String> = query.pluck(column).await?;
    let highest = numbers
        .iter()
        .filter_map(|number| {
            let digits: String = number.chars().filter(char::is_ascii_digit).collect();
            // The counter is the last digits; the date is in front of it.
            let counter = &digits[digits.len().saturating_sub(width)..];

            // PHP's `(int)` stops at the largest integer.
            (!counter.is_empty()).then(|| counter.parse().unwrap_or(i64::MAX as u64))
        })
        .max();

    Ok(highest.unwrap_or(0))
}

fn year_month(now: DateTime) -> String {
    format!("{:02}{:02}", now.year() % 100, now.month())
}

impl Preset {
    fn key(&self, now: DateTime) -> String {
        match self.restarts {
            Never => self.kind.to_owned(),
            Yearly => format!("{}:{}", self.kind, now.year()),
            Monthly => format!("{}:{}", self.kind, year_month(now)),
        }
    }

    /// The N of `{seq:N}`.
    fn width(&self) -> usize {
        self.format
            .split_once("{seq:")
            .and_then(|(_, rest)| rest.strip_suffix('}')?.parse().ok())
            .expect("every preset ends in {seq:N}")
    }

    fn number(&self, value: u64, now: DateTime) -> String {
        let width = self.width();

        self.format
            .replace("{year}", &now.year().to_string())
            .replace("{yy}", &format!("{:02}", now.year() % 100))
            .replace("{mm}", &format!("{:02}", now.month()))
            .replace(&format!("{{seq:{width}}}"), &format!("{value:0width$}"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parse_splits_an_issued_number() {
        let parsed = |prefix: &str, number, width| {
            Some(Parsed {
                prefix: prefix.to_owned(),
                number,
                width,
            })
        };

        assert_eq!(parse("invoice", "I2611000012"), parsed("I2611", 12, 6));
        assert_eq!(parse("return", "RTN-202600007"), parsed("RTN-2026", 7, 5));
        assert_eq!(parse("supplier", "SUP12345"), parsed("SUP", 12345, 4));
        assert_eq!(parse("supplier", "SUP123"), None);
        assert_eq!(parse("invoice", "INV-12"), None);
        assert_eq!(parse("nothing", "I2611000012"), None);
    }
}
