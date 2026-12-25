//! `BarcodeController::renderWithLabels()`: the PNG that a product's barcode downloads as, with its
//! name, price and code, drawn as PHP's GD draws it.

use std::io::Cursor;

use image::{ImageFormat, Rgb, RgbImage};

use super::{gd_font, png};
use crate::support::{exceptions, php};

const PADDING: i64 = 20;
const TEXT_HEIGHT: i64 = 30;
const BLACK: Rgb<u8> = Rgb([0, 0, 0]);

/// `imagestring()` with font 5: a glyph for each byte, clipped at the edges.
fn write(canvas: &mut RgbImage, x: i64, y: i64, text: &str) {
    let mut left = x;
    for byte in text.bytes() {
        for (row, bits) in (0..).zip(gd_font::GLYPHS[usize::from(byte)]) {
            for column in 0..gd_font::WIDTH {
                if bits & (1 << (gd_font::WIDTH - 1 - column)) != 0 {
                    put(canvas, left + i64::from(column), y + row);
                }
            }
        }
        left += i64::from(gd_font::WIDTH);
    }
}

fn put(canvas: &mut RgbImage, x: i64, y: i64) {
    if let (Ok(x), Ok(y)) = (u32::try_from(x), u32::try_from(y))
        && x < canvas.width()
        && y < canvas.height()
    {
        canvas.put_pixel(x, y, BLACK);
    }
}

/// Where a centred text starts, never left of the edge. PHP cuts the half pixel off.
fn centred(canvas_width: i64, text: &str) -> i64 {
    let width = i64::from(gd_font::WIDTH) * text.len() as i64;

    ((canvas_width - width) / 2).max(0)
}

/// Bold text: the same words three times, a pixel apart.
fn write_bold(canvas: &mut RgbImage, x: i64, y: i64, text: &str) {
    write(canvas, x + 1, y, text);
    write(canvas, x, y + 1, text);
    write(canvas, x, y, text);
}

pub fn labelled(name: &str, value: &str, price: Option<f64>) -> laravel::Result<Vec<u8>> {
    super::assert_encodable(value)?;
    let bars = image::load_from_memory(&png::draw(&super::symbols::code128(value), 2, 80))
        .map_err(|error| exceptions::runtime(error.to_string()))?
        .to_rgba8();
    let (bars_width, bars_height) = (i64::from(bars.width()), i64::from(bars.height()));

    let price = price.map(|price| format!("Rs. {}", php::number_format(price, 2)));
    let price_height = if price.is_some() { 25 } else { 0 };
    let height = PADDING + TEXT_HEIGHT + bars_height + TEXT_HEIGHT + price_height + PADDING;
    let width = (bars_width + 40).max(300);

    let mut canvas = RgbImage::from_pixel(width as u32, height as u32, Rgb([255, 255, 255]));
    write_bold(&mut canvas, centred(width, name), PADDING, name);
    let bars_x = (width - bars_width) / 2;
    for (x, y, pixel) in bars.enumerate_pixels() {
        if pixel.0[3] != 0 {
            put(&mut canvas, bars_x + i64::from(x), PADDING + TEXT_HEIGHT + i64::from(y));
        }
    }
    if let Some(price) = &price {
        let y = PADDING + TEXT_HEIGHT + bars_height + 10;
        write_bold(&mut canvas, centred(width, price), y, price);
    }
    let code_y = PADDING + TEXT_HEIGHT + bars_height + price_height + 10;
    write(&mut canvas, centred(width, value), code_y, value);

    let mut bytes = Cursor::new(Vec::new());
    canvas
        .write_to(&mut bytes, ImageFormat::Png)
        .map_err(|error| exceptions::runtime(error.to_string()))?;

    Ok(bytes.into_inner())
}
