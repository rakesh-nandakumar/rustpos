//! `App\Services\UnitConversionService`: turns a quantity as entered ("1 BOX") into the product's
//! base unit, which stock movements count in.

use crate::models::catalog::{Product, ProductUnit};
use crate::support::php;
use crate::tenancy::Scoped;

/// A unit that isn't set up for the product counts as its base unit.
pub async fn to_base_unit(product: &Product, unit_id: u64, quantity: f64) -> laravel::Result<f64> {
    if Some(unit_id) == product.base_unit_id {
        return Ok(quantity);
    }

    let factor = ProductUnit::scoped()
        .await?
        .filter(ProductUnit::product_id.eq(product.id))
        .filter(ProductUnit::unit_id.eq(unit_id))
        .value(ProductUnit::conversion_factor)
        .await?
        .map_or(1.0, php::float);

    Ok(quantity * factor)
}

pub async fn default_sale_unit(product: &Product) -> laravel::Result<Option<ProductUnit>> {
    ProductUnit::scoped()
        .await?
        .filter(ProductUnit::product_id.eq(product.id))
        .filter(ProductUnit::is_default_sale_unit.eq(true))
        .first()
        .await
}
