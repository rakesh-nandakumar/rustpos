//! `App\Services\Pos\TerminalChanges`: what changed since a till that's already open last asked.
//!
//! A till keeps the catalogue in the browser and asks every few seconds, so "nothing" has to cost
//! next to nothing: a few indexed reads on `updated_at`, and no product is built unless one of its
//! rows changed.
//!
//! `updated_at` is the time a row was written, not the time its transaction committed, and a long
//! GRN commits well after its first write. So every question looks [`OVERLAP`] further back than
//! the last one. What the till already has from that stretch is recognized by a fingerprint of the
//! rows' contents, because a second change may come within the same second.

use std::sync::LazyLock;
use std::time::UNIX_EPOCH;

use indexmap::IndexMap;
use laravel::db::{self, Builder, col};
use laravel::time::civil::DateTime;
use laravel::time::{Span, ToSpan};
use serde::Serialize;
use serde_json::{Map, Value, json};

use crate::support::raw_row::{self, TextRow};
use crate::support::{clock, digest, json as php_json, shared};
use crate::tenancy::context;

/// How far each question looks back past the last: the longest that a write may take to commit.
fn overlap() -> Span {
    120.seconds()
}

/// More changed rows than this, and the till gets the whole catalogue instead.
const MAX_ROWS: usize = 4000;

/// A till that was away for longer than this starts again from the whole catalogue.
const MAX_DAYS: i64 = 14;

/// The columns of each table that show up on a product at the till.
const SOURCES: [(&str, &[&str]); 5] = [
    (
        "products",
        &[
            "id",
            "name",
            "sku",
            "barcode",
            "image_url",
            "vat_rate",
            "is_active",
            "is_batch_tracked",
            "is_expiry_tracked",
            "main_category_id",
            "sub_category_id",
            "base_unit_id",
            "markup_percentage",
            "default_supplier_price",
            "default_selling_price",
            "max_discount",
            "max_discount_type",
            "deleted_at",
        ],
    ),
    (
        "product_suppliers",
        &["supplier_price", "sale_price", "max_discount", "max_discount_type"],
    ),
    ("branch_stock", &["quantity"]),
    (
        "stock_batches",
        &[
            "available_quantity",
            "sale_price",
            "batch_cost",
            "discount_limit_price",
            "min_sale_price",
            "expiry_date",
            "status_id",
            "deleted_at",
        ],
    ),
    ("product_serials", &["status_id", "deleted_at"]),
];

/// The products that changed.
#[derive(Clone, Debug, Default, Serialize)]
pub struct Products {
    pub ids: Vec<u64>,
    /// Product id to fingerprint. The till sends it back with its next question.
    pub seen: IndexMap<u64, String>,
}

/// The customers that changed.
#[derive(Clone, Debug, Default, Serialize)]
pub struct Customers {
    /// Those that the till offers, in the shape that the page carries them.
    pub rows: Vec<Value>,
    /// Those that it doesn't offer any more.
    pub removed: Vec<u64>,
    /// The till sends it back with its next question.
    pub seen: Option<String>,
}

/// A row that was written: when, and what's in it.
type Written = (String, String);

/// Where the next question starts from. Read it before the data that it goes with.
pub fn cursor() -> String {
    clock::format(clock::now())
}

/// The till's cursor, unless it's malformed, in the future or too old.
pub fn usable_cursor(cursor: &Value) -> Option<String> {
    let cursor = cursor.as_str().filter(|cursor| parse(cursor).is_some())?;
    let now = clock::now();
    let oldest = clock::format(now.saturating_sub(MAX_DAYS.days()));

    (*cursor <= *clock::format(now) && *cursor >= *oldest).then(|| cursor.to_owned())
}

