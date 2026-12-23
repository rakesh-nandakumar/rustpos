//! `App\Services\CategorySkuService`: the next SKU in a category, such as `GNJ-CFFC-001`.
//!
//! It's the main category's code, the sub category's code, and a number. A product straight under a
//! main category gets `GEN` for its sub category.

use laravel::db::col;

use crate::models::catalog::{MainCategory, SubCategory};
use crate::support::{exceptions, lazy, php, shared};
use crate::tenancy::context;

/// The next SKU. It locks the category's row, so call it in the transaction that saves the product.
pub async fn next(sub: Option<&SubCategory>, main: Option<&MainCategory>) -> laravel::Result<String> {
    let prefix = prefix(sub, main).await?;
    let category = match (sub, main) {
        (Some(sub), _) => Some(("sub_categories", sub.id)),
        (None, Some(main)) => Some(("main_categories", main.id)),
        (None, None) => None,
    };

    shared::transaction(async |_| {
        if let Some((table, id)) = category {
            shared::table(table)
                .filter(col("id").eq(id))
                .lock_for_update()
                .value::<u64>("id")
                .await?;
        }

        next_with_prefix(&prefix).await
    })
    .await
}

/// The SKU that [`next`] would give now, for a form to show. Another product may take it first, so
/// never save it.
pub async fn preview(sub: Option<&SubCategory>, main: Option<&MainCategory>) -> laravel::Result<String> {
    next_with_prefix(&prefix(sub, main).await?).await
}

/// One more than the highest number after this prefix in the tenant.
///
/// It goes by the SKU, not by the product's category: a product keeps its SKU when it moves to
/// another category, and that SKU must not be issued again.
async fn next_with_prefix(prefix: &str) -> laravel::Result<String> {
    let Some(tenant_id) = context::current().tenant_id() else {
        return Err(exceptions::runtime(
            "Cannot generate a product SKU without an active tenant context.",
        ));
    };

    let skus: Vec<String> = shared::table("products")
        .filter(col("tenant_id").eq(tenant_id))
        .filter(col("sku").like(format!("{prefix}-%")))
        .pluck("sku")
        .await?;
    let highest = skus.iter().filter_map(|sku| number_of(sku)).max().unwrap_or(0);

    Ok(format!("{prefix}-{:03}", highest.saturating_add(1)))
}

/// The digits after the last dash.
fn number_of(sku: &str) -> Option<i64> {
    let (_, digits) = sku.rsplit_once('-')?;
    let is_number = !digits.is_empty() && digits.bytes().all(|byte| byte.is_ascii_digit());

    is_number.then(|| digits.parse().unwrap_or(i64::MAX))
}

async fn prefix(sub: Option<&SubCategory>, main: Option<&MainCategory>) -> laravel::Result<String> {
    let Some(sub) = sub else {
        return Ok(format!("{}-GEN", main_code(main)));
    };
    let main = lazy::one_with_trashed(sub.main_category.try_loaded(), sub.main_category_id).await?;
    let main = php::trim(
        main.as_ref()
            .and_then(|main| main.sort_code.as_deref())
            .unwrap_or_default(),
    )
    .to_uppercase();

    let sort_code: String = sub
        .sort_code
        .chars()
        .filter(|c| !matches!(c, '\t'..='\r' | ' '))
        .collect();
    let mut code = php::trim(&sort_code).to_uppercase();
    if code.is_empty() {
        code = letters(&sub.name).unwrap_or_else(|| "PROD".to_owned());
    }

    Ok(if main.is_empty() {
        code
    } else {
        format!("{main}-{code}")
    })
}

fn main_code(main: Option<&MainCategory>) -> String {
    let code = php::trim(main.and_then(|main| main.sort_code.as_deref()).unwrap_or_default()).to_uppercase();
    if !code.is_empty() {
        return code;
    }

    main.and_then(|main| letters(&main.name))
        .unwrap_or_else(|| "PROD".to_owned())
}

/// The first five letters of a name, in capitals.
fn letters(name: &str) -> Option<String> {
    let letters: String = name
        .to_uppercase()
        .chars()
        .filter(char::is_ascii_alphabetic)
        .take(5)
        .collect();

    (!letters.is_empty()).then_some(letters)
}
