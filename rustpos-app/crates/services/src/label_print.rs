//! `BarcodeLabelPrintController`'s label stock and limits, which the print dialogs ask for too.

use crate::support::php;

/// One kind of label stock, in millimetres. On a roll the content is turned by 90 degrees, so the
/// barcode's width must fit in the label's short side.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct LabelSize {
    pub key: &'static str,
    pub width: f64,
    pub height: f64,
    pub label: &'static str,
    pub barcode_width: f64,
    pub barcode_height: f64,
    /// The page, when more than one label is on it.
    pub page: Option<(f64, f64)>,
    /// The printhead's resolution: bars are whole dots wide where it's set.
    pub dots_per_mm: Option<i64>,
}

const fn roll(key: &'static str, (width, height): (f64, f64), label: &'static str, barcode: (f64, f64)) -> LabelSize {
    LabelSize {
        key,
        width,
        height,
        label,
        barcode_width: barcode.0,
        barcode_height: barcode.1,
        page: None,
        dots_per_mm: None,
    }
}

pub const SIZES: [LabelSize; 7] = [
    roll("38x25", (38.0, 25.0), "38 × 25 mm roll", (24.0, 6.0)),
    roll("50x25", (50.0, 25.0), "50 × 25 mm roll", (35.0, 9.0)),
    roll(
        "50x25_windows10",
        (50.0, 25.0),
        "50 × 25 mm roll and windows 10",
        (35.0, 9.0),
    ),
    roll("60x40", (60.0, 40.0), "60 × 40 mm roll", (55.0, 20.0)),
    roll("100x50", (100.0, 50.0), "100 × 50 mm roll", (50.0, 20.0)),
    LabelSize {
        page: Some((114.0, 20.0)),
        dots_per_mm: Some(8),
        ..roll("zebra_gt800_3up", (30.0, 20.0), "Zebra GT800 (3 per row)", (28.0, 4.0))
    },
    roll("a4", (70.0, 37.0), "A4 sheet (3 × 8)", (60.0, 12.0)),
];

pub const DEFAULT_SIZE: &str = "38x25";
/// More copies than one operator's batch are a jammed printer.
pub const MAX_COPIES: i64 = 200;
/// Longer lists of ids would time out.
pub const MAX_LABELS: usize = 500;

pub fn size(key: &str) -> Option<&'static LabelSize> {
    SIZES.iter().find(|size| size.key == key)
}

/// `clampCopies($copies)`: what isn't a number is one copy.
pub fn clamp_copies(copies: i64) -> i64 {
    copies.clamp(1, MAX_COPIES)
}

/// `pixelDimensionsFor($size)`: a module's width and the height of a barcode's picture, which grow
/// with the label.
pub fn pixel_dimensions_for(key: &str) -> (i64, i64) {
    let size = size(key).unwrap_or(&SIZES[0]);
    let width = php::round(2.0 * size.width / 38.0, 0) as i64;
    let height = php::round(size.height * 8.0, 0) as i64;

    (width.clamp(1, 6), height.clamp(30, 500))
}