/// The products with a row written since the cursor. `have` is the `seen` of the till's last answer.
/// `None` when there are too many to send one by one.
pub async fn products(branch_id: u64, cursor: &str, have: &Value) -> laravel::Result<Option<Products>> {
    let from = before(cursor);
    let mut written: IndexMap<u64, Vec<Written>> = IndexMap::new();

    for (table, columns) in SOURCES {
        let product = if table == "products" { "id" } else { "product_id" };
        let mut query = shared::table(table).filter(col("tenant_id").eq(context::current().tenant_id()));
        if ["branch_stock", "stock_batches"].contains(&table) {
            query = query.filter(col("branch_id").eq(branch_id));
        }
        let query = query
            .filter(col("updated_at").ge(&from))
            .order_by("id")
            .limit(MAX_ROWS as u64 + 1);

        let names = [("of_product", product), ("row_id", "id"), ("updated_at", "updated_at")];
        let names: Vec<_> = names
            .into_iter()
            .chain(columns.iter().map(|column| (*column, *column)))
            .collect();
        let rows = read(query, &names).await?;
        if rows.len() > MAX_ROWS {
            return Ok(None);
        }
        for row in rows {
            let id = row["of_product"].as_u64().unwrap_or_default();
            let (at, contents) = contents(row);
            written.entry(id).or_default().push((at, format!("{table}{contents}")));
        }
    }

    let recent = before(&self::cursor());
    let mut found = Products::default();
    for (id, written) in &written {
        let known = have.get(id.to_string()).and_then(Value::as_str);
        if known != fingerprint(written, &from).as_deref() {
            found.ids.push(*id);
        }
        // Only what the next question looks at again.
        if let Some(print) = fingerprint(written, &recent) {
            found.seen.insert(*id, print);
        }
    }

    Ok(Some(found))
}

/// The customers added or edited since the cursor. `None` when the till has them already.
pub async fn customers(cursor: &str, have: &Value) -> laravel::Result<Option<Customers>> {
    let query = shared::table("customers")
        .filter(col("tenant_id").eq(context::current().tenant_id()))
        .filter(col("updated_at").ge(before(cursor)))
        .order_by("id");
    let names = ["id", "business_name", "phone", "is_active", "deleted_at", "updated_at"].map(|name| (name, name));
    let rows = read(query, &names).await?;

    let written: Vec<Written> = rows.iter().cloned().map(contents).collect();
    if fingerprint(&written, &before(cursor)).as_deref() == have.as_str() {
        return Ok(None);
    }

    let mut found = Customers {
        seen: fingerprint(&written, &before(&self::cursor())),
        ..Customers::default()
    };
    for row in rows {
        if php_json::truthy(&row["is_active"]) && row["deleted_at"].is_null() {
            let shown = json!({ "id": row["id"], "business_name": row["business_name"], "phone": row["phone"] });
            found.rows.push(shown);
        } else {
            found.removed.extend(row["id"].as_u64());
        }
    }

    Ok(Some(found))
}

/// Stands for everything behind a product's figures that isn't one of its own rows: the
/// workspace's settings, its categories and units, a data purge, the application itself, and any
/// migration, since those that correct data don't all stamp the rows. When it changes, the till
/// gets the whole catalogue again.
pub async fn catalog_signature(branch_id: u64) -> laravel::Result<String> {
    let context = context::current();
    let mut parts = vec![
        json!(branch_id),
        json!(context.app_timezone().iana_name()),
        json!(*CODE_VERSION),
    ];
    let tables = [
        "tenant_settings",
        "main_categories",
        "sub_categories",
        "departments",
        "unit_of_measures",
    ];
    parts.extend(stamps(&tables).await?);

    let purge = shared::table("tenant_data_purges").filter(col("tenant_id").eq(context.tenant_id()));
    parts.push(json!(purge.max::<u64>("id").await?));
    let storage = shared::table("storage_settings");
    parts.push(json!(storage.max::<DateTime>("updated_at").await?.map(clock::format)));
    parts.push(json!(shared::table("migrations").max::<u64>("id").await?));

    Ok(sign(&Value::Array(parts)))
}

/// Stands for what the page reads once besides the catalogue: bundles, payment methods, unlisted
/// codes, settings, this user's permissions and so on. Grants, and dates that arrive, stamp no
/// row, so it also changes every few minutes. The till is only sent what really differs.
pub async fn page_signature(branch_id: u64) -> laravel::Result<String> {
    let mut parts = vec![
        json!(branch_id),
        json!(context::current().user_id().unwrap_or_default()),
        json!(laravel::now().timestamp().as_second() / 300),
    ];
    let tables = [
        "tenant_settings",
        "payment_methods",
        "card_machines",
        "unlisted_item_codes",
        "cart_discounts",
        "product_bundles",
        "bundle_items",
        "employees",
        "departments",
        "main_categories",
        "sub_categories",
        "unit_of_measures",
        "voucher_types",
        "cash_movement_reasons",
        "roles",
        "users",
    ];
    parts.extend(stamps(&tables).await?);

    Ok(sign(&Value::Array(parts)))
}

