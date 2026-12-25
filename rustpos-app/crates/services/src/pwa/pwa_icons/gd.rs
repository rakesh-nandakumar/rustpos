//! The parts of GD that draw an icon, pixel for pixel: `imagecreatefromstring`, `imagecrop` and
//! `imagecopyresampled`. A pixel's alpha is GD's: 0 is opaque and 127 is transparent.

use image::codecs::png::{CompressionType, FilterType, PngEncoder};
use image::{ExtendedColorType, ImageEncoder, ImageFormat};

const TRANSPARENT: u8 = 127;

#[derive(Clone, Copy, Default)]
pub(super) struct Pixel {
    pub red: u8,
    pub green: u8,
    pub blue: u8,
    pub alpha: u8,
}

pub(super) struct Picture {
    pub width: i64,
    pub height: i64,
    pixels: Vec<Pixel>,
}

impl Picture {
    pub fn filled(width: i64, height: i64, pixel: Pixel) -> Self {
        let count = usize::try_from(width * height).unwrap_or_default();

        Self {
            width,
            height,
            pixels: vec![pixel; count],
        }
    }

    /// `None` when the bytes aren't a picture that can be read, such as an SVG.
    pub fn decode(source: &[u8]) -> Option<Self> {
        let format = image::guess_format(source).ok()?;
        let decoded = image::load_from_memory_with_format(source, format).ok()?;
        // GD keeps the colour that a truecolour PNG names as transparent, and draws it.
        let opaque = format == ImageFormat::Png && source.get(25) == Some(&2);
        let decoded = decoded.to_rgba8();
        let (width, height) = decoded.dimensions();
        let pixels = decoded
            .pixels()
            .map(|pixel| {
                let [red, green, blue, alpha] = pixel.0;
                let alpha = if opaque { 0 } else { TRANSPARENT - (alpha >> 1) };

                Pixel {
                    red,
                    green,
                    blue,
                    alpha,
                }
            })
            .collect();

        Some(Self {
            width: width.into(),
            height: height.into(),
            pixels,
        })
    }

    pub fn pixel(&self, x: i64, y: i64) -> Pixel {
        if x < 0 || y < 0 || x >= self.width || y >= self.height {
            return Pixel::default();
        }

        self.pixels[(y * self.width + x) as usize]
    }

    fn set(&mut self, x: i64, y: i64, pixel: Pixel) {
        if x >= 0 && y >= 0 && x < self.width && y < self.height {
            self.pixels[(y * self.width + x) as usize] = pixel;
        }
    }

    /// `imagecrop`: what lies outside the picture stays black.
    pub fn crop(&self, [x, y, width, height]: [i64; 4]) -> Option<Self> {
        if width <= 0 || height <= 0 || width.saturating_mul(height) > 100_000_000 {
            return None;
        }
        let mut cropped = Self::filled(width, height, Pixel::default());
        for row in 0..height {
            for column in 0..width {
                cropped.set(column, row, self.pixel(x.saturating_add(column), y.saturating_add(row)));
            }
        }

        Some(cropped)
    }

    /// `imagecopyresampled`. `from` and `to` are x, y, width and height. With `blend`, a pixel is
    /// laid over what's there, which is opaque; without, it replaces it.
    pub fn resample(&mut self, to: [i64; 4], source: &Self, from: [i64; 4], blend: bool) {
        let [to_x, to_y, to_width, to_height] = to;
        let [from_x, from_y, from_width, from_height] = from;
        for y in 0..to_height {
            let top = (y as f64 * from_height as f64) / to_height as f64;
            let bottom = ((y + 1) as f64 * from_height as f64) / to_height as f64;
            for x in 0..to_width {
                let left = (x as f64 * from_width as f64) / to_width as f64;
                let right = ((x + 1) as f64 * from_width as f64) / to_width as f64;
                let pixel = average(source, (from_x, from_y), (left, right), (top, bottom));
                if blend {
                    let under = self.pixel(to_x + x, to_y + y);
                    self.set(to_x + x, to_y + y, over(pixel, under));
                } else {
                    self.set(to_x + x, to_y + y, pixel);
                }
            }
        }
    }

    /// The picture as a PNG without an alpha channel.
    pub fn png(&self) -> laravel::Result<Vec<u8>> {
        let bytes: Vec<u8> = self
            .pixels
            .iter()
            .flat_map(|pixel| [pixel.red, pixel.green, pixel.blue])
            .collect();
        let mut png = Vec::new();
        PngEncoder::new_with_quality(&mut png, CompressionType::Best, FilterType::Adaptive)
            .write_image(&bytes, self.width as u32, self.height as u32, ExtendedColorType::Rgb8)
            .map_err(|error| crate::support::exceptions::runtime(error.to_string()))?;

        Ok(png)
    }
}

