//! Port of `App\Support\Pwa\PwaIcons`: square app icons drawn from a tenant's logo.
//!
//! PHP draws with GD, and [`gd`] does the same arithmetic.

mod gd;

use std::path::Path;

use base64::Engine as _;
use base64::engine::general_purpose::{GeneralPurpose, GeneralPurposeConfig};
use base64::engine::{DecodePaddingMode, general_purpose};
use laravel::http::client;
use laravel::prelude::*;

use crate::config::PhpApp;
use crate::theme::theme_palette::hex_channels;
use gd::{Picture, Pixel};

pub const SIZES: [i64; 4] = [96, 180, 192, 512];
pub const VARIANTS: [&str; 2] = ["icon", "maskable"];
/// Bump to re-render every cached tenant icon after a change to the drawing.
pub const RENDER_VERSION: i64 = 1;
const MAX_SOURCE_BYTES: usize = 8 * 1024 * 1024;

/// PHP asks whether GD is loaded. `PWA_RENDER_ICONS=false` is a server without it: callers fall back
/// to the platform icons.
pub fn can_render() -> bool {
    laravel::config().section::<PhpApp>().render_icons
}

pub fn is_valid(variant: &str, size: i64) -> bool {
    VARIANTS.contains(&variant) && SIZES.contains(&size)
}

/// The pre-built platform icon, relative to `public/`.
pub fn platform_path(variant: &str, size: i64) -> String {
    format!("images/pwa/{variant}-{size}.png")
}

/// The PNG bytes of one square icon, or `None` when the source can't be read (an SVG, a broken
/// upload) or nothing can draw. `crop` is x, y, width and height of the part to use.
pub fn render(
    source: &[u8],
    size: i64,
    variant: &str,
    background: &str,
    crop: Option<[i64; 4]>,
) -> laravel::Result<Option<Vec<u8>>> {
    if !can_render() {
        return Ok(None);
    }

    draw(source, size, variant, background, crop)
}

/// [`render`] wherever drawing is on.
fn draw(
    source: &[u8],
    size: i64,
    variant: &str,
    background: &str,
    crop: Option<[i64; 4]>,
) -> laravel::Result<Option<Vec<u8>>> {
    if source.is_empty() {
        return Ok(None);
    }
    let Some(mut picture) = Picture::decode(source) else {
        return Ok(None);
    };
    if let Some(cropped) = crop.and_then(|crop| picture.crop(crop)) {
        picture = cropped;
    }

    let [x, y, width, height] = content_box(&picture);

    let [red, green, blue] = rgb(background);
    let mut canvas = Picture::filled(
        size,
        size,
        Pixel {
            red,
            green,
            blue,
            alpha: 0,
        },
    );

    let room = size as f64 * if variant == "maskable" { 0.60 } else { 0.80 };
    let scale = (room / width as f64).min(room / height as f64);
    let draw_width = ((width as f64 * scale).round() as i64).max(1);
    let draw_height = ((height as f64 * scale).round() as i64).max(1);

    canvas.resample(
        [
            (size - draw_width) / 2,
            (size - draw_height) / 2,
            draw_width,
            draw_height,
        ],
        &picture,
        [x, y, width, height],
        true,
    );

    canvas.png().map(Some)
}

/// The logo's x, y, width and height once transparent and near-white margins are trimmed, so a logo
/// with generous padding still fills the tile. It's measured on a small copy, with a pixel of slack
/// so that an edge is never clipped.
fn content_box(picture: &Picture) -> [i64; 4] {
    let (width, height) = (picture.width, picture.height);
    let full = [0, 0, width, height];

    let ratio = (200.0 / width.max(height) as f64).min(1.0);
    let sample_width = ((width as f64 * ratio).round() as i64).max(1);
    let sample_height = ((height as f64 * ratio).round() as i64).max(1);

    let mut sample = Picture::filled(sample_width, sample_height, Pixel::default());
    sample.resample([0, 0, sample_width, sample_height], picture, full, false);

    let (mut min_x, mut min_y, mut max_x, mut max_y) = (sample_width, sample_height, -1, -1);
    for y in 0..sample_height {
        for x in 0..sample_width {
            let pixel = sample.pixel(x, y);
            if pixel.alpha > 100 || (pixel.red > 240 && pixel.green > 240 && pixel.blue > 240) {
                continue;
            }
            (min_x, min_y) = (min_x.min(x), min_y.min(y));
            (max_x, max_y) = (max_x.max(x), max_y.max(y));
        }
    }

    // Nothing but background (a white mark on a clear one): use the whole picture.
    if max_x < 0 {
        return full;
    }

    let x = (((min_x - 1) as f64 / ratio).floor() as i64).max(0);
    let y = (((min_y - 1) as f64 / ratio).floor() as i64).max(0);
    let right = width.min(((max_x + 2) as f64 / ratio).ceil() as i64);
    let bottom = height.min(((max_y + 2) as f64 / ratio).ceil() as i64);

    [x, y, (right - x).max(1), (bottom - y).max(1)]
}

