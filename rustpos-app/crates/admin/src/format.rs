//! Texts that Filament makes from values: money, numbers, dates, limits and labels.

use data::support::exceptions::not_ported;

/// `Number::currency($value, $currency)`: PHP's `NumberFormatter` in the application's locale.
pub fn money(_value: f64, _currency: &str) -> laravel::Result<String> {
    not_ported("Number::currency")
}

/// A PHP date format of `date-time` or `date` text: `date("M j, Y", "2026-06-15 10:00:00")`.
pub fn date(_format: &str, _value: &str) -> laravel::Result<String> {
    not_ported("Carbon::translatedFormat")
}

/// Filament's label of a name: `customer.name` is "Name", `main_category_id` is "Main category".
pub fn label(_name: &str) -> String {
    String::new()
}
