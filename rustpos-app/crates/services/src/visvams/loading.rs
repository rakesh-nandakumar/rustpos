//! What the first load and the fresh start write the same way: the checks made before anything
//! is deleted, the units and the branch, and the opening stock.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use laravel::db::{Values, col, values};
use laravel::model::create;
use laravel::str;
use laravel::time::civil::DateTime;
use regex::Regex;

use super::source::Item;
use crate::models::inventory::VisvamsImport;
use crate::models::lookups::{MovementType, Status, UnitOfMeasure};
use crate::models::{Branch, central::Tenant};
use crate::support::{clock, exceptions, php, shared, text};
use crate::tenancy::Scoped;
use crate::{document_number_service, product_tracking_settings, supplier_pricing};

pub const TENANTS: [u64; 2] = [13, 14];
pub const MAIN_BRANCH: &str = "Main Branch";
pub const CHUNK: usize = 500;

/// The unit for goods sold in fractions that say neither metres nor kilograms.
const LEGACY_UNIT: &str = "VISVAM-LEGACY";

static KILOGRAMS: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i-u)\b\d+(\.\d+)?\s*KG\b").expect("a valid pattern"));
static METRES: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?i-u)\b\d+\s*M\b").expect("a valid pattern"));

/// Which of the two loads is writing. Their messages and notes differ.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Load {
    Import,
    Refresh,
}

impl Load {
    const fn name(self) -> &'static str {
        match self {
            Self::Import => "VISVAM import",
            Self::Refresh => "VISVAM catalogue refresh",
        }
    }

    fn lot_note(self, row: usize) -> String {
        match self {
            Self::Import => {
                format!("VISVAM opening stock, source row {row}. Carried over from the legacy system, not a purchase.")
            }
            Self::Refresh => {
                format!("VISVAM opening stock (catalogue refresh 2026-12-15), source row {row}. Not a purchase.")
            }
        }
    }

    fn movement_note(self, row: usize) -> String {
        match self {
            Self::Import => {
                format!("Opening stock carried over from VISVAM's legacy system (source row {row}), not a purchase.")
            }
            Self::Refresh => {
                format!("Opening stock from VISVAM's item sheet of 2026-12-15 (source row {row}), not a purchase.")
            }
        }
    }
}

/// What the data cannot be loaded without.
#[derive(Clone, Copy, Debug)]
pub struct Settings {
    pub supplier_status: u64,
    pub lot_status: u64,
    pub adjustment: u64,
    /// The tracking switches that every VISVAM product gets.
    pub tracking: product_tracking_settings::TrackingFlags,
}

#[derive(Clone, Copy, Debug)]
pub struct Units {
    pub each: u64,
    legacy: u64,
    kilogram: Option<u64>,
    metre: Option<u64>,
}

impl Units {
    /// The unit of a row: a product sold in fractions goes by the metre or kilogram when its name
    /// says "1M" or "1 KG", and by the legacy fractional unit otherwise.
    pub fn of(&self, item: &Item) -> u64 {
        if !item.fractional {
            return self.each;
        }
        if let Some(kilogram) = self.kilogram.filter(|_| KILOGRAMS.is_match(&item.name)) {
            return kilogram;
        }
        if let Some(metre) = self.metre.filter(|_| METRES.is_match(&item.name)) {
            return metre;
        }

        self.legacy
    }
}

/// The workspaces asked for, without repeats. A workspace that is not VISVAM's by name is never
/// touched, whatever its id: ids are not the same on every server.
pub async fn tenants(wanted: &[u64]) -> laravel::Result<Vec<(u64, Option<Tenant>)>> {
    let mut found: HashMap<u64, Tenant> = Tenant::scoped()
        .await?
        .filter(Tenant::id.is_in(wanted.to_vec()))
        .get()
        .await?
        .into_iter()
        .map(|tenant| (tenant.id, tenant))
        .collect();
    let mut seen = HashSet::new();

    Ok(wanted
        .iter()
        .filter(|id| seen.insert(**id))
        .map(|id| (*id, found.remove(id)))
        .collect())
}

/// Whether a workspace is VISVAM's by its name (VISVAM TRADERS, Visvams, …).
pub fn is_visvams(tenant: &Tenant) -> bool {
    tenant.name.to_lowercase().contains("visvam")
}

