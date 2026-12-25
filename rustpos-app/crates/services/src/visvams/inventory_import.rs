//! `App\Services\VisvamsInventoryImport`: replaces everything that VISVAM TRADERS (tenants 13 and
//! 14) had in the system with the first catalogue.
//!
//! Per tenant, in one transaction, so that a failure leaves the tenant as it was:
//!
//! 1. A purge with Master Control's engine: products and categories, stock, suppliers and their
//!    payments, purchasing and sales documents and promotions. It writes a backup, so the old
//!    data can be restored. Users, branches, tills, customers, settings and lookups stay.
//! 2. The supplier master, the department, main and sub category tree, and every item as its own
//!    product with its one supplier and that supplier's prices.
//! 3. Each positive available quantity as opening stock on the Main Branch: a lot, the branch
//!    total and a Bin Card line. Not a purchase: no GRN and nothing owed to a supplier.
//! 4. Every source row, as delivered, with its review flags (`visvams:review`).

use std::collections::hash_map::Entry;
use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::Arc;

use laravel::db::{col, values};
use laravel::str;
use laravel::task::spawn_blocking;
use laravel::time::civil::DateTime;
use serde_json::{Map, Value, json};

use super::Outcome;
use super::catalogue_source::{CatalogueSource, PRODUCTS};
use super::loading::{self, CHUNK, Load, Opening, Settings, TENANTS};
use super::source::SUPPLIER_MASTER;
use crate::cost_tracking;
use crate::models::central::{Tenant, TenantDataPurge};
use crate::models::inventory::VisvamsImport;
use crate::support::json::{encode, encode_unicode};
use crate::support::{clock, exceptions, php, shared, text};
use crate::tenancy::{Scoped, context};
use crate::tenants::data_purge::purge_graph::PurgeGraph;
use crate::tenants::data_purge::{data_purge_service, purge_backup, purge_catalog, purge_planner};

/// The load a tenant has had. A tenant with a completed import under this key is skipped; a new
/// key reloads every VISVAM tenant.
pub const KEY: &str = "visvams-catalogue-2026-12-08";

/// The data-purge categories that make up everything the old catalogue touched.
pub const PURGE_CATEGORIES: [&str; 15] = [
    "catalog_products",
    "catalog_promotions",
    "stock_lots",
    "stock_history",
    "stock_damages",
    "suppliers",
    "supplier_payments",
    "purchasing_documents",
    "sales_invoices",
    "sales_payments",
    "sales_pending",
    "sales_orders",
    "quotations",
    "sales_returns",
    "discount_codes",
];

/// Tables whose rows are a workspace's own trading on this server. A workspace with any is left
/// as it is unless the reload is forced.
const TRADING_TABLES: [&str; 6] = [
    "invoices",
    "grns",
    "sales_orders",
    "quotations",
    "supplier_payments",
    "held_sales",
];

/// Missing tenants are skipped, never replaced or made up. So is a tenant that has sales,
/// receipts or payments of its own, unless `force`.
pub async fn run(tenant_ids: &[u64], force: bool) -> laravel::Result<Vec<(u64, Outcome)>> {
    if tenant_ids.iter().any(|id| !TENANTS.contains(id)) {
        return Err(exceptions::runtime(
            "VISVAM data may only be imported into tenants 13 and 14.",
        ));
    }

    let mut results = Vec::new();
    let mut source: Option<Arc<CatalogueSource>> = None;
    for (id, tenant) in loading::tenants(tenant_ids).await? {
        let Some(tenant) = tenant else {
            results.push((id, Outcome::TenantMissing));
            continue;
        };
        if !loading::is_visvams(&tenant) {
            tracing::warn!(
                "VISVAM import: tenant {id} is \"{}\", not VISVAM; it was left untouched.",
                tenant.name
            );
            results.push((id, Outcome::NotVisvams));
            continue;
        }

        let catalogue = match &source {
            Some(catalogue) => catalogue.clone(),
            None => {
                let catalogue = Arc::new(spawn_blocking(CatalogueSource::load).await??);
                source = Some(catalogue.clone());
                catalogue
            }
        };
        let tenant = Arc::new(tenant);
        let outcome = context::current()
            .run_for_tenant(tenant.clone(), Box::pin(reload(&tenant, &catalogue, force)))
            .await?;
        results.push((id, outcome));
    }

    Ok(results)
}

