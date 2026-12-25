//! `App\Support\SaleId`: the id that a terminal gives a sale when the cashier completes it, which
//! becomes the invoice's own `uuid`.
//!
//! It's a ULID, and it's what makes sending a sale twice harmless: after a double click, a retry
//! or two tabs, the server recognizes the sale that it already has.

use super::php;

/// The id in upper case, as the server writes its own, or `None` when it isn't a ULID.
pub fn normalise(id: Option<&str>) -> Option<String> {
    let id = php::trim(id?).to_ascii_uppercase();
    let is_crockford = |c: char| c.is_ascii_digit() || (c.is_ascii_uppercase() && !"ILOU".contains(c));

    (id.len() == 26 && id.chars().all(is_crockford)).then_some(id)
}
