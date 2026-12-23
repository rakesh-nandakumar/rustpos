//! Calculated floats for the decimal columns of the stock tables, rounded to each column's scale as
//! the database rounds them. An unrounded value would differ from the one a model holds, and
//! `update!` would then write a row that PHP leaves alone.

use data::support::php;
use laravel::numeric::Decimal;

/// For a `decimal:4` column.
pub fn quantity(value: f64) -> laravel::Result<Decimal> {
    scaled(value, 4)
}

/// For a `decimal:6` column.
pub fn cost(value: f64) -> laravel::Result<Decimal> {
    scaled(value, 6)
}

/// For a `decimal:2` column.
pub fn price(value: f64) -> laravel::Result<Decimal> {
    scaled(value, 2)
}

fn scaled(value: f64, places: i64) -> laravel::Result<Decimal> {
    Ok(php::decimal(value)?.round(places))
}