/// The trading tables that a workspace has rows in.
pub async fn trading_records(tenant_id: u64) -> laravel::Result<Vec<&'static str>> {
    let connection = shared::connection()?;
    let mut found = Vec::new();
    for table in TRADING_TABLES {
        if connection.schema().has_table(table).await?
            && connection.schema().has_column(table, "tenant_id").await?
            && shared::table(table)
                .filter(col("tenant_id").eq(tenant_id))
                .exists()
                .await?
        {
            found.push(table);
        }
    }

    Ok(found)
}

async fn reload(tenant: &Tenant, source: &CatalogueSource, force: bool) -> laravel::Result<Outcome> {
    let mut purge: Option<TenantDataPurge> = None;
    let result = shared::transaction(async |_| {
        loading::lock_tenant(tenant.id).await?;

        if let Some(completed) = loading::run_of(tenant.id, KEY).await? {
            if !completed {
                return Err(exceptions::runtime(format!(
                    "Tenant {} has an incomplete VISVAM import; review before retrying.",
                    tenant.id
                )));
            }

            return Ok(Outcome::AlreadyImported);
        }

        // Never clears what the workspace traded here by itself: only when told to.
        let trading = trading_records(tenant.id).await?;
        if !trading.is_empty() && !force {
            tracing::warn!(
                "VISVAM import: tenant {id} has records of its own ({}); it was left untouched. To replace them as well, run `visvams:import --tenant={id} --force` (a restorable backup is kept).",
                trading.join(", "),
                id = tenant.id,
            );

            return Ok(Outcome::KeptTradingRecords);
        }

        let settings = loading::settings(Load::Import).await?;
        purge = clear(tenant).await?;
        tidy(tenant.id, source).await?;
        import(tenant.id, source, purge.as_ref(), &settings).await?;

        Ok(Outcome::Imported)
    })
    .await;

    // The purge's rows came back with the rollback; its backup file did not.
    if result.is_err()
        && let Some(path) = purge.and_then(|purge| purge.backup_path)
        && purge_backup::exists(&path).await?
    {
        purge_backup::delete(&path).await?;
    }

    result
}

