//! `App\Services\VisvamsCatalogueRefresh`: starts VISVAM TRADERS (tenants 13 and 14) afresh on the
//! item sheet of 2026-12-15, with a new catalogue, new stock and no trading history.
//!
//! Per tenant, in one transaction, so that a failure leaves the tenant as it was:
//!
//! 1. A purge with Master Control's engine, which keeps a backup: every product except the system
//!    "Packaging & Add-ons" ones, all stock, and every transaction of sales, till, purchasing,
//!    payments and profit entries. Document numbering starts again, as in a new system.
//! 2. What those transactions left owing goes to zero: supplier and customer credit ledgers and
//!    balances. The purge does not cover these, so the old values go to a file of their own beside
//!    its backup. Categories, unlisted item codes, suppliers, customers, users, branches, tills,
//!    card machines, payment methods, deals, loyalty programs and settings stay.
//! 3. Every row of the sheet as its own product with its one supplier and prices. A product keeps
//!    the categories that its item code was filed under; a new code goes under
//!    General, To Categorise, New Items.
//! 4. Each positive available quantity as opening stock on the Main Branch.
//! 5. Each unlisted item code linked back to the product with the item code it was linked to, and
//!    every source row kept with its review flags.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::io::Write as _;
use std::sync::Arc;
use std::time::Duration;

use flate2::Compression;
use flate2::write::GzEncoder;
use laravel::config::app::Environment;
use laravel::db::{col, values};
use laravel::str;
use laravel::task::spawn_blocking;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json};

use super::Outcome;
use super::items_source::{ITEMS, ItemsSource};
use super::loading::{self, CHUNK, Load, Opening, Settings, TENANTS, Units};
use super::source::{self, Item, SUPPLIER_MASTER};
use crate::models::central::{Tenant, TenantDataPurge};
use crate::models::inventory::VisvamsImport;
use crate::models::lookups::Status;
use crate::support::json::{encode, encode_unicode};
use crate::support::raw_row::{self, TextRow};
use crate::support::{clock, exceptions, php_cache, shared, text};
use crate::tenancy::{Scoped, context};
use crate::tenants::data_purge::purge_catalog::Selection;
use crate::tenants::data_purge::purge_graph::PurgeGraph;
use crate::tenants::data_purge::{
    data_purge_service, purge_backup, purge_catalog, purge_config, purge_planner, tenant_statuses,
};
use crate::{cost_tracking, document_number_service};

/// The refresh a tenant has had. A tenant with it completed is skipped.
pub const KEY: &str = "visvams-catalogue-refresh-2026-12-15";

/// The purge's category for the products alone, not the categories or unlisted codes.
const PRODUCTS_PURGE: &str = "visvams_refresh_products";

const PURGE_CATEGORIES: [&str; 14] = [
    // Stock.
    "stock_lots",
    "stock_history",
    "stock_damages",
    // Sales and till.
    "sales_invoices",
    "sales_payments",
    "sales_pending",
    "sales_orders",
    "quotations",
    "sales_returns",
    "sales_repairs",
    "discount_codes",
    "till_sessions",
    "card_machine_ledger",
    // Purchasing.
    "purchasing_documents",
];

const MONEY_PURGE_CATEGORIES: [&str; 2] = ["supplier_payments", "profit_entries"];

const UNSORTED_DEPARTMENT: &str = "General";
const UNSORTED_MAIN: &str = "To Categorise";
const UNSORTED_SUB: &str = "New Items";

/// Seconds to let requests already under way finish once the workspace is paused, before the
/// refresh reads anything.
const SETTLE_SECONDS: u64 = 5;

/// Tables that must hold nothing of the workspace afterwards.
const TRADING_LEFT: [&str; 15] = [
    "invoices",
    "transactions",
    "returns",
    "grns",
    "purchase_orders",
    "return_grns",
    "supplier_payments",
    "quotations",
    "sales_orders",
    "held_sales",
    "expenses",
    "other_incomes",
    "pos_sessions",
    "supplier_ledgers",
    "customer_credit_ledger",
];

/// The department, main category and sub category that an item code is filed under.
type Category = (u64, Option<u64>, Option<u64>);

/// A product's id, SKU, department, main category and sub category.
type Filing = (u64, Option<String>, u64, Option<u64>, Option<u64>);

struct Balances {
    /// The file with the old values, on the purge's backup disk.
    backup: String,
    counts: Map<String, Value>,
    open_shifts_closed: u64,
}

