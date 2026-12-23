//! `App\Services\ProductBarcodes`: who owns a product barcode, and how one changes hands.
//!
//! The unique index on `products` (`tenant_id`, `barcode`) counts deleted rows too. So:
//!
//! - A deleted product never keeps a barcode that a live product wants. The live one takes it, and
//!   the deleted one gets its SKU as its barcode if it's ever restored.
//! - A barcode that is really taken is refused with the name of the product that holds it, even if
//!   the Products list doesn't show that product.
//! - A scan is trimmed, and a blank is "no barcode", never an empty string.

use laravel::db::values;
use serde_json::json;

use super::audit_log;
use crate::models::catalog::{MainCategory, Product};
use crate::support::{php, text};
use crate::tenancy::{Scoped, context, stamps};

/// Trimmed, or `None` when nothing is left.
pub fn normalize(code: Option<&str>) -> Option<String> {
    code.map(php::trim).filter(|code| !code.is_empty()).map(str::to_owned)
}

/// The live product that carries this barcode in the tenant. Deleted products aren't holders: see
/// [`release_from_deleted`].
pub async fn holder(
    code: &str,
    except_product_id: Option<u64>,
    tenant_id: Option<u64>,
) -> laravel::Result<Option<Product>> {
    let Some(tenant_id) = tenant_id.or_else(|| context::current().tenant_id()) else {
        return Ok(None);
    };

    // The tenant is named here too, because the tenant scope lets the landlord see every tenant.
    let mut query = Product::scoped()
        .await?
        .filter(Product::tenant_id.eq(tenant_id))
        .filter(text::eq("products.barcode", code)?);
    if let Some(except) = except_product_id {
        query = query.filter(Product::id.ne(except));
    }

    query.first().await
}

/// Takes the barcode away from every deleted product that still holds it, and records each on the
/// audit trail. Returns how many let go.
pub async fn release_from_deleted(
    code: &str,
    except_product_id: Option<u64>,
    tenant_id: Option<u64>,
) -> laravel::Result<i64> {
    // Never across tenants: without a tenant, nothing is released.
    let Some(tenant_id) = tenant_id.or_else(|| context::current().tenant_id()) else {
        return Ok(0);
    };

    let mut query = Product::only_trashed()
        .await?
        .filter(Product::tenant_id.eq(tenant_id))
        .filter(text::eq("products.barcode", code)?);
    if let Some(except) = except_product_id {
        query = query.filter(Product::id.ne(except));
    }
    let deleted = query.get().await?;

    for product in &deleted {
        // A bulk update, so that no hook runs and nobody is stamped as the editor.
        Product::only_trashed()
            .await?
            .filter(Product::id.eq(product.id))
            .update_values(stamps::touch(values! { barcode: None::<String> }))
            .await?;

        let Product { name, sku, .. } = product;
        audit_log::record_with(
            "product.barcode_released",
            product,
            json!({ "name": name, "code": sku, "barcode": code }),
            None,
            Some(&format!(
                "Barcode {code} was released from deleted product \"{name}\" ({sku}) so a live product could use it."
            )),
        )
        .await?;
    }

    Ok(i64::try_from(deleted.len()).unwrap_or(i64::MAX))
}

/// The barcode of a product that was given none: its own SKU, unless a live product already
/// carries that code.
pub async fn auto_for(sku: Option<&str>, tenant_id: Option<u64>) -> laravel::Result<Option<String>> {
    let Some(sku) = normalize(sku) else {
        return Ok(None);
    };

    Ok(match holder(&sku, None, tenant_id).await? {
        Some(_) => None,
        None => Some(sku),
    })
}

/// The sentence that a form shows when a barcode is taken: who holds it, and why the Products list
/// may not show that product.
pub async fn conflict_message(holder: &Product, code: &str) -> laravel::Result<String> {
    let packaging = MainCategory::packaging().await?;
    let is_packaging = packaging.is_some_and(|packaging| holder.main_category_id == Some(packaging.id));
    let message = format!("Barcode {code} is already on \"{}\" (SKU {})", holder.name, holder.sku);

    Ok(if is_packaging {
        format!(
            "{message}, a Packaging & Add-ons item - those have their own screen, so it does not show under Products. Use a different barcode."
        )
    } else if !holder.is_active {
        format!(
            "{message}, which is switched off (inactive) but still in the catalog. Use a different barcode, or change that product's barcode first."
        )
    } else {
        format!("{message}. Use a different barcode, or change that product's barcode first.")
    })
}
