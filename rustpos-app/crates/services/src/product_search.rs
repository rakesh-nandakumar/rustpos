//! `App\Support\ProductSearch`: a product picker's search, best match first.
//!
//! PHP's `relationshipOptions` reads a Filament component, which has no counterpart here. A form
//! calls [`options_for`] with the relation's query instead.

use laravel::db::{self, Builder, Condition, col};

use crate::support::{php, text};
use crate::tenancy::Scoped;

/// The columns a product is searched by.
pub const COLUMNS: [&str; 3] = ["name", "sku", "barcode"];
pub const LIMIT: u64 = 50;

/// The key and title of up to `limit` rows, in order. A code that matches exactly, as a scan does, is
/// the only result.
pub async fn options_for<M: Scoped>(
    query: Builder<M>,
    search: &str,
    title: &str,
    columns: &[&str],
    key: &str,
    limit: u64,
) -> laravel::Result<Vec<(u64, String)>> {
    let search = php::trim(search);
    if search.is_empty() {
        return pluck(query, title, key, limit).await;
    }

    if let Some(is_exact) = any(identifiers(columns, title), |column| equals::<M>(column, search))? {
        let exact = pluck(query.clone().filter(is_exact), title, key, limit).await?;
        if !exact.is_empty() {
            return Ok(exact);
        }
    }

    let ranked = apply_ranked_search(query, search, title, columns)?;
    pluck(ranked.order_by(col(qualified::<M>(title))), title, key, limit).await
}

/// Keeps the rows that have the text in one of the columns, and puts the best match first.
pub fn apply_ranked_search<M: Scoped>(
    query: Builder<M>,
    search: &str,
    title: &str,
    columns: &[&str],
) -> laravel::Result<Builder<M>> {
    let search = php::trim(search);
    if search.is_empty() {
        return Ok(query);
    }
    let matches = any(columns.iter().copied(), |column| {
        Ok(like::<M>(column, &format!("%{search}%")))
    })?;

    apply_ranked_order(query.filter(matches), search, title, columns)
}

/// Only the order, for a query with its own conditions. The best match is a code that is the text,
/// then a title that is, a code that starts with it, a title that does, a code that has it, and a
/// title that has it.
pub fn apply_ranked_order<M: Scoped>(
    mut query: Builder<M>,
    search: &str,
    title: &str,
    columns: &[&str],
) -> laravel::Result<Builder<M>> {
    let search = php::trim(search);
    if search.is_empty() {
        return Ok(query);
    }
    let (starts, contains) = (format!("{search}%"), format!("%{search}%"));
    let codes = || identifiers(columns, title);
    let tiers = [
        any(codes(), |column| equals::<M>(column, search))?,
        Some(equals::<M>(title, search)?),
        any(codes(), |column| Ok(like::<M>(column, &starts)))?,
        Some(like::<M>(title, &starts)),
        any(codes(), |column| Ok(like::<M>(column, &contains)))?,
        Some(like::<M>(title, &contains)),
    ];

    // PHP numbers the tiers in a CASE. "In this tier or a better one", tier by tier, sorts the same.
    let mut so_far: Option<Condition> = None;
    for tier in tiers.into_iter().flatten() {
        let reached = match so_far {
            Some(better) => better | tier,
            None => tier,
        };
        query = query.order_by(db::expr(reached.clone()).desc());
        so_far = Some(reached);
    }

    Ok(query)
}

async fn pluck<M: Scoped>(
    query: Builder<M>,
    title: &str,
    key: &str,
    limit: u64,
) -> laravel::Result<Vec<(u64, String)>> {
    query
        .limit(limit)
        .select_column(col(qualified::<M>(key)))
        .select([qualified::<M>(key), qualified::<M>(title)])
        .get::<(u64, String)>()
        .await
}

fn identifiers<'a>(columns: &'a [&'a str], title: &'a str) -> impl Iterator<Item = &'a str> {
    columns.iter().copied().filter(move |column| *column != title)
}

fn any<'a>(
    columns: impl Iterator<Item = &'a str>,
    condition: impl Fn(&str) -> laravel::Result<Condition>,
) -> laravel::Result<Option<Condition>> {
    let mut any: Option<Condition> = None;
    for column in columns {
        let condition = condition(column)?;
        any = Some(match any {
            Some(any) => any | condition,
            None => condition,
        });
    }

    Ok(any)
}

/// An empty column is no match, and not the NULL that would sort apart from one.
fn equals<M: Scoped>(column: &str, search: &str) -> laravel::Result<Condition> {
    let column = qualified::<M>(column);

    Ok(col(column.as_str()).is_not_null() & text::eq(&column, search)?)
}

fn like<M: Scoped>(column: &str, pattern: &str) -> Condition {
    let column = qualified::<M>(column);

    col(column.as_str()).is_not_null() & col(column.as_str()).like(pattern.to_owned())
}

fn qualified<M: Scoped>(column: &str) -> String {
    if column.contains('.') {
        column.to_owned()
    } else {
        format!("{}.{column}", M::META.table)
    }
}