/// Missing tenants, and tenants that are not VISVAM's by name, are left alone: the same code runs
/// on every installation.
pub async fn run(tenant_ids: &[u64]) -> laravel::Result<Vec<(u64, Outcome)>> {
    if tenant_ids.iter().any(|id| !TENANTS.contains(id)) {
        return Err(exceptions::runtime(
            "VISVAM data may only be loaded into tenants 13 and 14.",
        ));
    }

    let mut results = Vec::new();
    let mut source: Option<Arc<ItemsSource>> = None;
    for (id, tenant) in loading::tenants(tenant_ids).await? {
        let Some(tenant) = tenant else {
            results.push((id, Outcome::TenantMissing));
            continue;
        };
        if !loading::is_visvams(&tenant) {
            tracing::warn!(
                "VISVAM catalogue refresh: tenant {id} is \"{}\", not VISVAM; it was left untouched.",
                tenant.name
            );
            results.push((id, Outcome::NotVisvams));
            continue;
        }

        let sheet = match &source {
            Some(sheet) => sheet.clone(),
            None => {
                let sheet = Arc::new(spawn_blocking(ItemsSource::load).await??);
                source = Some(sheet.clone());
                sheet
            }
        };
        let tenant = Arc::new(tenant);
        let outcome = context::current()
            .run_for_tenant(tenant.clone(), Box::pin(refresh(&tenant, &sheet)))
            .await?;
        results.push((id, outcome));
    }

    Ok(results)
}

/// The workspace is paused while this runs, as for a database transfer: its pages and till syncs
/// answer 503 (tills keep their sales in the offline outbox meanwhile) and queued sales wait.
/// Otherwise a till still in use could add a shift, a held sale or an expense after the purge,
/// and the check at the end would roll everything back.
async fn refresh(tenant: &Tenant, source: &ItemsSource) -> laravel::Result<Outcome> {
    if loading::run_of(tenant.id, KEY).await? == Some(true) {
        return Ok(Outcome::AlreadyImported);
    }

    let pause = format!("tenant-database-maintenance:{}", tenant.id);
    let paused = !php_cache::has(&pause).await?;
    if paused {
        php_cache::put_value(&pause, &Value::Bool(true), 7200).await?;
        if laravel::config().app.env != Environment::Testing {
            tokio::time::sleep(Duration::from_secs(SETTLE_SECONDS)).await;
        }
    }

    let result = refresh_paused(tenant, source).await;
    if paused {
        php_cache::forget(&pause).await?;
    }

    result
}

async fn refresh_paused(tenant: &Tenant, source: &ItemsSource) -> laravel::Result<Outcome> {
    let mut purge: Option<TenantDataPurge> = None;
    let mut backup: Option<String> = None;
    let result = shared::transaction(async |_| {
        loading::lock_tenant(tenant.id).await?;

        if let Some(completed) = loading::run_of(tenant.id, KEY).await? {
            if !completed {
                return Err(exceptions::runtime(format!(
                    "Tenant {} has an incomplete VISVAM catalogue refresh; review before retrying.",
                    tenant.id
                )));
            }

            return Ok(Outcome::AlreadyImported);
        }

        let settings = loading::settings(Load::Refresh).await?;
        assert_columns().await?;

        // What the new products inherit from the old ones, read before they go.
        let categories = categories_by_code(tenant.id).await?;
        let unlisted = unlisted_links(tenant.id).await?;

        let open_shifts_closed = close_open_shifts(tenant.id).await?;
        let graph = PurgeGraph::load().await?;
        purge = clear(tenant, &graph).await?;
        let mut balances = reset_balances(tenant.id, &graph, &mut backup).await?;
        balances.open_shifts_closed = open_shifts_closed;
        Refresh {
            tenant_id: tenant.id,
            source,
            settings,
            now: clock::now(),
            unsorted: None,
        }
        .load(purge.as_ref(), &categories, &unlisted, balances)
        .await?;

        Ok(Outcome::Imported)
    })
    .await;

    // The purge's rows came back with the rollback; the backup files did not.
    if result.is_err() {
        if let Some(path) = purge.and_then(|purge| purge.backup_path)
            && purge_backup::exists(&path).await?
        {
            purge_backup::delete(&path).await?;
        }
        if let Some(path) = backup {
            purge_backup::delete(&path).await?;
        }
    }

    result
}

async fn assert_columns() -> laravel::Result<()> {
    let connection = shared::connection()?;
    for column in ["supplier_id", "default_selling_price", "department_id"] {
        if !connection.schema().has_column("products", column).await? {
            return Err(exceptions::runtime(format!(
                "Run the schema migrations first: products.{column} is missing."
            )));
        }
    }

    Ok(())
}

/// The ids of a table's rows that are still in use.
async fn live(table: &str, tenant_id: u64) -> laravel::Result<HashSet<u64>> {
    let mut query = shared::table(table).filter(col("tenant_id").eq(tenant_id));
    if shared::connection()?.schema().has_column(table, "deleted_at").await? {
        query = query.filter(col("deleted_at").is_null());
    }

    Ok(query.pluck("id").await?.into_iter().collect())
}

