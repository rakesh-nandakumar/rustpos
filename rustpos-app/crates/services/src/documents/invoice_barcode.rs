//! Port of `App\Support\Invoice\InvoiceBarcode`: the Code 128 barcode of an invoice's digits.

use super::invoice_code;
use crate::support::php;

/// Millimetres per module.
pub const MODULE_MM: f64 = 0.375;
pub const HEIGHT_MM: i64 = 8;
/// White modules either side.
pub const QUIET: i64 = 10;

const START_B: i64 = 104;
const START_C: i64 = 105;
const CODE_B: i64 = 100;
const STOP: i64 = 106;

/// Bar and space widths of each Code 128 value, 0–106.
pub const PATTERNS: [&str; 107] = [
    "212222", "222122", "222221", "121223", "121322", "131222", "122213", "122312", "132212", "221213", "221312",
    "231212", "112232", "122132", "122231", "113222", "123122", "123221", "223211", "221132", "221231", "213212",
    "223112", "312131", "311222", "321122", "321221", "312212", "322112", "322211", "212123", "212321", "232121",
    "111323", "131123", "131321", "112313", "132113", "132311", "211313", "231113", "231311", "112133", "112331",
    "132131", "113123", "113321", "133121", "313121", "211331", "231131", "213113", "213311", "213131", "311123",
    "311321", "331121", "312113", "312311", "332111", "314111", "221411", "431111", "111224", "111422", "121124",
    "121421", "141122", "141221", "112214", "112412", "122114", "122411", "142112", "142211", "241211", "221114",
    "413111", "241112", "134111", "111242", "121142", "121241", "114212", "124112", "124211", "411212", "421112",
    "421211", "212141", "214121", "412121", "111143", "111341", "131141", "114113", "114311", "411113", "411311",
    "113141", "114131", "311141", "411131", "211412", "211214", "211232", "2331112",
];

/// The barcode of an invoice or bill number, or `''` when it has none.
pub fn svg(number: Option<&str>) -> String {
    let code = invoice_code::barcode(number);

    if code.is_empty() { code } else { draw(&code) }
}

/// Code 128 values for `code`: start, data, check, stop.
pub fn values(code: &str) -> Vec<i64> {
    let bytes = code.as_bytes();
    let mut values = Vec::new();
    if bytes.len() >= 2 && bytes.iter().all(u8::is_ascii_digit) {
        values.push(START_C);
        let even = bytes.len() - bytes.len() % 2;
        values.extend(
            bytes[..even]
                .chunks(2)
                .map(|pair| i64::from((pair[0] - b'0') * 10 + (pair[1] - b'0'))),
        );
        if even < bytes.len() {
            values.push(CODE_B);
            values.push(i64::from(bytes[even]) - 32);
        }
    } else {
        values.push(START_B);
        values.extend(bytes.iter().map(|&byte| {
            if (32..=126).contains(&byte) {
                i64::from(byte) - 32
            } else {
                0
            }
        }));
    }

    let sum: i64 = values[0]
        + values
            .iter()
            .zip(0..)
            .skip(1)
            .map(|(value, place)| place * value)
            .sum::<i64>();
    values.push(sum % 103);
    values.push(STOP);

    values
}

fn draw(code: &str) -> String {
    let mut x = QUIET;
    let mut rects = String::new();
    for value in values(code) {
        for (index, width) in PATTERNS[usize::try_from(value).unwrap_or_default()].bytes().enumerate() {
            let width = i64::from(width - b'0');
            if index % 2 == 0 {
                rects.push_str(&format!("<rect x=\"{x}\" y=\"0\" width=\"{width}\" height=\"1\"/>"));
            }
            x += width;
        }
    }
    let modules = x + QUIET;
    let mm = mm(modules as f64 * MODULE_MM);
    let label = code
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;");

    format!(
        "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {modules} 1\" preserveAspectRatio=\"none\" \
         shape-rendering=\"crispEdges\" fill=\"#000\" role=\"img\" aria-label=\"{label}\" \
         style=\"display:inline-block;vertical-align:top;background:#fff;width:{mm}mm;max-width:100%;height:{HEIGHT_MM}mm;\">\
         {rects}</svg>"
    )
}

fn mm(value: f64) -> String {
    php::number_format_with(value, 3, ".", "")
        .trim_end_matches('0')
        .trim_end_matches('.')
        .to_owned()
}
