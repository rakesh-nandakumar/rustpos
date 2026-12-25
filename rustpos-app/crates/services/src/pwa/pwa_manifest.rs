//! Port of `App\Support\Pwa\PwaManifest`: the web app manifest of the panel being served.
//!
//! The URLs are those of point-filament's named routes.

use laravel::config::Section;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{pwa_icons, tenant_branding};
use crate::models::central::Tenant;
use crate::support::digest;
use crate::tenancy::context;

/// `config/pwa.php`, and the application's locale.
#[derive(Clone, Section)]
pub struct Pwa {
    #[env("PWA_ENABLED", default = true)]
    pub enabled: bool,
    #[env("PWA_BACKGROUND_COLOR", default = "#ffffff")]
    pub background_color: String,
    #[env("PWA_THEME_COLOR", default = "#0f172a")]
    pub theme_color: String,
    #[env(
        "PWA_DESCRIPTION",
        default = "Point of sale, inventory, sales and purchasing for your business."
    )]
    pub description: String,
    #[env("APP_LOCALE", default = "en")]
    pub locale: String,
    /// Comma-separated, for `assetlinks.json`.
    #[env("PWA_ANDROID_PACKAGE_NAMES", default = "")]
    pub android_package_names: String,
    #[env("PWA_ANDROID_SHA256_FINGERPRINTS", default = "")]
    pub android_fingerprints: String,
}

/// The parts of `config/tenancy.php` that a URL needs.
#[derive(Clone, Section)]
pub struct Tenancy {
    #[env("TENANCY_ROUTING", default = "path")]
    pub routing: String,
    #[env("TENANCY_CENTRAL_PREFIX", default = "admin")]
    pub central_prefix: String,
}

/// What the `<head>` of a panel page needs.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct Head {
    pub manifest: String,
    pub theme_color: String,
    pub name: String,
    pub short_name: String,
    pub apple_icon: String,
}

pub fn enabled() -> bool {
    laravel::config().section::<Pwa>().enabled
}

fn path_mode() -> bool {
    laravel::config().section::<Tenancy>().routing == "path"
}

async fn tenant() -> laravel::Result<Option<std::sync::Arc<Tenant>>> {
    context::current().tenant().await
}

pub async fn manifest() -> laravel::Result<Map<String, Value>> {
    match tenant().await? {
        Some(tenant) => tenant_manifest(&tenant).await,
        None => central_manifest().await,
    }
}

pub async fn head() -> laravel::Result<Head> {
    let manifest = match tenant().await? {
        Some(tenant) if path_mode() => laravel::url::to(&format!("{}/manifest.webmanifest", tenant.slug)),
        _ => {
            let prefix = if path_mode() {
                format!("{}/", laravel::config().section::<Tenancy>().central_prefix)
            } else {
                String::new()
            };
            laravel::url::to(&format!("{prefix}manifest.webmanifest"))
        }
    };

    Ok(Head {
        manifest,
        theme_color: theme_color().await?,
        name: name().await?,
        short_name: short_name().await?,
        apple_icon: icon_url("icon", 180).await?,
    })
}

/// The cached PNG of one of the tenant's icons, rendered on the first request.
pub async fn tenant_icon_file(variant: &str, size: i64) -> laravel::Result<Option<String>> {
    let Some(logo) = tenant_logo().await? else {
        return Ok(None);
    };
    if !pwa_icons::can_render() || !pwa_icons::is_valid(variant, size) {
        return Ok(None);
    }

    let file = laravel::config()
        .app
        .storage_path(format!("app/pwa-icons/{}-{variant}-{size}.png", logo_hash(&logo)));
    let path = file.to_string_lossy().into_owned();
    if tokio::fs::metadata(&file).await.is_ok_and(|found| found.is_file()) {
        return Ok(Some(path));
    }

    let background = laravel::config().section::<Pwa>().background_color.clone();
    let png = match pwa_icons::fetch(&logo).await? {
        Some(source) => pwa_icons::render(&source, size, variant, &background, None)?,
        None => None,
    };
    let Some(png) = png else {
        return Ok(None);
    };

    if let Some(folder) = file.parent() {
        tokio::fs::create_dir_all(folder).await?;
    }
    // Write-then-rename: two devices installing at once never read half a file.
    let temp = format!("{path}.{}.tmp", laravel::str::random(8));
    tokio::fs::write(&temp, png).await?;
    tokio::fs::rename(&temp, &file).await?;

    Ok(Some(path))
}

fn object(value: Value) -> Map<String, Value> {
    match value {
        Value::Object(map) => map,
        _ => Map::new(),
    }
}