/// The department and categories that each item code is filed under now, by the code's key, when
/// they are still in use.
async fn categories_by_code(tenant_id: u64) -> laravel::Result<HashMap<String, Category>> {
    let departments = live("departments", tenant_id).await?;
    let mains = live("main_categories", tenant_id).await?;
    let subs = live("sub_categories", tenant_id).await?;
    let system: Vec<u64> = shared::table("main_categories")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("is_system").eq(true))
        .pluck("id")
        .await?;

    let mut map = HashMap::new();
    let mut after = 0;
    loop {
        let mut query = shared::table("products")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("department_id").is_not_null())
            .filter(col("id").gt(after));
        if !system.is_empty() {
            query = query.filter(col("main_category_id").is_null() | col("main_category_id").is_not_in(system.clone()));
        }
        let rows: Vec<Filing> = query
            .order_by(col("id").asc())
            .limit(2000)
            .select(["id", "sku", "department_id", "main_category_id", "sub_category_id"])
            .get()
            .await?;
        let Some(last) = rows.last() else {
            break;
        };
        after = last.0;

        for (_, sku, department, main, sub) in rows {
            let Some(sku) = sku else {
                continue;
            };
            if departments.contains(&department)
                && main.is_none_or(|main| mains.contains(&main))
                && sub.is_none_or(|sub| subs.contains(&sub))
            {
                map.entry(source::key(&sku)).or_insert((department, main, sub));
            }
        }
    }

    Ok(map)
}

/// Unlisted item codes linked to a product: the code's id and the key of the product's SKU.
async fn unlisted_links(tenant_id: u64) -> laravel::Result<Vec<(u64, String)>> {
    if !shared::connection()?.schema().has_table("unlisted_item_codes").await? {
        return Ok(Vec::new());
    }
    let rows: Vec<(u64, Option<String>)> = shared::table("unlisted_item_codes")
        .join("products", col("products.id").eq(col("unlisted_item_codes.product_id")))
        .filter(col("unlisted_item_codes.tenant_id").eq(tenant_id))
        .select(["unlisted_item_codes.id", "products.sku"])
        .get()
        .await?;

    Ok(rows
        .into_iter()
        .filter_map(|(id, sku)| {
            sku.filter(|sku| !sku.is_empty() && sku != "0")
                .map(|sku| (id, source::key(&sku)))
        })
        .collect())
}

/// Every till shift is deleted with the rest of the trading history, so a shift still open is
/// closed first: the purge will not delete an open one. Its sales go too, so there is nothing left
/// to count at the till. It is rolled back with the rest if the refresh fails.
async fn close_open_shifts(tenant_id: u64) -> laravel::Result<u64> {
    let open = tenant_statuses::id(tenant_id, Status::CTX_POS_SESSION, Status::SESSION_OPEN).await?;
    let closed = tenant_statuses::id(tenant_id, Status::CTX_POS_SESSION, Status::SESSION_CLOSED).await?;
    let (Some(open), Some(closed)) = (open, closed) else {
        return Ok(0);
    };

    let count = shared::table("pos_sessions")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("status_id").eq(open))
        .update(values! { status_id: closed, closed_at: clock::now(), updated_at: clock::now() })
        .await?;
    if count > 0 {
        tracing::warn!(
            "VISVAM catalogue refresh: closed {count} open till shift(s) on tenant {tenant_id} before clearing them."
        );
    }

    Ok(count)
}

/// Every numbered document goes, so numbering starts again as in a new system.
async fn clear(tenant: &Tenant, graph: &PurgeGraph) -> laravel::Result<Option<TenantDataPurge>> {
    let picked: Vec<Value> = PURGE_CATEGORIES
        .iter()
        .chain(&MONEY_PURGE_CATEGORIES)
        .map(|key| json!({"key": key}))
        .collect();
    let mut selections = purge_catalog::normalize(&Value::Array(picked), tenant.id).await?;
    // No operator is offered this category, so it is selected here.
    debug_assert!(purge_config::category(PRODUCTS_PURGE).is_some());
    selections.push(Selection {
        key: PRODUCTS_PURGE.to_owned(),
        filters: BTreeMap::new(),
    });
    selections.sort_by(|a, b| a.key.cmp(&b.key));

    let plan = purge_planner::plan(graph, tenant.id, &selections).await?;
    if plan.is_empty() {
        return Ok(None);
    }

    let note = format!(
        "VISVAM fresh start ({KEY}): the products, all stock and every transaction were cleared before the item sheet of 2026-12-15 was loaded. Categories, unlisted item codes, suppliers, customers and users were kept; supplier and customer balances were reset to zero."
    );
    let request = data_purge_service::Request {
        selections: &selections,
        expected_fingerprint: &plan.fingerprint,
        admin: None,
        continue_numbering: false,
        note: Some(&note),
    };

    data_purge_service::execute(tenant, &request).await.map(Some)
}