async fn clear(tenant: &Tenant) -> laravel::Result<Option<TenantDataPurge>> {
    let picked: Vec<Value> = PURGE_CATEGORIES.iter().map(|key| json!({"key": key})).collect();
    let selections = purge_catalog::normalize(&Value::Array(picked), tenant.id).await?;
    let graph = PurgeGraph::load().await?;
    let plan = purge_planner::plan(&graph, tenant.id, &selections).await?;
    if plan.is_empty() {
        return Ok(None);
    }

    let note = format!(
        "VISVAM catalogue reload ({KEY}): the old catalogue, stock, suppliers, purchasing and sales were cleared before the new data set was loaded."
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

/// What the purge leaves that belonged to the old catalogue: its import records, and the
/// departments that nothing is filed under any more.
async fn tidy(tenant_id: u64, source: &CatalogueSource) -> laravel::Result<()> {
    for table in ["visvams_import_rows", "visvams_imports"] {
        shared::table(table)
            .filter(col("tenant_id").eq(tenant_id))
            .delete()
            .await?;
    }

    let mut unused = shared::table("departments")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("name").is_not_in(source.departments()));
    for table in ["main_categories", "sub_categories", "products", "suppliers"] {
        let used = shared::table(table)
            .select(["department_id"])
            .filter(col("department_id").is_not_null());
        unused = unused.filter(col("id").is_not_in(used));
    }
    unused.delete().await?;

    Ok(())
}

async fn import(
    tenant_id: u64,
    source: &CatalogueSource,
    purge: Option<&TenantDataPurge>,
    settings: &Settings,
) -> laravel::Result<()> {
    let now = clock::now();
    let costs = cost_tracking::enabled().await?;
    let branch_id = loading::main_branch(tenant_id).await?;
    let units = loading::units(Load::Import).await?;

    loading::assert_codes_free(tenant_id, source.products.iter().map(|product| &product.item)).await?;

    let supplier_ids = suppliers(tenant_id, source, settings.supplier_status, now).await?;
    let filed = categories(tenant_id, source, now).await?;

    let mut fingerprints = Map::new();
    for pinned in [PRODUCTS, SUPPLIER_MASTER] {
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
            source_reports: encode_unicode(&Value::Object(source.reports.clone()), false),
            created_at: now,
            updated_at: now,
        },
    )
    .await?;

    // A schema older than these columns takes the data without them.
    let connection = shared::connection()?;
    let own_supplier = connection.schema().has_column("products", "supplier_id").await?;
    let own_prices = connection
        .schema()
        .has_column("products", "default_selling_price")
        .await?;

    let mut product_ids: HashMap<String, u64> = HashMap::new();
    let mut lots = Vec::new();
    let mut flag_counts: BTreeMap<&str, u64> = BTreeMap::new();

    for chunk in source.products.chunks(CHUNK) {
        let mut rows = Vec::with_capacity(chunk.len());
        for product in chunk {
            let item = &product.item;
            let [department, main, sub] = filed.of(product)?;
            let mut row = values! {
                tenant_id: tenant_id,
                uuid: str::ulid().to_string(),
                sku: item.sku.clone(),
                barcode: item.barcode.clone(),
                name: loading::product_name(&item.name),
                department_id: department,
                main_category_id: main,
                sub_category_id: sub,
                base_unit_id: units.of(item),
                is_active: true,
                vat_rate: 0,
                is_batch_tracked: settings.tracking.is_batch_tracked,
                is_serial_tracked: settings.tracking.is_serial_tracked,
                is_expiry_tracked: settings.tracking.is_expiry_tracked,
                created_at: now,
                updated_at: now,
            };
            if own_supplier {
                row = row.set("supplier_id", supplier_ids.get(&item.supplier_code).copied());
            }
            if own_prices {
                row = row
                    .set("default_supplier_price", item.cost.filter(|_| costs))
                    .set("default_selling_price", item.selling_price)
                    .set("max_discount", item.max_discount)
                    .set("max_discount_type", item.max_discount_type);
            }
            rows.push(row);
        }
        // A bulk insert: every check that a product save would make was made above for the
        // whole data set, and nothing that exists is updated.
        loading::insert("products", rows).await?;

        let skus = chunk.iter().map(|product| product.item.sku.clone()).collect();
        loading::product_ids(tenant_id, skus, &mut product_ids).await?;

        let mut prices = Vec::with_capacity(chunk.len());
        let mut audit = Vec::with_capacity(chunk.len());
        for product in chunk {
            let item = &product.item;
            let saved = (product_ids.get(&item.sku), supplier_ids.get(&item.supplier_code));
            let (Some(&product_id), Some(&supplier_id)) = saved else {
                return Err(exceptions::runtime(format!(
                    "VISVAM product {} was not saved; the import was rolled back.",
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
                source_file: PRODUCTS.file,
                source_row: item.row as u64,
                original_data: encode_unicode(&item.original, true),
                review_flags: encode(&json!(item.flags)),
                needs_review: !item.flags.is_empty(),
            });
            for flag in &item.flags {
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
        Load::Import,
        settings,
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

    // Everything is where it should be, or nothing is kept.
    let expected = source.products.len() as u64;
    let imported = || {
        shared::table("visvams_import_rows")
            .select(["product_id"])
            .filter(col("import_id").eq(run_id))
    };
    let products = shared::table("products")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("id").is_in(imported()))
        .count()
        .await?;
    // Each product with exactly the supplier that its source row names.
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
    let source_rows = if product_ids.len() as u64 == expected {
        shared::table("visvams_import_rows")
            .filter(col("import_id").eq(run_id))
            .count()
            .await? as i64
    } else {
        -1
    };
    let codes: Vec<&String> = supplier_ids.keys().collect();
    let suppliers = shared::table("suppliers")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("code").is_in(codes.into_iter().cloned().collect::<Vec<_>>()))
        .count()
        .await?;
    let opening_lots = shared::table("stock_batches")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("branch_id").eq(branch_id))
        .filter(col("product_id").is_in(imported()))
        .count()
        .await?;
    // Each product's own supplier is the one that its source row names.
    let product_supplier = if own_supplier {
        let count = shared::table("products")
            .join(
                "visvams_import_rows",
                col("visvams_import_rows.product_id").eq(col("products.id"))
                    & col("visvams_import_rows.supplier_id").eq(col("products.supplier_id")),
            )
            .filter(col("visvams_import_rows.import_id").eq(run_id))
            .count()
            .await?;
        Some(count)
    } else {
        None
    };
    let opening_movements = shared::table("stock_movements")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("reference_type").eq(VisvamsImport::PHP_CLASS))
        .filter(col("reference_id").eq(run_id))
        .count()
        .await?;

    let counts = json!({
        "products": products,
        "product_suppliers": product_suppliers,
        "source_rows": source_rows,
        "suppliers": suppliers,
        "opening_lots": opening_lots,
        "product_supplier": product_supplier,
        "opening_movements": opening_movements,
    });
    let lot_count = lots.len() as u64;
    if products != expected
        || product_suppliers != expected
        || source_rows != expected as i64
        || suppliers != source.suppliers.len() as u64
        || product_supplier.is_some_and(|count| count != expected)
        || opening_lots != lot_count
        || opening_movements != lot_count
    {
        return Err(exceptions::runtime(format!(
            "VISVAM import verification failed; the import was rolled back. {}",
            encode(&counts)
        )));
    }

    let mains: Vec<u64> = filed.mains.values().copied().collect();
    let supplier_contacts = shared::table("supplier_contacts")
        .filter(col("tenant_id").eq(tenant_id))
        .count()
        .await?;
    let sub_categories = shared::table("sub_categories")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("main_category_id").is_in(mains.clone()))
        .count()
        .await?;

    let Value::Object(mut counts) = counts else {
        unreachable!("an object was built above");
    };
    counts.insert("supplier_contacts".to_owned(), supplier_contacts.into());
    counts.insert("main_categories".to_owned(), mains.len().into());
    counts.insert("sub_categories".to_owned(), sub_categories.into());
    counts.insert("opening_quantity".to_owned(), opening.into());
    counts.insert("costs_recorded".to_owned(), costs.into());
    counts.insert("review_flags".to_owned(), json!(flag_counts));
    counts.insert("purge".to_owned(), json!(purge.map(|purge| &purge.uuid)));
    counts.insert(
        "purged_rows".to_owned(),
        purge.map_or(0, |purge| purge.total_rows).into(),
    );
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

/// The supplier master, with each code as given. Credit days become the matching Payment Terms,
/// and a real contact person becomes the supplier's primary contact. Returns code to id.
async fn suppliers(
    tenant_id: u64,
    source: &CatalogueSource,
    status: u64,
    now: DateTime,
) -> laravel::Result<HashMap<String, u64>> {
    let mut terms: HashMap<i64, u64> = HashMap::new();
    let mut rows = Vec::with_capacity(source.suppliers.len());

    for supplier in source.suppliers.values() {
        let term = match supplier.credit_days {
            None => None,
            Some(days) => Some(match terms.get(&days) {
                Some(term) => *term,
                None => {
                    let term = payment_term(tenant_id, days, now).await?;
                    terms.insert(days, term);
                    term
                }
            }),
        };

        rows.push(values! {
            tenant_id: tenant_id,
            uuid: str::ulid().to_string(),
            code: supplier.code.clone(),
            name: supplier.name.clone(),
            category: supplier.category.clone(),
            city: supplier.city.clone(),
            phone: supplier.phone.clone(),
            fax: supplier.fax.clone(),
            payment_terms_id: term,
            credit_limit: 0,
            outstanding_balance: 0,
            opening_balance: 0,
            opening_balance_type: "debit",
            status_id: status,
            is_blacklisted: false,
            created_at: now,
            updated_at: now,
        });
    }

    let mut rows = rows.into_iter().peekable();
    while rows.peek().is_some() {
        loading::insert("suppliers", rows.by_ref().take(200).collect()).await?;
    }

    let found: Vec<(u64, String)> = shared::table("suppliers")
        .filter(col("tenant_id").eq(tenant_id))
        .select(["id", "code"])
        .get()
        .await?;
    let ids: HashMap<String, u64> = found.into_iter().map(|(id, code)| (code, id)).collect();

    let mut contacts = Vec::new();
    for (code, supplier) in &source.suppliers {
        if let (Some(person), Some(id)) = (&supplier.contact_person, ids.get(code)) {
            contacts.push(values! {
                tenant_id: tenant_id,
                uuid: str::ulid().to_string(),
                supplier_id: *id,
                name: text::limit(person, 100),
                is_primary: true,
                created_at: now,
                updated_at: now,
            });
        }
    }
    let mut contacts = contacts.into_iter().peekable();
    while contacts.peek().is_some() {
        loading::insert("supplier_contacts", contacts.by_ref().take(200).collect()).await?;
    }

    Ok(ids)
}

/// The workspace's payment term for this many credit days, added when there is none.
async fn payment_term(tenant_id: u64, days: i64, now: DateTime) -> laravel::Result<u64> {
    let code = if days == 0 {
        "cod".to_owned()
    } else {
        format!("net{days}")
    };
    let found: Vec<(u64, String)> = shared::table("payment_terms")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("code").eq(code.as_str()) | (col("net_days").eq(days) & col("is_active").eq(true)))
        .order_by(col("id").asc())
        .select(["id", "code"])
        .get()
        .await?;
    // The one with the code comes first, then the oldest.
    let existing = found
        .iter()
        .find(|(_, found)| found.eq_ignore_ascii_case(&code))
        .or_else(|| found.first());
    if let Some((id, _)) = existing {
        return Ok(*id);
    }

    loading::insert_id(
        "payment_terms",
        values! {
            tenant_id: tenant_id,
            code: code,
            name: if days == 1 { "Net 1 Day".to_owned() } else { format!("Net {days} Days") },
            net_days: days,
            sort_order: 100 + days,
            is_active: true,
            created_at: now,
            updated_at: now,
        },
    )
    .await
}