/// The bytes behind a logo URL; `None` on anything unreachable or oversized.
pub async fn fetch(url: &str) -> laravel::Result<Option<Vec<u8>>> {
    Ok(try_fetch(url).await.unwrap_or_else(|error| {
        tracing::error!("{error:?}");
        None
    }))
}

async fn try_fetch(url: &str) -> laravel::Result<Option<Vec<u8>>> {
    if url.starts_with("data:") {
        let Some((meta, data)) = url[5..].split_once(',') else {
            return Ok(None);
        };
        let bytes = if meta.contains(";base64") {
            base64_decode(data)
        } else {
            Some(raw_url_decode(data))
        };

        return Ok(bytes.filter(|bytes| bytes.len() <= MAX_SOURCE_BYTES));
    }

    let url = if url.starts_with("//") {
        format!("https:{url}")
    } else {
        url.to_owned()
    };
    if url.starts_with('/') {
        return read_public_file(path_of(&url)).await;
    }

    let lower = url.to_ascii_lowercase();
    let Some(after) = ["http://", "https://"]
        .iter()
        .find_map(|scheme| lower.starts_with(scheme).then(|| &url[scheme.len()..]))
    else {
        return Ok(None);
    };

    // The same host serving its own public/ file: read it off the disk.
    let origin = laravel::url::to("");
    let request_host = host_of(origin.split_once("://").map_or(origin.as_str(), |(_, rest)| rest));
    if host_of(after) == request_host.to_ascii_lowercase() {
        let path = after.find(['/', '?', '#']).map_or("", |at| &after[at..]);
        if let Some(local) = read_public_file(path_of(path)).await? {
            return Ok(Some(local));
        }
    }

    let response = client::get(url.as_str()).timeout(5.seconds()).await?;
    if !response.successful() || response.bytes().len() > MAX_SOURCE_BYTES {
        return Ok(None);
    }

    Ok(Some(response.bytes().to_vec()))
}

fn host_of(after_scheme: &str) -> &str {
    let authority = after_scheme.split(['/', '?', '#']).next().unwrap_or_default();
    let host = authority.rsplit('@').next().unwrap_or_default();

    match host.rsplit_once(':') {
        Some((name, port)) if !port.contains(']') => name,
        _ => host,
    }
}

fn path_of(url: &str) -> &str {
    url.split(['?', '#']).next().unwrap_or_default()
}

/// PHP's strict `base64_decode`: whitespace is skipped, padding may be left out but not be wrong.
fn base64_decode(data: &str) -> Option<Vec<u8>> {
    const ENGINE: GeneralPurpose = GeneralPurpose::new(
        &base64::alphabet::STANDARD,
        GeneralPurposeConfig::new()
            .with_decode_padding_mode(DecodePaddingMode::Indifferent)
            .with_decode_allow_trailing_bits(true),
    );
    let clean: String = data
        .chars()
        .filter(|&c| !matches!(c, ' ' | '\t' | '\n' | '\r'))
        .collect();
    if clean.ends_with('=') && !clean.len().is_multiple_of(4) {
        return general_purpose::STANDARD.decode(&clean).ok();
    }

    ENGINE.decode(clean).ok()
}

/// PHP's `rawurldecode`.
fn raw_url_decode(text: &str) -> Vec<u8> {
    let bytes = text.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut at = 0;
    while at < bytes.len() {
        let hex = |index: usize| bytes.get(index).and_then(|&byte| (byte as char).to_digit(16));
        if let (b'%', Some(high), Some(low)) = (bytes[at], hex(at + 1), hex(at + 2)) {
            out.push((high * 16 + low) as u8);
            at += 3;
        } else {
            out.push(bytes[at]);
            at += 1;
        }
    }

    out
}

/// A `#rgb` / `#rrggbb` colour as red, green and blue; white when unreadable.
pub fn rgb(hex: &str) -> [u8; 3] {
    hex_channels(hex).unwrap_or([255, 255, 255])
}

async fn read_public_file(path: &str) -> laravel::Result<Option<Vec<u8>>> {
    let path = String::from_utf8_lossy(&raw_url_decode(path)).into_owned();
    let public = laravel::config().app.public_path("");
    let (Ok(base), Ok(file)) = (
        tokio::fs::canonicalize(&public).await,
        tokio::fs::canonicalize(public.join(Path::new(path.trim_start_matches('/')))).await,
    ) else {
        return Ok(None);
    };
    if file == base || !file.starts_with(&base) {
        return Ok(None);
    }
    let Ok(found) = tokio::fs::metadata(&file).await else {
        return Ok(None);
    };
    if !found.is_file() || found.len() > MAX_SOURCE_BYTES as u64 {
        return Ok(None);
    }

    Ok(tokio::fs::read(&file).await.ok())
}