/// Empties the supplier and customer credit ledgers and sets every balance to zero: nothing is
/// owed for documents that are gone. The old rows and values go into a gzipped JSON file first.
///
/// A ledger entry is the workspace's by its own `tenant_id` or by its supplier or customer. The two
/// can disagree, and the check at the end counts by `tenant_id`, so going by the supplier alone
/// would leave an entry behind.
async fn reset_balances(tenant_id: u64, graph: &PurgeGraph, written: &mut Option<String>) -> laravel::Result<Balances> {
    let suppliers = || {
        shared::table("suppliers")
            .select(["id"])
            .filter(col("tenant_id").eq(tenant_id))
    };
    let customers = || {
        shared::table("customers")
            .select(["id"])
            .filter(col("tenant_id").eq(tenant_id))
    };
    let supplier_ledgers = || {
        shared::table("supplier_ledgers").filter(col("tenant_id").eq(tenant_id) | col("supplier_id").is_in(suppliers()))
    };
    let customer_ledgers = || {
        shared::table("customer_credit_ledger")
            .filter(col("tenant_id").eq(tenant_id) | col("customer_id").is_in(customers()))
    };
    let owing = || {
        shared::table("suppliers")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("outstanding_balance").ne(0) | col("opening_balance").ne(0))
    };
    let credit = || {
        shared::table("customer_credit_balances")
            .filter(col("customer_id").is_in(customers()))
            .filter(col("balance").ne(0))
    };

    let stray_suppliers: Vec<u64> = shared::table("supplier_ledgers")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("supplier_id").is_not_in(suppliers()))
        .pluck("id")
        .await?;
    let stray_customers: Vec<u64> = shared::table("customer_credit_ledger")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("customer_id").is_not_in(customers()))
        .pluck("id")
        .await?;
    if !stray_suppliers.is_empty() || !stray_customers.is_empty() {
        tracing::warn!(
            supplier_ledgers = ?stray_suppliers,
            customer_credit_ledger = ?stray_customers,
            "VISVAM catalogue refresh: tenant {tenant_id} has ledger entries whose supplier or customer is not in the workspace; they are backed up and cleared with the rest."
        );
    }

    let columns = [
        "id",
        "code",
        "name",
        "outstanding_balance",
        "opening_balance",
        "opening_balance_type",
    ];
    let texts = columns
        .iter()
        .map(|column| raw_row::text(column))
        .collect::<laravel::Result<Vec<_>>>()?;
    let rows: Vec<TextRow> = owing().select(texts).get().await?;
    let supplier_balances = rows
        .into_iter()
        .map(|row| row.named(columns.iter().map(|column| (*column, *column == "id"))))
        .collect::<laravel::Result<Vec<_>>>()?;
    let now = clock::now();
    let old = json!({
        "tenant_id": tenant_id,
        "import_key": KEY,
        "taken_at": clock::iso8601(now),
        "supplier_balances": supplier_balances,
        "supplier_ledgers": graph
            .rows("supplier_ledgers", supplier_ledgers().order_by(col("id").asc()))
            .await?,
        "customer_credit_balances": graph.rows("customer_credit_balances", credit()).await?,
        "customer_credit_ledger": graph
            .rows("customer_credit_ledger", customer_ledgers().order_by(col("id").asc()))
            .await?,
    });

    let path = format!(
        "{}/{tenant_id}/visvams-balances-{KEY}-{}.json.gz",
        purge_config::BACKUP_DIRECTORY,
        now.strftime("%Y%m%d%H%M%S")
    );
    let mut gzip = GzEncoder::new(Vec::new(), Compression::default());
    gzip.write_all(encode_unicode(&old, true).as_bytes())?;
    purge_backup::disk()?.put(&path, gzip.finish()?).await?;
    *written = Some(path.clone());

    let mut counts = Map::new();
    counts.insert(
        "supplier_ledger_entries".to_owned(),
        supplier_ledgers().delete().await?.into(),
    );
    counts.insert(
        "supplier_balances".to_owned(),
        owing()
            .update(values! { outstanding_balance: 0, opening_balance: 0, updated_at: clock::now() })
            .await?
            .into(),
    );
    counts.insert(
        "customer_credit_ledger_entries".to_owned(),
        customer_ledgers().delete().await?.into(),
    );
    counts.insert(
        "customer_credit_balances".to_owned(),
        credit()
            .update(values! { balance: 0, updated_at: clock::now() })
            .await?
            .into(),
    );

    Ok(Balances {
        backup: path,
        counts,
        open_shifts_closed: 0,
    })
}