/// The ids of the category tree, by the source's names.
struct Filed<'a> {
    departments: HashMap<&'a str, u64>,
    mains: HashMap<(&'a str, &'a str), u64>,
    subs: HashMap<(&'a str, &'a str, &'a str), u64>,
}

impl Filed<'_> {
    /// Department, main category and sub category.
    fn of(&self, product: &super::catalogue_source::CatalogueProduct) -> laravel::Result<[u64; 3]> {
        let (department, main, sub) = (
            product.department.as_str(),
            product.main_category.as_str(),
            product.sub_category.as_str(),
        );
        let ids = (
            self.departments.get(department),
            self.mains.get(&(department, main)),
            self.subs.get(&(department, main, sub)),
        );
        match ids {
            (Some(&department), Some(&main), Some(&sub)) => Ok([department, main, sub]),
            _ => Err(exceptions::logic("A VISVAM product's category was not created.")),
        }
    }
}

/// Department, main category and sub category, as in the source. A main category's name is unique
/// in a workspace, so one that two departments use is named after its department the second time
/// ("Electrical Items (Default Department)").
async fn categories<'a>(tenant_id: u64, source: &'a CatalogueSource, now: DateTime) -> laravel::Result<Filed<'a>> {
    let key = |value: &str| php::trim(value).to_uppercase();
    let mut department_codes = codes_in_use("departments", tenant_id).await?;
    let mut main_codes = codes_in_use("main_categories", tenant_id).await?;
    let mut sub_codes = codes_in_use("sub_categories", tenant_id).await?;
    let names: Vec<String> = shared::table("main_categories")
        .filter(col("tenant_id").eq(tenant_id))
        .pluck("name")
        .await?;
    let mut main_names: HashSet<String> = names.iter().map(|name| key(name)).collect();
    let mut sub_names: HashMap<(&str, &str), HashSet<String>> = HashMap::new();
    let mut filed = Filed {
        departments: HashMap::new(),
        mains: HashMap::new(),
        subs: HashMap::new(),
    };

    for product in &source.products {
        let (department, main, sub) = (
            product.department.as_str(),
            product.main_category.as_str(),
            product.sub_category.as_str(),
        );

        let department_id = match filed.departments.get(department) {
            Some(id) => *id,
            None => {
                let found: Vec<u64> = shared::table("departments")
                    .filter(col("tenant_id").eq(tenant_id))
                    .filter(col("name").eq(department))
                    .limit(1)
                    .pluck("id")
                    .await?;
                let id = match found.first() {
                    Some(&id) => {
                        shared::table("departments")
                            .filter(col("id").eq(id))
                            .update(values! { is_active: true, deleted_at: None::<DateTime>, updated_at: now })
                            .await?;
                        id
                    }
                    None => {
                        loading::insert_id(
                            "departments",
                            values! {
                                tenant_id: tenant_id,
                                name: department,
                                sort_code: sort_code(department, "DEP", &mut department_codes),
                                is_active: true,
                                created_at: now,
                                updated_at: now,
                            },
                        )
                        .await?
                    }
                };
                filed.departments.insert(department, id);
                id
            }
        };

        let main_id = match filed.mains.get(&(department, main)) {
            Some(id) => *id,
            None => {
                let mut name = main.to_owned();
                if main_names.contains(&key(&name)) {
                    name = text::limit(&format!("{main} ({department})"), 100);
                }
                if !main_names.insert(key(&name)) {
                    return Err(exceptions::runtime(format!(
                        "VISVAM main category \"{name}\" already exists in tenant {tenant_id}."
                    )));
                }
                let code = sort_code(&name, "CAT", &mut main_codes);
                let id = loading::insert_id(
                    "main_categories",
                    values! {
                        tenant_id: tenant_id,
                        department_id: department_id,
                        name: name,
                        sort_code: code,
                        is_active: true,
                        is_system: false,
                        created_at: now,
                        updated_at: now,
                    },
                )
                .await?;
                filed.mains.insert((department, main), id);
                id
            }
        };

        if let Entry::Vacant(slot) = filed.subs.entry((department, main, sub)) {
            if !sub_names.entry((department, main)).or_default().insert(key(sub)) {
                return Err(exceptions::runtime(format!(
                    "VISVAM sub category \"{sub}\" appears twice under \"{main}\"."
                )));
            }
            let id = loading::insert_id(
                "sub_categories",
                values! {
                    tenant_id: tenant_id,
                    main_category_id: main_id,
                    department_id: department_id,
                    name: text::limit(sub, 100),
                    sort_code: sort_code(sub, "SUB", &mut sub_codes),
                    is_active: true,
                    created_at: now,
                    updated_at: now,
                },
            )
            .await?;
            slot.insert(id);
        }
    }

    Ok(filed)
}

async fn codes_in_use(table: &str, tenant_id: u64) -> laravel::Result<HashSet<String>> {
    let codes: Vec<String> = shared::table(table)
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("sort_code").is_not_null())
        .pluck("sort_code")
        .await?;

    Ok(codes.iter().map(|code| code.to_uppercase()).collect())
}

/// Kept in memory, so that 1,300 categories need no query each.
fn sort_code(name: &str, default: &str, used: &mut HashSet<String>) -> String {
    let code = loading::sort_code_candidates(name, default)
        .find(|code| !used.contains(code))
        .expect("the candidates never end");
    used.insert(code.clone());

    code
}
