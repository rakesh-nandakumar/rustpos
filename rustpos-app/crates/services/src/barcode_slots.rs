//! `App\Services\BarcodeSlots`: which numbers of a shop's own barcode series are free.
//!
//! A slot is a run of one supplier's codes in a series, with the free numbers in and after it. The
//! window that picks a barcode lists them.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::db::col;
use serde::{Deserialize, Serialize};

use crate::in_house_barcodes::{self as in_house, InHouseCode, MAX_LENGTH, MAX_NUMBER, in_series, of_tenant};
use crate::models::catalog::SubCategory;
use crate::models::purchasing::Supplier;
use crate::support::{php, shared};
use crate::tenancy::Scoped;

/// One supplier's codes further apart than this are two slots.
pub const SLOT_GAP: i64 = 10;
/// A new slot starts on a round ten.
pub const SLOT_SIZE: i64 = 10;
/// Slots listed per series.
pub const MAX_SLOTS: usize = 50;
/// Free codes offered per slot.
pub const MAX_CODES: usize = 10;
/// Series offered to pick from.
pub const MAX_SERIES: usize = 24;

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Lookup {
    pub series: Vec<SeriesCount>,
    pub results: Vec<NarrowedSeries>,
    pub message: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct SeriesCount {
    pub prefix: String,
    pub codes: i64,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct SeriesSlots {
    pub prefix: String,
    /// How many of its numbers are in use.
    pub used: usize,
    /// The code that the series has got to.
    pub top: String,
    /// Codes far above the rest, which are in no slot.
    pub strays: Vec<String>,
    pub slots: Vec<Slot>,
    pub new: Option<NewSlot>,
}

/// A series with the slots that a search asked for.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct NarrowedSeries {
    #[serde(flatten)]
    pub series: SeriesSlots,
    /// How many slots match, of which `slots` has the first [`MAX_SLOTS`].
    pub matching: usize,
    /// Why there are no slots.
    pub empty: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Slot {
    pub from: i64,
    pub end: i64,
    pub range: String,
    pub supplier_id: Option<u64>,
    pub supplier: String,
    pub sub_categories: String,
    pub used: usize,
    pub free_count: i64,
    pub free: String,
    /// The first free codes.
    pub codes: Vec<String>,
    pub free_ranges: Vec<(i64, i64)>,
    pub style: Style,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct NewSlot {
    pub range: String,
    pub first: String,
}

/// How a code is written: what is between the letters and the number, and how many digits.
type Style = (String, usize);

struct Taken {
    supplier_id: Option<u64>,
    sub_category_id: Option<u64>,
    style: Style,
}

struct Run {
    from: i64,
    to: i64,
    numbers: Vec<i64>,
    supplier_id: Option<u64>,
    style: Style,
    sub_categories: Vec<u64>,
}

/// What the window shows for a search: a series (`VGW`), the start of a code (`VGW93`), a supplier's
/// name, or a series and part of a name (`VGW jaya`). Letters that only begin some series list those,
/// and an empty search lists the biggest.
///
/// PHP's defaults are no supplier, `room_only` (only slots with free codes) and `by_name`. A user who
/// can't see suppliers searches without names.
pub async fn lookup(search: &str, supplier_id: Option<u64>, room_only: bool, by_name: bool) -> laravel::Result<Lookup> {
    let words: Vec<&str> = search
        .split(['\t', '\n', '\u{b}', '\u{c}', '\r', ' '])
        .filter(|word| !word.is_empty())
        .collect();
    let search = words.join(" ");
    let search = php::trim(&search);
    let message = |message: String| Lookup {
        message: Some(message),
        ..Lookup::default()
    };

    if search.is_empty() {
        return Ok(Lookup {
            series: series("").await?,
            ..Lookup::default()
        });
    }

    if let Some((letters, digits)) = series_search(search) {
        if let Some(slots) = slots(letters).await? {
            let suppliers = supplier_id.map(|id| vec![id]);

            return Ok(Lookup {
                results: vec![narrow(slots, suppliers.as_deref(), room_only, digits)],
                ..Lookup::default()
            });
        }
        if !digits.is_empty() {
            return Ok(message(format!("No code in use starts with {search}.")));
        }
        let series = series(letters).await?;
        if !series.is_empty() {
            return Ok(Lookup {
                series,
                ..Lookup::default()
            });
        }
    }

    if !by_name {
        return Ok(message(format!("No series matches \"{search}\".")));
    }

    if let Some((letters, digits, name)) = series_and_name_search(search)
        && let Some(slots) = slots(letters).await?
    {
        let suppliers = suppliers_named(name).await?;

        return Ok(Lookup {
            results: vec![narrow(slots, Some(&suppliers), room_only, digits)],
            ..Lookup::default()
        });
    }

    // A name shows that supplier's slots, whichever supplier the product has.
    let suppliers = suppliers_named(search).await?;
    let mut results = Vec::new();
    for prefix in series_of(&suppliers).await? {
        if let Some(slots) = slots(&prefix).await? {
            results.push(narrow(slots, Some(&suppliers), room_only, ""));
        }
    }

    Ok(if !results.is_empty() {
        Lookup {
            results,
            ..Lookup::default()
        }
    } else if suppliers.is_empty() {
        message(format!("No series or supplier matches \"{search}\"."))
    } else {
        message(format!(
            "No product from \"{search}\" has a code of the shop's own yet."
        ))
    })
}

/// A series' slots in the order of their numbers, and where a new one would start. `None` when no
/// code has these letters.
pub async fn slots(prefix: &str) -> laravel::Result<Option<SeriesSlots>> {
    let prefix = prefix.to_ascii_uppercase();
    let taken = taken(&prefix).await?;
    let numbers: Vec<i64> = taken.keys().copied().collect();
    let Some(top) = in_house::reached(&numbers) else {
        return Ok(None);
    };

    let runs = runs_of(&taken, top);
    let suppliers = names::<Supplier>(runs.iter().filter_map(|run| run.supplier_id)).await?;
    let sub_categories = names::<SubCategory>(runs.iter().flat_map(|run| run.sub_categories.iter().copied())).await?;

    let mut slots = Vec::with_capacity(runs.len());
    for (index, run) in runs.iter().enumerate() {
        // Free are the gaps between its codes, and then those up to the next code in use. At the top
        // of the series, that is up to the end of its ten.
        let end = match runs.get(index + 1) {
            Some(next) => next.from - 1,
            None => run.to / SLOT_SIZE * SLOT_SIZE + SLOT_SIZE - 1,
        };
        let gaps = run.numbers.windows(2).map(|pair| (pair[0] + 1, pair[1] - 1));
        let free: Vec<(i64, i64)> = gaps
            .chain([(run.to + 1, end)])
            .filter(|(from, to)| from <= to)
            .collect();
        let write = |(from, to): &(i64, i64)| range(&prefix, &run.style, *from, *to);
        let name_of = |id: &u64| sub_categories.get(id).cloned().unwrap_or_else(|| format!("#{id}"));

        slots.push(Slot {
            from: run.from,
            end,
            range: write(&(run.from, run.to)),
            supplier_id: run.supplier_id,
            supplier: match run.supplier_id {
                None => "No supplier".to_owned(),
                Some(id) => suppliers.get(&id).cloned().unwrap_or_else(|| format!("Supplier #{id}")),
            },
            sub_categories: short_list(run.sub_categories.iter().map(name_of).collect()),
            used: run.numbers.len(),
            free_count: free.iter().map(|(from, to)| to - from + 1).sum(),
            free: free.iter().map(write).collect::<Vec<_>>().join(", "),
            codes: first_codes(&prefix, &run.style, &free, ""),
            free_ranges: free,
            style: run.style.clone(),
        });
    }

    let write = |number: i64| code(&prefix, &taken[&number].style, number);

    Ok(Some(SeriesSlots {
        used: taken.len(),
        top: write(top),
        strays: numbers
            .iter()
            .copied()
            .filter(|number| *number > top)
            .map(write)
            .collect(),
        slots,
        new: new_slot(&prefix, &taken, top),
        prefix,
    }))
}

/// One supplier's codes that are close together, for every code up to `top`.
fn runs_of(taken: &BTreeMap<i64, Taken>, top: i64) -> Vec<Run> {
    let mut runs: Vec<Run> = Vec::new();
    for (&number, code) in taken.range(..=top) {
        match runs.last_mut() {
            Some(run) if run.supplier_id == code.supplier_id && number - run.to <= SLOT_GAP => {
                run.to = number;
                run.numbers.push(number);
                run.style = code.style.clone();
            }
            _ => runs.push(Run {
                from: number,
                to: number,
                numbers: vec![number],
                supplier_id: code.supplier_id,
                style: code.style.clone(),
                sub_categories: Vec::new(),
            }),
        }
        if let (Some(run), Some(id)) = (runs.last_mut(), code.sub_category_id)
            && !run.sub_categories.contains(&id)
        {
            run.sub_categories.push(id);
        }
    }

    runs
}

/// The series in use whose letters start with this, most codes first.
pub async fn series(starts_with: &str) -> laravel::Result<Vec<SeriesCount>> {
    let starts_with = starts_with.to_ascii_uppercase();
    let barcodes = shared::table("products")
        .filter(of_tenant("tenant_id"))
        .filter(col("barcode").like(format!("{starts_with}%")))
        .pluck::<Option<String>>("barcode")
        .await?;
    let mut series = count_by_prefix(barcodes, |code| code.prefix.starts_with(&starts_with));
    series.truncate(MAX_SERIES);

    Ok(series)
}

/// Whether no barcode, SKU or pack barcode has this number in its series, those of deleted products
/// included. A code that isn't one of the shop's own is never free.
pub async fn is_free(code: &str) -> laravel::Result<bool> {
    Ok(match in_house::parse(Some(code)) {
        Some(code) => !taken(&code.prefix).await?.contains_key(&code.number()),
        None => false,
    })
}

/// Keeps the slots of these suppliers (all when `None`), with free codes, that reach a number which
/// starts with `digits`.
fn narrow(mut series: SeriesSlots, supplier_ids: Option<&[u64]>, room_only: bool, digits: &str) -> NarrowedSeries {
    let mut slots = std::mem::take(&mut series.slots);
    if let Some(ids) = supplier_ids {
        slots.retain(|slot| slot.supplier_id.is_some_and(|id| ids.contains(&id)));
    }
    let has_suppliers_slots = !slots.is_empty();
    slots.retain(|slot| {
        (!room_only || slot.free_count > 0)
            && (digits.is_empty() || !starting_with(slot.from, slot.end, digits).is_empty())
    });

    // The codes offered start with what was typed, where the slot has any.
    if !digits.is_empty() {
        for slot in &mut slots {
            let codes = first_codes(&series.prefix, &slot.style, &slot.free_ranges, digits);
            if !codes.is_empty() {
                slot.codes = codes;
            }
        }
    }

    let prefix = &series.prefix;
    let empty = if !slots.is_empty() {
        None
    } else if !has_suppliers_slots {
        Some(if supplier_ids.is_some_and(<[u64]>::is_empty) {
            format!("No supplier by that name has codes in {prefix}.")
        } else {
            format!("No codes in {prefix} from this supplier yet.")
        })
    } else if !digits.is_empty() {
        Some(format!("No slot reaches {prefix}{digits}."))
    } else {
        Some("Every slot here is full.".to_owned())
    };
    let matching = slots.len();
    slots.truncate(MAX_SLOTS);

    NarrowedSeries {
        series: SeriesSlots { slots, ..series },
        matching,
        empty,
    }
}

/// Every number of the series in use, with its product's supplier and sub category. A barcode counts
/// before a SKU or a pack barcode with the same number.
async fn taken(prefix: &str) -> laravel::Result<BTreeMap<i64, Taken>> {
    type Row = (Option<String>, Option<u64>, Option<u64>);

    let mut found: Vec<Row> = Vec::new();
    for column in ["barcode", "sku"] {
        let rows = shared::table("products")
            .filter(of_tenant("tenant_id"))
            .filter(in_series(column, prefix))
            .order_by("id")
            .select([column, "supplier_id", "sub_category_id"])
            .get::<Row>()
            .await?;
        found.extend(rows);
    }
    let rows = shared::table("product_units")
        .join("products", col("products.id").eq(col("product_units.product_id")))
        .filter(of_tenant("product_units.tenant_id"))
        .filter(in_series("product_units.barcode", prefix))
        .order_by("product_units.id")
        .select([
            "product_units.barcode",
            "products.supplier_id",
            "products.sub_category_id",
        ])
        .get::<Row>()
        .await?;
    found.extend(rows);

    let mut taken = BTreeMap::new();
    for (code, supplier_id, sub_category_id) in found {
        if let Some(code) = in_house::parse(code.as_deref()).filter(|code| code.prefix == prefix) {
            taken.entry(code.number()).or_insert_with(|| Taken {
                supplier_id,
                sub_category_id,
                style: (code.separator.clone(), code.number.len()),
            });
        }
    }

    Ok(taken)
}

/// The next round ten above the series, clear of every code in use, strays included.
fn new_slot(prefix: &str, taken: &BTreeMap<i64, Taken>, top: i64) -> Option<NewSlot> {
    let style = &taken[&top].style;
    let mut from = top / SLOT_SIZE * SLOT_SIZE + SLOT_SIZE;
    while from + SLOT_SIZE - 1 <= MAX_NUMBER {
        let to = from + SLOT_SIZE - 1;
        if taken.range(from..=to).next().is_none() {
            return (code(prefix, style, to).len() <= MAX_LENGTH).then(|| NewSlot {
                range: range(prefix, style, from, to),
                first: code(prefix, style, from),
            });
        }
        from += SLOT_SIZE;
    }

    None
}

/// The first few free codes whose number starts with `digits`.
fn first_codes(prefix: &str, style: &Style, free: &[(i64, i64)], digits: &str) -> Vec<String> {
    free.iter()
        .flat_map(|(from, to)| starting_with(*from, *to, digits))
        .flat_map(|(first, last)| first..=last)
        .take(MAX_CODES)
        .map(|number| code(prefix, style, number))
        .collect()
}

/// The parts of a range that are written with these digits first: for 93 those are 93, 930 to 939,
/// 9300 to 9399, and so on. A code's leading zeros don't count, so `ET054` finds `ET05437`.
fn starting_with(from: i64, to: i64, digits: &str) -> Vec<(i64, i64)> {
    let start = if digits.is_empty() {
        0
    } else {
        digits.parse().unwrap_or(i64::MAX)
    };
    if start == 0 {
        return vec![(from, to)];
    }

    let mut parts = Vec::new();
    let mut scale = 1;
    while start <= to / scale {
        let first = from.max(start * scale);
        let last = to.min((start + 1) * scale - 1);
        if first <= last {
            parts.push((first, last));
        }
        scale *= 10;
    }

    parts
}

/// Suppliers with this in their name. Deleted ones count, because their codes stay.
async fn suppliers_named(name: &str) -> laravel::Result<Vec<u64>> {
    Supplier::with_trashed()
        .await?
        .filter(Supplier::name.like(format!("%{name}%")))
        .limit(20)
        .pluck(Supplier::id)
        .await
}

/// The series that these suppliers' products have codes in, most codes first.
async fn series_of(supplier_ids: &[u64]) -> laravel::Result<Vec<String>> {
    if supplier_ids.is_empty() {
        return Ok(Vec::new());
    }
    let barcodes = shared::table("products")
        .filter(of_tenant("tenant_id"))
        .filter(col("supplier_id").is_in(supplier_ids.to_vec()))
        .filter(col("barcode").is_not_null())
        .pluck::<Option<String>>("barcode")
        .await?;

    let series = count_by_prefix(barcodes, |_| true);

    Ok(series.into_iter().take(6).map(|series| series.prefix).collect())
}

/// Most codes first. Series with as many codes stay in the order they were found, as PHP's `arsort`
/// leaves them.
fn count_by_prefix(barcodes: Vec<Option<String>>, keep: impl Fn(&InHouseCode) -> bool) -> Vec<SeriesCount> {
    let mut places = HashMap::new();
    let mut series: Vec<SeriesCount> = Vec::new();
    for code in barcodes
        .iter()
        .filter_map(|barcode| in_house::parse(barcode.as_deref()))
        .filter(keep)
    {
        let place = *places.entry(code.prefix.clone()).or_insert_with(|| {
            series.push(SeriesCount {
                prefix: code.prefix,
                codes: 0,
            });

            series.len() - 1
        });
        series[place].codes += 1;
    }
    series.sort_by_key(|series| std::cmp::Reverse(series.codes));

    series
}

async fn names<M: Scoped>(ids: impl Iterator<Item = u64>) -> laravel::Result<HashMap<u64, String>> {
    let ids: HashSet<u64> = ids.filter(|id| *id != 0).collect();
    if ids.is_empty() {
        return Ok(HashMap::new());
    }

    let names = M::with_trashed()
        .await?
        .filter(col("id").is_in(ids.into_iter().collect::<Vec<_>>()))
        .select_column(col("id"))
        .select(["id", "name"])
        .get::<(u64, String)>()
        .await?;

    Ok(names.into_iter().collect())
}

/// The first two names, and how many more there are.
fn short_list(mut names: Vec<String>) -> String {
    names.sort_by(|a, b| compare(a, b));

    match names.len().checked_sub(2) {
        Some(more @ 1..) => format!("{} +{more}", names[..2].join(", ")),
        _ => names.join(", "),
    }
}

/// How PHP's `sort` compares texts: as numbers when both are.
fn compare(a: &str, b: &str) -> std::cmp::Ordering {
    if php::is_numeric(a) && php::is_numeric(b) {
        php::float_from_str(a).total_cmp(&php::float_from_str(b))
    } else {
        a.cmp(b)
    }
}

fn code(prefix: &str, (separator, width): &Style, number: i64) -> String {
    format!("{prefix}{separator}{number:0width$}", width = *width)
}

/// `VGW920–923`, or one code as itself.
fn range(prefix: &str, style: &Style, from: i64, to: i64) -> String {
    let first = code(prefix, style, from);

    if from == to {
        first
    } else {
        format!("{first}–{to:0width$}", width = style.1)
    }
}

/// A series, or one and the start of a number: `VGW`, `VGW93`, `CT 12`.
fn series_search(search: &str) -> Option<(&str, &str)> {
    let (letters, rest) = split_letters(search)?;
    let digits = rest.strip_prefix([' ', '-']).unwrap_or(rest);

    digits
        .bytes()
        .all(|byte| byte.is_ascii_digit())
        .then_some((letters, digits))
}

/// A series, maybe the start of a number, and part of a supplier's name: `VGW jaya`, `VGW93 jaya`.
fn series_and_name_search(search: &str) -> Option<(&str, &str, &str)> {
    let (letters, rest) = split_letters(search)?;
    let split = |rest: &'_ str| {
        let digits = rest.bytes().take_while(u8::is_ascii_digit).count();

        rest[digits..]
            .strip_prefix(' ')
            .filter(|name| !name.is_empty())
            .map(|name| (digits, name.len()))
    };
    let after_separator = rest.strip_prefix([' ', '-']);
    let (rest, (digits, name)) = after_separator
        .and_then(|rest| Some((rest, split(rest)?)))
        .or_else(|| Some((rest, split(rest)?)))?;

    Some((letters, &rest[..digits], &rest[rest.len() - name..]))
}

fn split_letters(search: &str) -> Option<(&str, &str)> {
    let rest = search.trim_start_matches(|c: char| c.is_ascii_alphabetic());
    let letters = &search[..search.len() - rest.len()];

    (!letters.is_empty()).then_some((letters, rest))
}