async fn tenant_manifest(tenant: &Tenant) -> laravel::Result<Map<String, Value>> {
    let base = if path_mode() {
        format!("/{}", tenant.slug)
    } else {
        String::new()
    };
    let start = laravel::url::to(&format!("{base}/app"));
    let shortcut_icons = json!([{ "src": icon_url("icon", 96).await?, "sizes": "96x96", "type": "image/png" }]);

    let mut manifest = base_manifest().await?;
    manifest.extend(object(json!({
        "id": format!("{base}/app"),
        "name": name().await?,
        "short_name": short_name().await?,
        "start_url": start,
        // The workspace root, not /app/: print pages live beside the panel.
        "scope": format!("{}/", laravel::url::to(&base)),
        "icons": icons().await?,
        "shortcuts": [
            {
                "name": "POS Terminal",
                "short_name": "POS",
                "description": "Open the till and ring up a sale",
                "url": format!("{start}/pos"),
                "icons": shortcut_icons,
            },
            { "name": "Dashboard", "url": start, "icons": shortcut_icons },
        ],
    })));

    Ok(manifest)
}

async fn central_manifest() -> laravel::Result<Map<String, Value>> {
    let prefix = if path_mode() {
        format!(
            "/{}",
            laravel::config().section::<Tenancy>().central_prefix.trim_matches('/')
        )
    } else {
        String::new()
    };
    let start = laravel::url::to(if prefix.is_empty() { "/" } else { &prefix });
    let scope = if prefix.is_empty() {
        format!("{}/", laravel::url::to("/"))
    } else {
        start.clone()
    };

    let mut manifest = base_manifest().await?;
    manifest.extend(object(json!({
        "id": if prefix.is_empty() { "/" } else { &prefix },
        "name": name().await?,
        "short_name": short_name().await?,
        "start_url": start,
        "scope": scope,
        "icons": icons().await?,
    })));

    Ok(manifest)
}

async fn base_manifest() -> laravel::Result<Map<String, Value>> {
    let theme_color = theme_color().await?;
    let config = laravel::config();
    let pwa = config.section::<Pwa>();

    Ok(object(json!({
        "description": pwa.description,
        "lang": pwa.locale.replace('_', "-"),
        "dir": "ltr",
        "display": "standalone",
        "display_override": ["standalone", "minimal-ui"],
        "orientation": "any",
        "background_color": pwa.background_color,
        "theme_color": theme_color,
        "categories": ["business", "productivity", "finance"],
        "prefer_related_applications": false,
        // Re-opening the app focuses the running window.
        "launch_handler": { "client_mode": ["navigate-existing", "auto"] },
    })))
}

async fn icons() -> laravel::Result<Vec<Value>> {
    let mut icons = Vec::new();
    for variant in pwa_icons::VARIANTS {
        for size in [192, 512] {
            icons.push(json!({
                "src": icon_url(variant, size).await?,
                "sizes": format!("{size}x{size}"),
                "type": "image/png",
                "purpose": if variant == "maskable" { "maskable" } else { "any" },
            }));
        }
    }

    Ok(icons)
}

async fn icon_url(variant: &str, size: i64) -> laravel::Result<String> {
    let logo = tenant_logo().await?;
    if let Some(logo) = logo
        && pwa_icons::can_render()
        && let Some(tenant) = tenant().await?
    {
        let workspace = if path_mode() {
            format!("{}/", tenant.slug)
        } else {
            String::new()
        };

        return Ok(laravel::url::to(&format!(
            "{workspace}app-icon/{variant}-{size}.png?v={}",
            logo_hash(&logo)
        )));
    }

    Ok(laravel::url::to(&pwa_icons::platform_path(variant, size)))
}

