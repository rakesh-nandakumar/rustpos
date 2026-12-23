//! `App\Support\ProductPrintLabel`: a product as the label print sheet draws a label.

use crate::models::catalog::Product;
use crate::support::php;

/// The sheet draws printed labels, which name a serial and a lot. A product's own barcode names
/// neither, so this has none.
#[derive(Clone, Debug)]
pub struct ProductPrintLabel {
    pub id: u64,
    /// The barcode, or the SKU of a product without one: what the till matches a scan with.
    pub code: String,
    pub product: Product,
}

impl ProductPrintLabel {
    pub fn new(product: Product) -> Self {
        Self {
            id: product.id,
            code: code_of(product.barcode.as_deref(), &product.sku).to_owned(),
            product,
        }
    }

    /// The caption printed above the barcode.
    pub fn display_name(&self) -> &str {
        &self.product.name
    }

    /// Whether there is anything to draw.
    pub fn is_printable(product: &Product) -> bool {
        !php::blank(Some(code_of(product.barcode.as_deref(), &product.sku)))
    }
}

/// What the till matches a scan with: `$product->barcode ?: $product->sku`.
pub fn code_of<'a>(barcode: Option<&'a str>, sku: &'a str) -> &'a str {
    barcode.filter(|barcode| !php::empty(Some(barcode))).unwrap_or(sku)
}