/// The load of the sheet into one tenant.
struct Refresh<'a> {
    tenant_id: u64,
    source: &'a ItemsSource,
    settings: Settings,
    now: DateTime,
    /// General, To Categorise, New Items, once found or added.
    unsorted: Option<Category>,
}

impl Refresh<'_> {
    async fn load(
        mut self,
        purge: Option<&TenantDataPurge>,
        categories: &HashMap<String, Category>,
        unlisted: &[(u64, String)],
        balances: Balances,
    ) -> laravel::Result<()> {
        let (tenant_id, source, now) = (self.tenant_id, self.source, self.now);
        let costs = cost_tracking::enabled().await?;
        let branch_id = loading::main_branch(tenant_id).await?;
        let units = loading::units(Load::Refresh).await?;

        loading::assert_codes_free(tenant_id, source.products.iter()).await?;
        let (supplier_ids, supplier_flags) = self.suppliers().await?;

        let mut fingerprints = Map::new();
        for pinned in [ITEMS, SUPPLIER_MASTER] {
            fingerprints.insert(
                pinned.file.to_owned(),
                json!({"sha256": pinned.sha256, "rows": pinned.rows}),
            );
        }
        let run_id = loading::insert_id(
            "visvams_imports",
            values! {
                tenant_id: tenant_id,
                import_key: KEY,
                source_fingerprints: encode(&Value::Object(fingerprints)),
                source_reports: encode(&json!({"items": ITEMS.file, "suppliers": SUPPLIER_MASTER.file})),
                created_at: now,
                updated_at: now,
            },
        )
        .await?;

        let mut product_ids: HashMap<String, u64> = HashMap::new();
        let mut lots: Vec<(u64, &Item)> = Vec::new();
        let mut flag_counts: BTreeMap<&str, u64> = BTreeMap::new();
        let mut carried = 0_u64;

        for chunk in source.products.chunks(CHUNK) {
            let mut rows = Vec::with_capacity(chunk.len());
            let mut chunk_flags = Vec::with_capacity(chunk.len());
            for item in chunk {
                let mut flags = item.flags.clone();
                let category = match categories.get(&source::key(&item.sku)) {
                    Some(category) => {
                        carried += 1;
                        *category
                    }
                    None => {
                        flags.push("category_not_carried_over");
                        self.unsorted().await?
                    }
                };
                if let Some(flag) = supplier_flags.get(&item.supplier_code) {
                    flags.push(flag);
                }
                chunk_flags.push(flags);
                rows.push(self.product(item, category, &units, &supplier_ids, costs));
            }
            // A bulk insert: every check that a product save would make was made above for the
            // whole sheet, and nothing that exists is updated.
            loading::insert("products", rows).await?;

            let skus = chunk.iter().map(|item| item.sku.clone()).collect();
            loading::product_ids(tenant_id, skus, &mut product_ids).await?;

            let mut prices = Vec::with_capacity(chunk.len());
            let mut audit = Vec::with_capacity(chunk.len());
            for (item, flags) in chunk.iter().zip(chunk_flags) {
                let saved = (product_ids.get(&item.sku), supplier_ids.get(&item.supplier_code));
                let (Some(&product_id), Some(&supplier_id)) = saved else {
                    return Err(exceptions::runtime(format!(
                        "VISVAM product {} was not saved; the refresh was rolled back.",
                        item.sku
                    )));
                };

                prices.push(values! {
                    tenant_id: tenant_id,
                    product_id: product_id,
                    supplier_id: supplier_id,
                    supplier_price: item.cost.filter(|_| costs),
                    sale_price: item.selling_price,
                    max_discount: item.max_discount,
                    max_discount_type: item.max_discount_type,
                    created_at: now,
                    updated_at: now,
                });
                audit.push(values! {
                    tenant_id: tenant_id,
                    import_id: run_id,
                    product_id: product_id,
                    supplier_id: supplier_id,
                    source_file: ITEMS.file,
                    source_row: item.row as u64,
                    original_data: encode_unicode(&item.original, true),
                    review_flags: encode(&json!(flags)),
                    needs_review: !flags.is_empty(),
                });
                for flag in flags {
                    *flag_counts.entry(flag).or_default() += 1;
                }
                if item.opening_quantity > 0.0 {
                    lots.push((product_id, item));
                }
            }
            loading::insert("product_suppliers", prices).await?;
            let mut audit = audit.into_iter().peekable();
            while audit.peek().is_some() {
                loading::insert("visvams_import_rows", audit.by_ref().take(250).collect()).await?;
            }
        }

        let opening = loading::opening_stock(
            Load::Refresh,
            &self.settings,
            Opening {
                tenant_id,
                run_id,
                branch_id,
                lots: &lots,
                costs,
                now,
            },
        )
        .await?;
        let relinked = relink_unlisted(unlisted, &product_ids).await?;

        let mut counts = verify(
            tenant_id,
            run_id,
            source.products.len() as u64,
            &product_ids,
            lots.len() as u64,
        )
        .await?;
        counts.insert("categories_carried_over".to_owned(), carried.into());
        let added = supplier_flags
            .values()
            .filter(|flag| **flag == "supplier_added")
            .count();
        counts.insert("suppliers_added".to_owned(), added.into());
        counts.insert(
            "unlisted_codes_relinked".to_owned(),
            format!("{relinked} of {}", unlisted.len()).into(),
        );
        counts.insert("opening_quantity".to_owned(), opening.into());
        counts.insert("costs_recorded".to_owned(), costs.into());
        counts.insert("review_flags".to_owned(), json!(flag_counts));
        counts.insert("purge".to_owned(), json!(purge.map(|purge| &purge.uuid)));
        counts.insert(
            "purged_rows".to_owned(),
            purge.map_or(0, |purge| purge.total_rows).into(),
        );
        counts.insert("balances_reset".to_owned(), Value::Object(balances.counts));
        counts.insert("balances_backup".to_owned(), balances.backup.into());
        counts.insert("open_shifts_closed".to_owned(), balances.open_shifts_closed.into());

        shared::table("visvams_imports")
            .filter(col("id").eq(run_id))
            .update(values! {
                counts: encode(&Value::Object(counts)),
                completed_at: clock::now(),
                updated_at: clock::now(),
            })
            .await?;

        Ok(())
    }

    fn product(
        &self,
        item: &Item,
        (department, main, sub): Category,
        units: &Units,
        supplier_ids: &HashMap<String, u64>,
        costs: bool,
    ) -> laravel::db::Values {
        values! {
            tenant_id: self.tenant_id,
            uuid: str::ulid().to_string(),
            sku: item.sku.clone(),
            barcode: item.barcode.clone(),
            name: loading::product_name(&item.name),
            department_id: department,
            main_category_id: main,
            sub_category_id: sub,
            supplier_id: supplier_ids.get(&item.supplier_code).copied(),
            default_supplier_price: item.cost.filter(|_| costs),
            default_selling_price: item.selling_price,
            max_discount: item.max_discount,
            max_discount_type: item.max_discount_type,
            base_unit_id: units.of(item),
            is_active: true,
            vat_rate: 0,
            is_batch_tracked: self.settings.tracking.is_batch_tracked,
            is_serial_tracked: self.settings.tracking.is_serial_tracked,
            is_expiry_tracked: self.settings.tracking.is_expiry_tracked,
            created_at: self.now,
            updated_at: self.now,
        }
    }

    /// Each supplier that the sheet names. Suppliers are kept by the purge, so a master supplier is
    /// the workspace's supplier with its master code, added back from the master when it is gone. A
    /// supplier newer than the master is the workspace's supplier of that name, if it was already
    /// added here; else the one with its code, if that one has the same name; else it is added,
    /// under its code when the code is free. Returns the ids and the review flags, by sheet code.
    async fn suppliers(&self) -> laravel::Result<(HashMap<String, u64>, HashMap<String, &'static str>)> {
        let mut seen = HashSet::new();
        let needed: Vec<&str> = self
            .source
            .products
            .iter()
            .map(|item| item.supplier_code.as_str())
            .filter(|code| seen.insert(*code))
            .collect();
        let mut existing: Vec<(u64, Option<String>, String, Option<DateTime>)> = shared::table("suppliers")
            .filter(col("tenant_id").eq(self.tenant_id))
            .order_by(col("id").asc())
            .select(["id", "code", "name", "deleted_at"])
            .get()
            .await?;
        // The ones in use come first.
        existing.sort_by_key(|(.., deleted)| deleted.is_some());

        let mut ids = HashMap::new();
        let mut flags = HashMap::new();
        for code in &needed {
            let by_code = existing.iter().find(|(_, own, ..)| own.as_deref() == Some(*code));
            let found = match self.source.new_suppliers.get(*code) {
                None => by_code,
                Some(name) => {
                    let wanted = source::key(name);
                    existing.iter().find(|(_, _, name, _)| source::key(name) == wanted)
                }
            };
            if let Some((id, _, _, deleted)) = found {
                ids.insert((*code).to_owned(), *id);
                if deleted.is_some() {
                    flags.insert((*code).to_owned(), "supplier_archived");
                }
            }
        }

        for code in needed {
            if ids.contains_key(code) {
                continue;
            }
            let master = self.source.suppliers.get(code);
            let name = match master {
                Some(supplier) => supplier.name.clone(),
                None => self.source.new_suppliers.get(code).cloned().unwrap_or_default(),
            };
            let days = master.and_then(|supplier| supplier.credit_days);
            let term: Option<u64> = match days {
                None => None,
                Some(days) => shared::table("payment_terms")
                    .filter(col("tenant_id").eq(self.tenant_id))
                    .filter(col("net_days").eq(days))
                    .filter(col("is_active").eq(true))
                    .order_by(col("id").asc())
                    .limit(1)
                    .pluck("id")
                    .await?
                    .first()
                    .copied(),
            };
            // A code that the workspace already gave another supplier gets the next free one.
            let taken = existing.iter().any(|(_, own, ..)| own.as_deref() == Some(code));
            let own_code = if taken {
                document_number_service::next("supplier").await?
            } else {
                code.to_owned()
            };

            let id = loading::insert_id(
                "suppliers",
                values! {
                    tenant_id: self.tenant_id,
                    uuid: str::ulid().to_string(),
                    code: own_code,
                    name: name,
                    category: master.and_then(|supplier| supplier.category.clone()),
                    city: master.and_then(|supplier| supplier.city.clone()),
                    phone: master.and_then(|supplier| supplier.phone.clone()),
                    fax: master.and_then(|supplier| supplier.fax.clone()),
                    payment_terms_id: term,
                    credit_limit: 0,
                    outstanding_balance: 0,
                    opening_balance: 0,
                    opening_balance_type: "debit",
                    status_id: self.settings.supplier_status,
                    is_blacklisted: false,
                    created_at: self.now,
                    updated_at: self.now,
                },
            )
            .await?;
            ids.insert(code.to_owned(), id);
            flags.insert(code.to_owned(), "supplier_added");
        }

        Ok((ids, flags))
    }

    /// General, To Categorise, New Items, for item codes that are new: found or added once.
    async fn unsorted(&mut self) -> laravel::Result<Category> {
        if let Some(category) = self.unsorted {
            return Ok(category);
        }
        let (tenant_id, now) = (self.tenant_id, self.now);
        let reactivate = || values! { is_active: true, deleted_at: None::<DateTime>, updated_at: now };

        let found: Vec<u64> = shared::table("departments")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("name").eq(UNSORTED_DEPARTMENT))
            .limit(1)
            .pluck("id")
            .await?;
        let mut department = match found.first() {
            Some(&id) => {
                shared::table("departments")
                    .filter(col("id").eq(id))
                    .update(reactivate())
                    .await?;
                id
            }
            None => {
                let code = free_sort_code("departments", tenant_id, UNSORTED_DEPARTMENT, "DEP").await?;
                loading::insert_id(
                    "departments",
                    values! {
                        tenant_id: tenant_id,
                        name: UNSORTED_DEPARTMENT,
                        sort_code: code,
                        is_active: true,
                        created_at: now,
                        updated_at: now,
                    },
                )
                .await?
            }
        };

        // A main category's name is unique in a workspace.
        let found: Vec<(u64, Option<u64>)> = shared::table("main_categories")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("name").eq(UNSORTED_MAIN))
            .limit(1)
            .select(["id", "department_id"])
            .get()
            .await?;
        let main = match found.first() {
            Some(&(id, its_department)) => {
                shared::table("main_categories")
                    .filter(col("id").eq(id))
                    .update(reactivate())
                    .await?;
                department = its_department.unwrap_or(department);
                id
            }
            None => {
                let code = free_sort_code("main_categories", tenant_id, UNSORTED_MAIN, "CAT").await?;
                loading::insert_id(
                    "main_categories",
                    values! {
                        tenant_id: tenant_id,
                        department_id: department,
                        name: UNSORTED_MAIN,
                        sort_code: code,
                        is_active: true,
                        is_system: false,
                        created_at: now,
                        updated_at: now,
                    },
                )
                .await?
            }
        };

        let found: Vec<u64> = shared::table("sub_categories")
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("main_category_id").eq(main))
            .filter(col("name").eq(UNSORTED_SUB))
            .limit(1)
            .pluck("id")
            .await?;
        let sub = match found.first() {
            Some(&id) => {
                shared::table("sub_categories")
                    .filter(col("id").eq(id))
                    .update(reactivate())
                    .await?;
                id
            }
            None => {
                let code = free_sort_code("sub_categories", tenant_id, UNSORTED_SUB, "SUB").await?;
                loading::insert_id(
                    "sub_categories",
                    values! {
                        tenant_id: tenant_id,
                        main_category_id: main,
                        department_id: department,
                        name: text::limit(UNSORTED_SUB, 100),
                        sort_code: code,
                        is_active: true,
                        created_at: now,
                        updated_at: now,
                    },
                )
                .await?
            }
        };

        let category = (department, Some(main), Some(sub));
        self.unsorted = Some(category);

        Ok(category)
    }
}

