//! `App\Services\InHouseBarcodes`: the codes that a shop makes itself, such as `VGW9463`.
//!
//! The letters name a series and the number runs on, so a new product gets the next number of the
//! series that similar products carry.

use std::collections::{BTreeMap, HashMap};

use laravel::db::{Condition, col};

use crate::models::catalog::Product;
use crate::models::inventory::BarcodeLabel;
use crate::product_barcodes;
use crate::support::shared;
use crate::tenancy::{Scoped, context};

/// A lone code more than this far above the next one down is a one-off, such as a typo, and not how
/// far the series has got.
pub const STRAY_GAP: i64 = 1000;
/// The length of `products.barcode`.
pub const MAX_LENGTH: usize = 50;
pub const MAX_NUMBER: i64 = 999_999_999;

/// A code in its parts: the letters in capitals, the space or dash after them, and the number.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct InHouseCode {
    pub prefix: String,
    pub separator: String,
    pub number: String,
}

impl InHouseCode {
    pub fn number(&self) -> i64 {
        self.number.parse().unwrap_or(MAX_NUMBER)
    }
}

/// The code that a new product in this category would get now, for a form to show. Another product
/// may take it first, so never save it.
pub async fn suggest(
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    supplier_id: Option<u64>,
) -> laravel::Result<Option<String>> {
    match prefix_for(main_category_id, sub_category_id, supplier_id).await? {
        Some(prefix) => next(&prefix).await,
        None => Ok(None),
    }
}

/// The code to save on a new product, or `None` when its category has no series yet.
///
/// Call it in the transaction that inserts the product. The tenant's row stays locked until that
/// commits, so two products never get the same code.
pub async fn issue(
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    supplier_id: Option<u64>,
) -> laravel::Result<Option<String>> {
    let Some(prefix) = prefix_for(main_category_id, sub_category_id, supplier_id).await? else {
        return Ok(None);
    };

    shared::transaction(async |_| {
        shared::table("tenants")
            .filter(of_tenant("id"))
            .lock_for_update()
            .value::<u64>("id")
            .await?;

        next(&prefix).await
    })
    .await
}

/// The letters of the series that similar products carry. It's the most common one among the first
/// of these that has any: the same sub category and supplier, the sub category, the main category
/// and supplier, the main category. A tie goes to the series that was used last.
pub async fn prefix_for(
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
    supplier_id: Option<u64>,
) -> laravel::Result<Option<String>> {
    let Some(main_category_id) = main_category_id else {
        return Ok(None);
    };
    if context::current().tenant_id().is_none() {
        return Ok(None);
    }

    let products = Product::scoped()
        .await?
        .filter(Product::main_category_id.eq(main_category_id))
        .filter(Product::barcode.is_not_null())
        .select_column(Product::id)
        .select([
            "products.id",
            "products.sub_category_id",
            "products.supplier_id",
            "products.barcode",
        ])
        .get::<(u64, Option<u64>, Option<u64>, Option<String>)>()
        .await?;
    let coded: Vec<_> = products
        .into_iter()
        .filter_map(|(id, sub, supplier, barcode)| Some((parse(barcode.as_deref())?.prefix, id, sub, supplier)))
        .collect();

    let levels = [
        sub_category_id
            .is_some()
            .then_some((sub_category_id, supplier_id))
            .filter(|_| supplier_id.is_some()),
        sub_category_id.is_some().then_some((sub_category_id, None)),
        supplier_id.is_some().then_some((None, supplier_id)),
        Some((None, None)),
    ];
    for (sub_category_id, supplier_id) in levels.into_iter().flatten() {
        // How many products carry each series, and the newest of them.
        let mut series = HashMap::<&str, (usize, u64)>::new();
        for (prefix, id, sub, supplier) in &coded {
            let is_similar = (sub_category_id.is_none() || *sub == sub_category_id)
                && (supplier_id.is_none() || *supplier == supplier_id);
            if is_similar {
                let (count, latest) = series.entry(prefix).or_default();
                *count += 1;
                *latest = (*latest).max(*id);
            }
        }
        if let Some((prefix, _)) = series.into_iter().max_by_key(|(_, rank)| *rank) {
            return Ok(Some(prefix.to_owned()));
        }
    }

    Ok(None)
}

