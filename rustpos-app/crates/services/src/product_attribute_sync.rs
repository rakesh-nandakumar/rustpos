//! `App\Support\ProductAttributeSync`: replaces a product's custom attributes.

use laravel::db::values;
use serde::{Deserialize, Serialize};

use crate::models::catalog::{Product, ProductAttribute};
use crate::support::{clock, php, shared};
use crate::tenancy::Scoped;

/// An attribute row of the product form.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct SubmittedAttribute {
    pub key: Option<String>,
    pub value: Option<String>,
}

/// Deletes the product's attributes and inserts these, since the form always sends the full list.
/// Rows without a name are left out.
pub async fn apply(product: &Product, attributes: &[SubmittedAttribute]) -> laravel::Result<()> {
    ProductAttribute::unscoped()
        .filter(ProductAttribute::product_id.eq(product.id))
        .delete()
        .await?;

    let now = clock::now();
    let rows: Vec<_> = attributes
        .iter()
        .filter_map(|attribute| {
            let key = php::trim(attribute.key.as_deref().unwrap_or_default());

            (!key.is_empty()).then_some((key, &attribute.value))
        })
        .zip(0_u32..)
        .map(|((key, value), sort_order)| {
            values! {
                product_id: product.id,
                key: key.to_owned(),
                value: value.clone(),
                sort_order: sort_order,
                created_at: now,
                updated_at: now,
            }
        })
        .collect();
    if !rows.is_empty() {
        // One insert without model events, as in PHP.
        shared::table("product_attributes").insert(rows).await?;
    }

    Ok(())
}