/// Stands for the sales on hold at the branch.
pub async fn held_signature(branch_id: u64) -> laravel::Result<String> {
    let (count, latest, ids): (u64, Option<String>, Option<String>) = shared::table("held_sales")
        .filter(col("tenant_id").eq(context::current().tenant_id()))
        .filter(col("branch_id").eq(branch_id))
        .filter(col("status").eq("held"))
        .select([
            db::raw!("COUNT(*)"),
            raw_row::text("MAX(updated_at)")?,
            raw_row::text("SUM(id)")?,
        ])
        .first_or_fail()
        .await?;

    Ok(sign(&json!({ "n": count, "latest": latest, "ids": ids })))
}

/// How many rows each table has for the workspace, and when one was last written.
async fn stamps(tables: &[&'static str]) -> laravel::Result<Vec<Value>> {
    let tenant_id = context::current().tenant_id();
    let queries: Vec<Builder> = tables
        .iter()
        .copied()
        .map(|table| {
            let columns = [
                db::raw!("{table}"),
                db::raw!("COUNT(*)"),
                raw_row::text("MAX(updated_at)")?,
            ];

            Ok(shared::table(table)
                .filter(col("tenant_id").eq(tenant_id))
                .select(columns))
        })
        .collect::<laravel::Result<_>>()?;
    let rows: Vec<(String, u64, Option<String>)> = db::union_all(queries).get().await?;

    let mut stamps: Vec<String> = rows
        .into_iter()
        .map(|(table, count, latest)| format!("{table}:{count}:{}", latest.unwrap_or_default()))
        .collect();
    stamps.sort_unstable();

    Ok(stamps.into_iter().map(Value::String).collect())
}

/// The rows of a query. `columns` are the names in the answer, and the columns behind them.
async fn read(query: Builder, columns: &[(&'static str, &'static str)]) -> laravel::Result<Vec<Map<String, Value>>> {
    let texts = columns
        .iter()
        .map(|(_, column)| raw_row::text(column))
        .collect::<laravel::Result<Vec<_>>>()?;
    let rows: Vec<TextRow> = query.select(texts).get().await?;

    rows.into_iter()
        .map(|row| row.named(columns.iter().map(|(name, _)| (*name, is_integer(name)))))
        .collect()
}

fn is_integer(column: &str) -> bool {
    column == "id" || column == "of_product" || column.ends_with("_id") || column.starts_with("is_")
}

fn contents(row: Map<String, Value>) -> Written {
    let at = row["updated_at"].as_str().unwrap_or_default().to_owned();

    (at, php_json::encode(&Value::Object(row)))
}

fn before(cursor: &str) -> String {
    let at = parse(cursor).unwrap_or_else(clock::now);

    clock::format(at.saturating_sub(overlap()))
}

fn parse(cursor: &str) -> Option<DateTime> {
    DateTime::strptime("%Y-%m-%d %H:%M:%S", cursor).ok()
}

/// Of the rows written since `from`. `None` without any.
fn fingerprint(written: &[Written], from: &str) -> Option<String> {
    let contents: Vec<&str> = written
        .iter()
        .filter(|(at, _)| at.as_str() >= from)
        .map(|(_, contents)| contents.as_str())
        .collect();

    (!contents.is_empty()).then(|| digest::md5(&contents.join("|"))[..12].to_owned())
}

fn sign(parts: &Value) -> String {
    digest::md5(&php_json::encode(parts))[..16].to_owned()
}

/// What works a product's figures out is part of this program, so a new build of it makes every
/// catalogue that a till kept stale.
static CODE_VERSION: LazyLock<String> = LazyLock::new(|| {
    let program = std::env::current_exe().and_then(std::fs::metadata);
    let build = program.and_then(|file| Ok((file.len(), file.modified()?)));

    build.map_or_else(
        |_| env!("CARGO_PKG_VERSION").to_owned(),
        |(size, modified)| {
            let modified = modified.duration_since(UNIX_EPOCH).unwrap_or_default();
            format!("{size}-{}", modified.as_secs())
        },
    )
});