/// `preg_replace('/\s+/', ' ', $name)`, cut to the column's width.
pub fn product_name(name: &str) -> String {
    let mut single_spaced = String::with_capacity(name.len());
    let mut in_space = false;
    for c in name.chars() {
        if matches!(c, ' ' | '\t' | '\n' | '\u{b}' | '\u{c}' | '\r') {
            if !in_space {
                single_spaced.push(' ');
            }
            in_space = true;
        } else {
            single_spaced.push(c);
            in_space = false;
        }
    }

    text::limit(&single_spaced, 200)
}

/// A row's id.
pub async fn insert_id(table: &str, values: Values) -> laravel::Result<u64> {
    Ok(shared::table(table).insert_get_id(values, "id").await?.unsigned_abs())
}

/// Checked before anything is deleted.
pub async fn settings(load: Load) -> laravel::Result<Settings> {
    let supplier_status = Status::id_of(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE).await?;
    let lot_status = Status::id_of(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE).await?;
    let adjustment = MovementType::id_of(MovementType::ADJUSTMENT).await?;
    let needed = |id: Option<u64>, what: &str| {
        id.ok_or_else(|| exceptions::runtime(format!("{} requires the {what} lookup.", load.name())))
    };
    let supplier_status = needed(supplier_status, "active supplier status")?;
    let lot_status = needed(lot_status, "active stock lot status")?;
    let adjustment = needed(adjustment, "adjustment movement type")?;

    let tracking = match product_tracking_settings::forced_flags().await? {
        Some(flags) => flags,
        None => {
            let nearest = product_tracking_settings::nearest_allowed(false, false, false).await?;
            product_tracking_settings::fixed_flags(nearest).unwrap_or_default()
        }
    };
    if tracking.is_serial_tracked || tracking.is_expiry_tracked {
        return Err(exceptions::runtime(
            "This workspace requires serial numbers or expiry dates, which the VISVAM data does not have.",
        ));
    }

    Ok(Settings {
        supplier_status,
        lot_status,
        adjustment,
        tracking,
    })
}

/// Holds the workspace's row until the load's transaction ends.
pub async fn lock_tenant(tenant_id: u64) -> laravel::Result<()> {
    let _: Vec<u64> = shared::table("tenants")
        .filter(col("id").eq(tenant_id))
        .lock_for_update()
        .pluck("id")
        .await?;

    Ok(())
}

/// The workspace's run of one load: whether it was completed, when there is one.
pub async fn run_of(tenant_id: u64, key: &str) -> laravel::Result<Option<bool>> {
    let completed: Vec<Option<DateTime>> = shared::table("visvams_imports")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("import_key").eq(key))
        .limit(1)
        .pluck("completed_at")
        .await?;

    Ok(completed.first().map(Option::is_some))
}

/// The workspace's active Main Branch, created when there is none.
pub async fn main_branch(tenant_id: u64) -> laravel::Result<u64> {
    let found: Vec<u64> = shared::table("warehouses")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("name").eq(MAIN_BRANCH))
        .filter(col("is_active").eq(true))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .limit(1)
        .pluck("id")
        .await?;
    if let Some(id) = found.first() {
        return Ok(*id);
    }

    let branch = create!(Branch {
        tenant_id: tenant_id,
        name: MAIN_BRANCH,
        is_active: true,
    })
    .await?;

    Ok(branch.id)
}

pub async fn units(load: Load) -> laravel::Result<Units> {
    let required = |code: &str, id: Option<u64>| {
        id.ok_or_else(|| {
            exceptions::runtime(format!(
                "{} requires an active {code} unit with the expected precision.",
                load.name()
            ))
        })
    };
    let each = required(UnitOfMeasure::EACH, unit(UnitOfMeasure::EACH, "Each", false).await?)?;
    let legacy = required(LEGACY_UNIT, unit(LEGACY_UNIT, "Legacy units (fractional)", true).await?)?;

    Ok(Units {
        each,
        legacy,
        // Weighed and measured goods use the real unit when the workspace has it.
        kilogram: unit(UnitOfMeasure::KG, "Kilogram", true).await?,
        metre: unit(UnitOfMeasure::MTR, "Metre", true).await?,
    })
}

