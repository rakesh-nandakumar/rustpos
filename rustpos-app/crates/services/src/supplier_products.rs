//! `App\Services\SupplierProducts`: which products are bought from which supplier, many at a time.
//!
//! A product has at most one supplier. Its supplier prices go with it to a new one, and go when it's
//! left with none, as when one product is saved, but without loading every product.

use laravel::db::{Builder, values};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use crate::audit_log;
use crate::models::catalog::{Product, ProductSupplier};
use crate::models::purchasing::Supplier;
use crate::support::shared;
use crate::tenancy::{Scoped, scope, stamps};

const CHUNK: usize = 1000;

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct Assigned {
    pub added: i64,
    pub moved: i64,
    pub skipped: i64,
}

/// Products that aren't deleted, in the most specific category given, or none without one.
pub async fn in_category(
    department_id: Option<u64>,
    main_category_id: Option<u64>,
    sub_category_id: Option<u64>,
) -> laravel::Result<Builder<Product>> {
    let given = |id: Option<u64>| id.filter(|id| *id != 0);
    let category = if let Some(id) = given(sub_category_id) {
        Product::sub_category_id.eq(id)
    } else if let Some(id) = given(main_category_id) {
        Product::main_category_id.eq(id)
    } else if let Some(id) = given(department_id) {
        Product::department_id.eq(id)
    } else {
        scope::never()
    };

    Ok(Product::scoped().await?.filter(category))
}

/// Makes these products the supplier's. Products of another supplier stay where they are, unless
/// `move_others`.
pub async fn assign(supplier: &Supplier, product_ids: &[u64], move_others: bool) -> laravel::Result<Assigned> {
    let ids = distinct(product_ids);
    if ids.is_empty() {
        return Ok(Assigned::default());
    }

    let counts = shared::transaction(async |_| {
        let mut counts = Assigned::default();
        for chunk in ids.chunks(CHUNK) {
            let current: Vec<(u64, Option<u64>)> = Product::scoped()
                .await?
                .filter(Product::tenant_id.eq(supplier.tenant_id))
                .filter(Product::id.is_in(chunk.iter().copied()))
                .get()
                .await?
                .into_iter()
                .map(|product| (product.id, product.supplier_id))
                .collect();
            let free: Vec<u64> = current
                .iter()
                .filter(|(_, supplier_id)| supplier_id.is_none())
                .map(|(id, _)| *id)
                .collect();
            let others: Vec<u64> = current
                .iter()
                .filter(|(_, supplier_id)| supplier_id.is_some_and(|id| id != supplier.id))
                .map(|(id, _)| *id)
                .collect();
            let (free_count, others_count) = (count(&free), count(&others));

            let mut taking = free;
            if move_others {
                taking.extend(others);
            }
            if !taking.is_empty() {
                Product::scoped()
                    .await?
                    .filter(Product::id.is_in(taking.clone()))
                    .update_values(stamps::touch(values! { supplier_id: supplier.id }))
                    .await?;
                ProductSupplier::unscoped()
                    .filter(ProductSupplier::product_id.is_in(taking))
                    .update_values(stamps::touch(values! { supplier_id: supplier.id }))
                    .await?;
            }

            counts.added += free_count;
            if move_others {
                counts.moved += others_count;
            } else {
                counts.skipped += others_count;
            }
        }

        Ok(counts)
    })
    .await?;

    if counts.added + counts.moved > 0 {
        audit("supplier.products_added", supplier, &ids, json!(counts)).await?;
    }

    Ok(counts)
}

/// Takes these products off the supplier: they stay, without a supplier and supplier prices.
/// Returns how many were the supplier's.
pub async fn remove(supplier: &Supplier, product_ids: &[u64]) -> laravel::Result<i64> {
    let ids = distinct(product_ids);
    let removed = shared::transaction(async |_| {
        let mut removed = 0;
        for chunk in ids.chunks(CHUNK) {
            let mine: Vec<u64> = Product::with_trashed()
                .await?
                .filter(Product::tenant_id.eq(supplier.tenant_id))
                .filter(Product::id.is_in(chunk.iter().copied()))
                .filter(Product::supplier_id.eq(supplier.id))
                .pluck(Product::id)
                .await?;
            if mine.is_empty() {
                continue;
            }
            removed += count(&mine);

            Product::with_trashed()
                .await?
                .filter(Product::id.is_in(mine.clone()))
                .update_values(stamps::touch(values! { supplier_id: None::<u64> }))
                .await?;
            ProductSupplier::unscoped()
                .filter(ProductSupplier::product_id.is_in(mine))
                .delete()
                .await?;
        }

        Ok(removed)
    })
    .await?;

    if removed > 0 {
        audit(
            "supplier.products_removed",
            supplier,
            &ids,
            json!({ "removed": removed }),
        )
        .await?;
    }

    Ok(removed)
}

async fn audit(action: &str, supplier: &Supplier, product_ids: &[u64], counts: Value) -> laravel::Result<()> {
    let first = product_ids.iter().copied().take(50);
    let skus = Product::with_trashed()
        .await?
        .filter(Product::id.is_in(first))
        .order_by(Product::sku)
        .pluck(Product::sku)
        .await?;

    let mut context = Map::from_iter([("name".to_owned(), json!(supplier.name))]);
    if let Value::Object(counts) = counts {
        context.extend(counts);
    }
    context.insert("products".to_owned(), json!(skus));
    audit_log::record(action, supplier, Value::Object(context)).await?;

    Ok(())
}

/// The ids without zeros and repeats, in the order given.
fn distinct(ids: &[u64]) -> Vec<u64> {
    let mut seen = std::collections::HashSet::new();

    ids.iter().copied().filter(|id| *id != 0 && seen.insert(*id)).collect()
}

fn count(ids: &[u64]) -> i64 {
    i64::try_from(ids.len()).unwrap_or(i64::MAX)
}