async fn name() -> laravel::Result<String> {
    if tenant().await?.is_some() {
        return Ok(safely(
            tenant_branding::brand_name().await,
            laravel::config().app.name.clone(),
        ));
    }
    let name = format!("{} Master Control", laravel::config().app.name);

    Ok(name.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']).to_owned())
}

/// Home-screen label: launchers truncate past about 12 characters.
async fn short_name() -> laravel::Result<String> {
    if tenant().await?.is_none() {
        return Ok("Master Control".into());
    }
    let name = name().await?;
    if name.chars().count() <= 12 {
        return Ok(name);
    }

    Ok(name.split(' ').next().unwrap_or_default().to_owned())
}

/// The theme's primary 600 as hex: not every reader understands `oklch()`.
async fn theme_color() -> laravel::Result<String> {
    let fallback = laravel::config().section::<Pwa>().theme_color.clone();
    if tenant().await?.is_none() {
        return Ok(fallback);
    }
    let color = tenant_branding::current_theme().await.map(|theme| {
        let colors = theme.filament_colors();

        colors
            .get("primary")
            .and_then(|ramp| ramp.get(&600))
            .and_then(|primary| css_color_to_hex(primary))
    });

    Ok(safely(color, None).unwrap_or(fallback))
}

async fn tenant_logo() -> laravel::Result<Option<String>> {
    if tenant().await?.is_none() {
        return Ok(None);
    }
    // GD reads raster images only; an SVG mark keeps the platform icon.
    Ok(safely(tenant_branding::brand_logo().await, None).filter(|logo| !is_svg(logo)))
}

fn is_svg(logo: &str) -> bool {
    let lower = logo.to_ascii_lowercase();
    // `$` also matches before a final newline.
    let ends = lower.strip_suffix('\n').unwrap_or(&lower);

    ends.ends_with(".svg")
        || ends.ends_with(".svgz")
        || lower.contains(".svg?")
        || lower.contains(".svgz?")
        || logo.starts_with("data:image/svg")
}

/// Stable across signed query strings; changes when the logo does.
fn logo_hash(logo: &str) -> String {
    let key = if logo.starts_with("data:") {
        logo
    } else {
        logo.split('?').find(|part| !part.is_empty()).unwrap_or_default()
    };
    let background = laravel::config().section::<Pwa>().background_color.clone();
    let hash = digest::md5(&format!("{key}|{background}|{}", pwa_icons::RENDER_VERSION));

    hash[..12].to_owned()
}

/// A branding hiccup costs the tenant their name or colour, not the page.
fn safely<T>(read: laravel::Result<T>, fallback: T) -> T {
    read.unwrap_or_else(|error| {
        tracing::error!("{error:?}");
        fallback
    })
}

/// `#rrggbb` for a hex or `oklch()` CSS colour; `None` for anything else.
pub fn css_color_to_hex(color: &str) -> Option<String> {
    let color = color.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']);
    if let Some(digits) = color.strip_prefix('#')
        && matches!(digits.len(), 3 | 6)
        && digits.bytes().all(|byte| byte.is_ascii_hexdigit())
    {
        return Some(color.to_ascii_lowercase());
    }

    let (l, c, h) = parse_oklch(color)?;
    let linear = crate::theme::theme_palette::oklch_to_linear(l, c, h);
    let mut hex = String::from("#");
    for channel in linear {
        let channel = channel.clamp(0.0, 1.0);
        let srgb = if channel <= 0.0031308 {
            12.92 * channel
        } else {
            1.055 * channel.powf(1.0 / 2.4) - 0.055
        };
        let byte = crate::support::php::round(srgb.clamp(0.0, 1.0) * 255.0, 0) as u8;
        hex.push_str(&format!("{byte:02x}"));
    }

    Some(hex)
}

/// `^oklch\(\s*([\d.]+)(%?)\s+([\d.]+)\s+([\d.]+)(?:deg)?\s*(?:\/\s*[\d.%]+\s*)?\)$`, any case.
fn parse_oklch(color: &str) -> Option<(f64, f64, f64)> {
    let lower = color.to_ascii_lowercase();
    let body = lower.strip_prefix("oklch(")?.strip_suffix(')')?;
    let space = |c: char| matches!(c, ' ' | '\t' | '\n' | '\r' | '\u{b}' | '\u{c}');
    let number = |text: &mut &str| -> Option<f64> {
        let end = text
            .find(|c: char| !c.is_ascii_digit() && c != '.')
            .unwrap_or(text.len());
        let (digits, rest) = text.split_at(end);
        *text = rest;
        (!digits.is_empty()).then(|| crate::support::php::float_from_str(digits))
    };
    let gap = |text: &mut &str| -> Option<()> {
        let rest = text.trim_start_matches(space);
        let found = rest.len() < text.len();
        *text = rest;
        found.then_some(())
    };

    let mut rest = body.trim_start_matches(space);
    let mut l = number(&mut rest)?;
    if let Some(after) = rest.strip_prefix('%') {
        rest = after;
        l /= 100.0;
    }
    gap(&mut rest)?;
    let c = number(&mut rest)?;
    gap(&mut rest)?;
    let h = number(&mut rest)?;
    rest = rest.strip_prefix("deg").unwrap_or(rest).trim_start_matches(space);
    if let Some(alpha) = rest.strip_prefix('/') {
        let alpha = alpha.trim_start_matches(space);
        let end = alpha
            .find(|c: char| !c.is_ascii_digit() && c != '.' && c != '%')
            .unwrap_or(alpha.len());
        if end == 0 {
            return None;
        }
        rest = alpha[end..].trim_start_matches(space);
    }

    rest.is_empty().then_some((l, c, h))
}