/// The workspace's unit with this code, added when there is none. `None` when it is deleted,
/// inactive or of the other precision.
async fn unit(code: &str, name: &str, fractional: bool) -> laravel::Result<Option<u64>> {
    let existing = UnitOfMeasure::with_trashed()
        .await?
        .filter(UnitOfMeasure::code.eq(code))
        .first()
        .await?;
    let unit = match existing {
        Some(unit) => unit,
        None => {
            create!(UnitOfMeasure {
                code: code,
                name: name,
                is_fractional: fractional,
                is_active: true,
            })
            .await?
        }
    };
    let usable = unit.deleted_at.is_none() && unit.is_active && unit.is_fractional == fractional;

    Ok(usable.then_some(unit.id))
}

/// No item code may already belong to a product that the purge kept (the system Packaging
/// category).
pub async fn assert_codes_free(tenant_id: u64, items: impl Iterator<Item = &Item>) -> laravel::Result<()> {
    let mut seen = HashSet::new();
    let codes: Vec<String> = items
        .flat_map(|item| [Some(&item.sku), item.barcode.as_ref()])
        .flatten()
        // PHP's `array_filter` drops "0" with the empty ones.
        .filter(|code| !code.is_empty() && *code != "0" && seen.insert(code.as_str()))
        .cloned()
        .collect();

    for chunk in codes.chunks(CHUNK) {
        let product = shared::table("products")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("sku").is_in(chunk.to_vec()) | col("barcode").is_in(chunk.to_vec()))
            .exists()
            .await?;
        let unit = shared::table("product_units")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("barcode").is_in(chunk.to_vec()))
            .exists()
            .await?;
        if product || unit {
            return Err(exceptions::runtime(format!(
                "Tenant {tenant_id} already has a product with a VISVAM item code; nothing was changed."
            )));
        }
    }

    Ok(())
}

/// The ids of the products just inserted, by SKU.
pub async fn product_ids(tenant_id: u64, skus: Vec<String>, ids: &mut HashMap<String, u64>) -> laravel::Result<()> {
    let rows: Vec<(u64, String)> = shared::table("products")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("sku").is_in(skus))
        .select(["id", "sku"])
        .get()
        .await?;
    ids.extend(rows.into_iter().map(|(id, sku)| (sku, id)));

    Ok(())
}

/// A batch insert, skipped when there are no rows.
pub async fn insert(table: &str, rows: Vec<Values>) -> laravel::Result<()> {
    if !rows.is_empty() {
        shared::table(table).insert(rows).await?;
    }

    Ok(())
}

/// What one run posts as opening stock.
pub struct Opening<'a> {
    pub tenant_id: u64,
    pub run_id: u64,
    pub branch_id: u64,
    /// The id and row of each product that has stock.
    pub lots: &'a [(u64, &'a Item)],
    pub costs: bool,
    pub now: DateTime,
}

