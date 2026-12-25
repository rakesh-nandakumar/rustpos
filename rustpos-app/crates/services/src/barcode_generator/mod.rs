//! `App\Support\BarcodeGenerator`: a product's barcode as a picture.
//!
//! Barcodes are Code 128, because it takes the letters of a SKU such as `JWL-GEN-001`; EAN and UPC
//! only take digits. The bars are those of picqer/php-barcode-generator, which PHP draws with.

mod gd_font;
mod labelled;
mod png;
mod symbols;

pub use labelled::labelled;

use crate::support::{exceptions, php};
use symbols::Bar;

pub const TYPE: &str = "C128";

/// PHP's `PHP_EOL`.
const EOL: &str = if cfg!(windows) { "\r\n" } else { "\n" };
const PIXELS_PER_MM: f64 = 96.0 / 25.4;

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Rendered {
    pub content_type: &'static str,
    pub bytes: Vec<u8>,
}

/// For downloads and printing: black bars on a transparent background. PHP uses 6 pixels per module
/// and a height of 40.
pub fn png(value: &str, width_factor: i64, height: i64) -> laravel::Result<Vec<u8>> {
    assert_encodable(value)?;

    Ok(png::draw(&symbols::code128(value), width_factor, height))
}

/// For previews. PHP uses 6 units per module and a height of 30.
pub fn svg(value: &str, width_factor: i64, height: i64) -> laravel::Result<String> {
    assert_encodable(value)?;

    Ok(draw_svg(value, width_factor, height))
}

/// For a thermal receipt. PHP uses 6 units per module and a height of 80.
pub fn svg_for_receipt(value: &str, width_factor: i64, height: i64) -> laravel::Result<String> {
    svg(value, width_factor, height)
}

/// For a label printer: every bar is a whole number of dots wide, because a printhead can't print
/// part of a dot. Sizes are in mm.
///
/// The bars take the most dots that fit in `max_width`. Only a code too long for one dot per module
/// is squeezed. The picture is always `max_width` wide with the bars in its centre, so that they land
/// on the printer's dots. A maker's 13-digit barcode is drawn as the EAN-13 it is, which is shorter.
pub fn svg_for_printer(value: &str, max_width: f64, height: f64, dots_per_mm: i64) -> laravel::Result<String> {
    assert_encodable(value)?;

    let bars = if is_ean13(value) {
        symbols::ean13(value)
    } else {
        symbols::code128(value)
    };
    let modules = width_of(&bars);
    let max_dots = (max_width * dots_per_mm as f64).floor() as i64;
    let bar_dots = match max_dots / modules {
        0 => max_dots as f64 / modules as f64,
        dots => dots as f64,
    };
    let left = (max_dots - php::round(modules as f64 * bar_dots, 0) as i64) / 2;

    // A browser rounds an SVG's box to whole pixels and scales the drawing with it. So the box is
    // whole pixels already, and the bars are placed in it in dots.
    let box_width = (max_width * PIXELS_PER_MM).ceil();
    let box_height = php::round(height * PIXELS_PER_MM, 0);

    let mut path = String::new();
    let mut x = left as f64;
    for bar in &bars {
        let width = php::round(bar.width as f64 * bar_dots, 3);
        if bar.is_black {
            let (x, width) = (php::float_to_string(x), php::float_to_string(width));
            path.push_str(&format!("M{x} 0h{width}v1h-{width}z"));
        }
        x = php::round(x + width, 3);
    }
    let view_width = box_width / PIXELS_PER_MM * dots_per_mm as f64;

    Ok(format!(
        "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{box_width}\" height=\"{box_height}\" \
         viewBox=\"0 0 {view_width:.5} 1\" preserveAspectRatio=\"none\" shape-rendering=\"crispEdges\">\
         <path fill=\"#000\" d=\"{path}\"/></svg>"
    ))
}

/// `svg`, or a PNG for any other format.
pub fn render(value: &str, format: &str, width_factor: Option<i64>, height: Option<i64>) -> laravel::Result<Rendered> {
    let width_factor = width_factor.unwrap_or(2);

    Ok(if format == "svg" {
        Rendered {
            content_type: "image/svg+xml",
            bytes: svg(value, width_factor, height.unwrap_or(30))?.into_bytes(),
        }
    } else {
        Rendered {
            content_type: "image/png",
            bytes: png(value, width_factor, height.unwrap_or(40))?,
        }
    })
}

fn assert_encodable(value: &str) -> laravel::Result<()> {
    if php::blank(Some(value)) {
        return Err(exceptions::runtime("Cannot render a barcode for an empty value."));
    }

    Ok(())
}

/// 13 digits with the right check digit. One that starts with 0 is a UPC-A, which many scanners send
/// without that 0, so it stays Code 128 and scans as the code on file.
fn is_ean13(value: &str) -> bool {
    let digits = value.as_bytes();
    let has_shape = digits.len() == 13 && digits[0] != b'0' && digits.iter().all(u8::is_ascii_digit);

    has_shape && symbols::ean13_check_digit(value) == digits[12] - b'0'
}

fn width_of(bars: &[Bar]) -> i64 {
    bars.iter().map(|bar| bar.width).sum()
}

fn draw_svg(value: &str, width_factor: i64, height: i64) -> String {
    let bars = symbols::code128(value);
    let width = width_of(&bars) * width_factor;
    let value = value
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;");

    let mut svg = format!(
        "<?xml version=\"1.0\" standalone=\"no\" ?>{EOL}\
         <!DOCTYPE svg PUBLIC \"-//W3C//DTD SVG 1.1//EN\" \"http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd\">{EOL}\
         <svg width=\"{width}\" height=\"{height}\" viewBox=\"0 0 {width} {height}\" version=\"1.1\" \
         xmlns=\"http://www.w3.org/2000/svg\">{EOL}\
         \t<desc>{value}</desc>{EOL}\
         \t<g id=\"bars\" fill=\"rgb(0,0,0)\" stroke=\"none\">{EOL}"
    );
    let mut x = 0;
    for bar in &bars {
        let width = bar.width * width_factor;
        if bar.is_black && width > 0 {
            svg.push_str(&format!(
                "\t\t<rect x=\"{x}\" y=\"0\" width=\"{width}\" height=\"{height}\" />{EOL}"
            ));
        }
        x += width;
    }
    svg.push_str(&format!("\t</g>{EOL}</svg>{EOL}"));

    svg
}