/// The first sort code that no row of the tenant's table has, deleted rows included.
async fn free_sort_code(table: &str, tenant_id: u64, name: &str, default: &str) -> laravel::Result<String> {
    let mut candidates = loading::sort_code_candidates(name, default);
    loop {
        let code = candidates.next().expect("the candidates never end");
        let used = shared::table(table)
            .filter(col("tenant_id").eq(tenant_id))
            .filter(col("sort_code").eq(code.as_str()))
            .exists()
            .await?;
        if !used {
            return Ok(code);
        }
    }
}

async fn relink_unlisted(unlisted: &[(u64, String)], product_ids: &HashMap<String, u64>) -> laravel::Result<u64> {
    let by_key: HashMap<String, u64> = product_ids.iter().map(|(sku, id)| (source::key(sku), *id)).collect();

    let mut relinked = 0;
    for (code_id, key) in unlisted {
        if let Some(product_id) = by_key.get(key) {
            relinked += shared::table("unlisted_item_codes")
                .filter(col("id").eq(*code_id))
                .update(values! { product_id: *product_id })
                .await?;
        }
    }

    Ok(relinked)
}

/// Everything is where it should be, or nothing is kept.
async fn verify(
    tenant_id: u64,
    run_id: u64,
    expected: u64,
    product_ids: &HashMap<String, u64>,
    lot_count: u64,
) -> laravel::Result<Map<String, Value>> {
    let imported = || {
        shared::table("visvams_import_rows")
            .select(["product_id"])
            .filter(col("import_id").eq(run_id))
    };

    // No trading is left: the rows still there, by table.
    let connection = shared::connection()?;
    let mut left = Map::new();
    let mut transactions_left = 0;
    for table in TRADING_LEFT {
        if connection.schema().has_table(table).await? && connection.schema().has_column(table, "tenant_id").await? {
            let count = shared::table(table)
                .filter(col("tenant_id").eq(tenant_id))
                .count()
                .await?;
            if count > 0 {
                transactions_left += count;
                left.insert(table.to_owned(), count.into());
            }
        }
    }

    let products = shared::table("products")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("id").is_in(imported()))
        .count()
        .await?;
    let product_suppliers = shared::table("product_suppliers")
        .join(
            "visvams_import_rows",
            col("visvams_import_rows.product_id").eq(col("product_suppliers.product_id"))
                & col("visvams_import_rows.supplier_id").eq(col("product_suppliers.supplier_id")),
        )
        .filter(col("visvams_import_rows.import_id").eq(run_id))
        .filter(col("product_suppliers.tenant_id").eq(tenant_id))
        .count()
        .await?;
    let product_supplier = shared::table("products")
        .join(
            "visvams_import_rows",
            col("visvams_import_rows.product_id").eq(col("products.id"))
                & col("visvams_import_rows.supplier_id").eq(col("products.supplier_id")),
        )
        .filter(col("visvams_import_rows.import_id").eq(run_id))
        .count()
        .await?;
    let source_rows = if product_ids.len() as u64 == expected {
        shared::table("visvams_import_rows")
            .filter(col("import_id").eq(run_id))
            .count()
            .await? as i64
    } else {
        -1
    };
    let opening_lots = shared::table("stock_batches")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("product_id").is_in(imported()))
        .count()
        .await?;
    let opening_movements = shared::table("stock_movements")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("reference_type").eq(VisvamsImport::PHP_CLASS))
        .filter(col("reference_id").eq(run_id))
        .count()
        .await?;
    // No stock is left that the sheet did not post.
    let other_stock = shared::table("stock_batches")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("product_id").is_not_in(imported()))
        .filter(col("available_quantity").ne(0))
        .count()
        .await?;

    let mut counts = Map::new();
    counts.insert("products".to_owned(), products.into());
    counts.insert("product_suppliers".to_owned(), product_suppliers.into());
    counts.insert("product_supplier".to_owned(), product_supplier.into());
    counts.insert("source_rows".to_owned(), source_rows.into());
    counts.insert("opening_lots".to_owned(), opening_lots.into());
    counts.insert("opening_movements".to_owned(), opening_movements.into());
    counts.insert("transactions_left".to_owned(), transactions_left.into());
    counts.insert("other_stock".to_owned(), other_stock.into());

    if products != expected
        || product_suppliers != expected
        || product_supplier != expected
        || source_rows != expected as i64
        || opening_lots != lot_count
        || opening_movements != lot_count
        || other_stock != 0
        || transactions_left != 0
    {
        let mut failed = counts.clone();
        failed.insert("left_by_table".to_owned(), Value::Object(left));

        return Err(exceptions::runtime(format!(
            "VISVAM catalogue refresh verification failed; the refresh was rolled back. {}",
            encode(&Value::Object(failed))
        )));
    }

    Ok(counts)
}