/// The part of a range that the source pixel at `at` covers, and that pixel's start.
fn portion(at: f64, first: f64, last: f64) -> (f64, f64) {
    if at.floor() == first.floor() {
        ((1.0 - (at - at.floor())).min(last - first), at.floor())
    } else if at == last.floor() {
        (last - last.floor(), at)
    } else {
        (1.0, at)
    }
}

/// The average of the source's pixels in a rectangle. A transparent one doesn't give its colour.
fn average(source: &Picture, from: (i64, i64), across: (f64, f64), down: (f64, f64)) -> Pixel {
    let (mut red, mut green, mut blue, mut alpha) = (0.0, 0.0, 0.0, 0.0);
    let (mut pixels, mut weights) = (0.0, 0.0);
    let mut at_y = down.0;
    loop {
        let (height, y) = portion(at_y, down.0, down.1);
        let mut at_x = across.0;
        loop {
            let (width, x) = portion(at_x, across.0, across.1);
            let share = width * height;
            let pixel = source.pixel(x as i64 + from.0, y as i64 + from.1);
            let weight = f64::from(TRANSPARENT - pixel.alpha) * share;
            red += f64::from(pixel.red) * weight;
            green += f64::from(pixel.green) * weight;
            blue += f64::from(pixel.blue) * weight;
            alpha += f64::from(pixel.alpha) * share;
            weights += weight;
            pixels += share;
            at_x = x + 1.0;
            if at_x >= across.1 {
                break;
            }
        }
        at_y = y + 1.0;
        if at_y >= down.1 {
            break;
        }
    }
    // In GD's order, so that the last bit rounds as it does there.
    if pixels != 0.0 {
        red /= pixels;
        green /= pixels;
        blue /= pixels;
        alpha /= pixels;
        if weights != 0.0 {
            let weight = weights / pixels;
            red /= weight;
            green /= weight;
            blue /= weight;
        }
    }

    // Halves go up. A cast to `u8` stops at 255.
    Pixel {
        red: (red + 0.5) as u8,
        green: (green + 0.5) as u8,
        blue: (blue + 0.5) as u8,
        alpha: (alpha + 0.5).min(f64::from(TRANSPARENT)) as u8,
    }
}

/// `gdAlphaBlend` over an opaque pixel.
fn over(pixel: Pixel, under: Pixel) -> Pixel {
    let alpha = u32::from(pixel.alpha);
    let mix = |top: u8, bottom: u8| ((u32::from(top) * (127 - alpha) + u32::from(bottom) * alpha) / 127) as u8;

    Pixel {
        red: mix(pixel.red, under.red),
        green: mix(pixel.green, under.green),
        blue: mix(pixel.blue, under.blue),
        alpha: 0,
    }
}

#[cfg(test)]
mod tests {
    use serde_json::Value;

    use super::Picture;
    use crate::pwa::pwa_icons::draw;

    /// The cases that PHP drew, by `migration/tools/pwa/gd-cases.php`.
    #[test]
    fn draws_what_gd_draws() -> laravel::Result<()> {
        let folder = concat!(env!("CARGO_MANIFEST_DIR"), "/src/pwa/pwa_icons/testdata");
        let read = |name: &str| std::fs::read(format!("{folder}/{name}")).expect("the case's file");
        let cases: Vec<Value> = serde_json::from_slice(&read("cases.json"))?;
        let text = |case: &Value, key: &str| case[key].as_str().expect("a text").to_owned();
        let mut wrong = Vec::new();

        for case in &cases {
            let crop = serde_json::from_value::<Option<[i64; 4]>>(case["crop"].clone())?;
            let drawn = draw(
                &read(&text(case, "input")),
                case["size"].as_i64().expect("a size"),
                &text(case, "variant"),
                &text(case, "background"),
                crop,
            )?
            .expect("an icon");
            let drawn = Picture::decode(&drawn).expect("a picture");
            let expected = Picture::decode(&read(&text(case, "name"))).expect("a picture");
            let different = (0..expected.height)
                .flat_map(|y| (0..expected.width).map(move |x| (x, y)))
                .filter(|&(x, y)| {
                    let (a, b) = (drawn.pixel(x, y), expected.pixel(x, y));

                    [a.red, a.green, a.blue] != [b.red, b.green, b.blue]
                })
                .count();
            if drawn.width != expected.width || different > 0 {
                wrong.push(format!(
                    "{}: {different} pixels differ from {}",
                    text(case, "input"),
                    text(case, "name")
                ));
            }
        }

        assert!(wrong.is_empty(), "\n{}", wrong.join("\n"));

        Ok(())
    }
}