/// Splits a code of the shop's own: letters, at most one space or dash, and up to nine digits. It's
/// `None` for a maker's barcode (all digits), a SKU (`BEV-GEN-001`), and a printed label (`LBL-…`).
pub fn parse(code: Option<&str>) -> Option<InHouseCode> {
    let code = product_barcodes::normalize(code)?;
    let rest = code.trim_start_matches(|c: char| c.is_ascii_alphabetic());
    let prefix = &code[..code.len() - rest.len()];
    let number = rest.strip_prefix([' ', '-']).unwrap_or(rest);
    let separator = &rest[..rest.len() - number.len()];

    let has_shape =
        !prefix.is_empty() && (1..=9).contains(&number.len()) && number.bytes().all(|byte| byte.is_ascii_digit());
    let label = BarcodeLabel::CODE_PREFIX;
    let is_label = code
        .get(..label.len())
        .is_some_and(|start| start.eq_ignore_ascii_case(label));
    if !has_shape || is_label {
        return None;
    }

    Some(InHouseCode {
        prefix: prefix.to_ascii_uppercase(),
        separator: separator.to_owned(),
        number: number.to_owned(),
    })
}

/// The next free code of a series, spaced and padded like the code it follows: `ET05436` gives
/// `ET05437`. `None` when it wouldn't fit the column.
async fn next(prefix: &str) -> laravel::Result<Option<String>> {
    let mut taken = BTreeMap::new();
    for code in codes_in_series(prefix).await? {
        if let Some(code) = parse(code.as_deref()).filter(|code| code.prefix == prefix) {
            taken.entry(code.number()).or_insert(code);
        }
    }

    let numbers: Vec<i64> = taken.keys().copied().collect();
    let Some(last) = reached(&numbers) else {
        return Ok(Some(format!("{prefix}1")));
    };
    // Only a lone stray can be above where the series has got to.
    let mut number = last + 1;
    while taken.contains_key(&number) {
        number += 1;
    }
    let InHouseCode {
        separator,
        number: digits,
        ..
    } = &taken[&last];
    let code = format!("{prefix}{separator}{number:0width$}", width = digits.len());

    Ok((number <= MAX_NUMBER && code.len() <= MAX_LENGTH).then_some(code))
}

/// How far a series has got, from its numbers in ascending order: the highest, without any lone code
/// more than [`STRAY_GAP`] above the next one down. Two codes up there are a new run, and count.
pub fn reached(numbers: &[i64]) -> Option<i64> {
    let mut top = numbers.len().checked_sub(1)?;
    while top > 0 && numbers[top] - numbers[top - 1] > STRAY_GAP {
        top -= 1;
    }

    Some(numbers[top])
}

/// Every code in the tenant that may belong to the series, since a scan can land on any of them:
/// barcodes, SKUs and pack barcodes. Those of deleted products count, so that no code is given twice.
async fn codes_in_series(prefix: &str) -> laravel::Result<Vec<Option<String>>> {
    let mut codes = Vec::new();
    for (table, column) in [
        ("products", "barcode"),
        ("products", "sku"),
        ("product_units", "barcode"),
    ] {
        let found = shared::table(table)
            .filter(of_tenant("tenant_id"))
            .filter(in_series(column, prefix))
            .pluck::<Option<String>>(column)
            .await?;
        codes.extend(found);
    }

    Ok(codes)
}

/// PHP's `whereInSeries`: rows whose column may hold a code of the series, which is the letters and
/// then a digit, a space or a dash. Each is a range of the index. [`parse`] what comes back.
pub fn in_series(column: &str, prefix: &str) -> Condition {
    let after = ('0'..='9').chain([' ', '-']);

    after
        .map(|after| col(column).like(format!("{prefix}{after}%")))
        .reduce(|any, condition| any | condition)
        .expect("there are twelve characters")
}

/// Rows of the current tenant. Without one it's `$column IS NULL`, as PHP compares with null.
pub(crate) fn of_tenant(column: &str) -> Condition {
    match context::current().tenant_id() {
        Some(tenant_id) => col(column).eq(tenant_id),
        None => col(column).is_null(),
    }
}