/// Opening stock for every positive available quantity, on the Main Branch: a lot priced as the
/// item is, the branch total and a Bin Card line. Lots continue the workspace's lot numbering.
/// Returns the quantity posted.
pub async fn opening_stock(load: Load, settings: &Settings, opening: Opening<'_>) -> laravel::Result<f64> {
    let Opening {
        tenant_id,
        run_id,
        branch_id,
        lots,
        costs,
        now,
    } = opening;
    if lots.is_empty() {
        return Ok(0.0);
    }

    let sequence: Vec<u64> = shared::table("document_sequences")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("sequence_key").eq("batch"))
        .pluck("next_value")
        .await?;
    let sequence = sequence.first().copied();
    let issued = document_number_service::highest_issued("batch").await? + 1;
    let mut next = match load {
        Load::Import => issued,
        Load::Refresh => issued.max(sequence.unwrap_or(0)),
    };
    let mut total = 0.0;

    for chunk in lots.chunks(CHUNK) {
        let product_ids: Vec<u64> = chunk.iter().map(|(id, _)| *id).collect();
        for table in ["branch_stock", "stock_batches", "stock_movements"] {
            let mut query = shared::table(table)
                .filter(col("tenant_id").eq(tenant_id))
                .filter(col("product_id").is_in(product_ids.clone()));
            if load == Load::Import {
                query = query.filter(col("branch_id").eq(branch_id));
            }
            if query.exists().await? {
                return Err(exceptions::runtime(format!(
                    "{} refuses to overwrite existing stock or its history.",
                    load.name()
                )));
            }
        }

        let mut batches = Vec::with_capacity(chunk.len());
        let mut stock = Vec::with_capacity(chunk.len());
        for (product_id, item) in chunk {
            let price = (item.selling_price > 0.0).then_some(item.selling_price);
            let limit = price.and_then(|price| {
                supplier_pricing::cashier_limit(Some(price), Some(item.max_discount), Some(item.max_discount_type))
            });
            batches.push(values! {
                tenant_id: tenant_id,
                uuid: str::ulid().to_string(),
                branch_id: branch_id,
                product_id: *product_id,
                internal_batch_number: format!("BATCH-{next:06}"),
                received_quantity: item.opening_quantity,
                available_quantity: item.opening_quantity,
                reserved_quantity: 0,
                damaged_quantity: 0,
                batch_cost: item.cost.filter(|_| costs),
                sale_price: price,
                discount_limit_price: limit,
                status_id: settings.lot_status,
                notes: load.lot_note(item.row),
                created_at: now,
                updated_at: now,
            });
            stock.push(values! {
                tenant_id: tenant_id,
                branch_id: branch_id,
                product_id: *product_id,
                quantity: item.opening_quantity,
                created_at: now,
                updated_at: now,
            });
            next += 1;
        }
        insert("stock_batches", batches).await?;
        insert("branch_stock", stock).await?;

        let rows: Vec<(u64, u64)> = shared::table("stock_batches")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("branch_id").eq(branch_id))
            .filter(col("product_id").is_in(product_ids.clone()))
            .select(["product_id", "id"])
            .get()
            .await?;
        let lot_ids: HashMap<u64, u64> = rows.into_iter().collect();
        let rows: Vec<(u64, u64)> = shared::table("products")
            .filter(col("id").is_in(product_ids))
            .select(["id", "base_unit_id"])
            .get()
            .await?;
        let unit_ids: HashMap<u64, u64> = rows.into_iter().collect();

        let mut entries = Vec::with_capacity(chunk.len());
        for (product_id, item) in chunk {
            total += item.opening_quantity;
            entries.push(values! {
                tenant_id: tenant_id,
                branch_id: branch_id,
                product_id: *product_id,
                stock_batch_id: lot_ids.get(product_id).copied(),
                movement_type_id: settings.adjustment,
                reference_type: VisvamsImport::PHP_CLASS,
                reference_id: run_id,
                reference_number: "VISVAM-OPENING",
                quantity_before: 0,
                quantity_change: item.opening_quantity,
                quantity_after: item.opening_quantity,
                unit_id: unit_ids.get(product_id).copied(),
                unit_cost: item.cost.filter(|_| costs),
                note: load.movement_note(item.row),
                created_at: now,
            });
        }
        insert("stock_movements", entries).await?;
    }

    // Later lots continue from here.
    match sequence {
        None => {
            shared::table("document_sequences")
                .insert(values! {
                    tenant_id: tenant_id,
                    sequence_key: "batch",
                    next_value: next,
                    created_at: now,
                    updated_at: now,
                })
                .await?;
        }
        Some(sequence) if sequence < next => {
            shared::table("document_sequences")
                .filter(col("tenant_id").eq(tenant_id))
                .filter(col("sequence_key").eq("batch"))
                .update(values! { next_value: next, updated_at: clock::now() })
                .await?;
        }
        Some(_) => {}
    }

    Ok(php::round(total, 4))
}

/// `SortCodeGenerator`'s algorithm: the first five letters of the name, then a counter.
pub fn sort_code_candidates(name: &str, default: &str) -> impl Iterator<Item = String> {
    let letters: String = name
        .chars()
        .filter(char::is_ascii_alphabetic)
        .take(5)
        .map(|c| c.to_ascii_uppercase())
        .collect();
    let base = if letters.is_empty() {
        default.to_owned()
    } else {
        letters
    };
    let first = base.clone();

    std::iter::once(first).chain((1..).map(move |n: u32| format!("{base}{n}")))
}

#[cfg(test)]
mod tests {
    use super::sort_code_candidates;

    #[test]
    fn numbers_a_repeated_sort_code() {
        let codes: Vec<_> = sort_code_candidates("Électrical Items", "CAT").take(3).collect();
        assert_eq!(codes, ["LECTR", "LECTR1", "LECTR2"]);
        assert_eq!(sort_code_candidates("123", "DEP").next().as_deref(), Some("DEP"));
    }
}
