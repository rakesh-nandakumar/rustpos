//! Port of `App\Support\Theme\ThemePalette`: the full token set of a theme, derived from a preset.

use std::collections::BTreeMap;
use std::f64::consts::PI;

use serde::ser::SerializeMap;
use serde::{Deserialize, Serialize, Serializer};
use serde_json::Value;

use super::filament_colors::STATUS_RAMPS;
use crate::support::php;

pub const SIDEBAR_DARK: &str = "dark";
pub const SIDEBAR_INK: &str = "ink";
pub const SIDEBAR_DEEP: &str = "deep";
pub const SIDEBAR_LIGHT: &str = "light";

/// PHP's `$spec` array.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct PaletteSpec {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub group: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub hue: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub chroma: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub primary_l: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub neutral_hue: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub neutral_chroma: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub accent_hue: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sidebar: Option<String>,
}

/// CSS custom properties and their values, in PHP's order.
pub type Tokens = serde_json::Map<String, Value>;

/// Shade (50 to 950) to colour.
pub type Ramp = BTreeMap<u16, String>;

/// Ramps by colour name, in the order PHP registers them.
#[derive(Clone, Debug, Default)]
pub struct FilamentColors(pub Vec<(&'static str, Ramp)>);

impl FilamentColors {
    pub fn get(&self, name: &str) -> Option<&Ramp> {
        self.0.iter().find(|(known, _)| *known == name).map(|(_, ramp)| ramp)
    }
}

impl Serialize for FilamentColors {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        let mut map = serializer.serialize_map(Some(self.0.len()))?;
        for (name, ramp) in &self.0 {
            map.serialize_entry(name, ramp)?;
        }
        map.end()
    }
}

const STATUS: [(&str, [f64; 3]); 4] = [
    ("destructive", [0.58, 0.22, 27.0]),
    ("success", [0.62, 0.16, 150.0]),
    ("warning", [0.75, 0.16, 75.0]),
    ("info", [0.65, 0.13, 230.0]),
];

const STATUS_DARK: [(&str, [f64; 3]); 4] = [
    ("destructive", [0.62, 0.22, 27.0]),
    ("success", [0.65, 0.16, 150.0]),
    ("warning", [0.78, 0.16, 75.0]),
    ("info", [0.68, 0.13, 230.0]),
];

const LIGHT_SURFACE_THRESHOLD: f64 = 0.70;
const DARK_PRIMARY_CHROMA: f64 = 0.94;

const RAMP_CHROMA: [(u16, f64); 11] = [
    (50, 0.16),
    (100, 0.30),
    (200, 0.50),
    (300, 0.72),
    (400, DARK_PRIMARY_CHROMA),
    (500, 1.0),
    (600, 1.0),
    (700, 0.96),
    (800, 0.88),
    (900, 0.80),
    (950, 0.60),
];

const RAMP_TINTS: [(u16, f64); 4] = [(300, 0.33), (200, 0.58), (100, 0.75), (50, 0.90)];
const RAMP_SHADES: [(u16, f64); 4] = [(700, 0.16), (800, 0.34), (900, 0.47), (950, 0.75)];
const RAMP_SHADES_PALE_950: f64 = 1.0;
const RAMP_FLOOR: f64 = 0.16;

const RAMP_GRAY: [(u16, f64, f64); 11] = [
    (50, 0.985, 0.5),
    (100, 0.965, 0.8),
    (200, 0.92, 1.0),
    (300, 0.87, 1.2),
    (400, 0.68, 2.0),
    (500, 0.50, 2.5),
    (600, 0.42, 2.5),
    (700, 0.35, 2.8),
    (800, 0.27, 3.0),
    (900, 0.21, 3.0),
    (950, 0.17, 2.5),
];

/// A spec with the optional knobs filled in.
struct Spec<'a> {
    hue: f64,
    chroma: f64,
    primary_l: f64,
    neutral_hue: f64,
    neutral_chroma: f64,
    accent_hue: f64,
    sidebar: &'a str,
}

fn normalise(spec: &PaletteSpec) -> Spec<'_> {
    let hue = spec.hue.unwrap_or(258.0);

    Spec {
        hue,
        chroma: spec.chroma.unwrap_or(0.18),
        primary_l: spec.primary_l.unwrap_or(0.52),
        neutral_hue: spec.neutral_hue.unwrap_or(hue),
        neutral_chroma: spec.neutral_chroma.unwrap_or(0.01),
        accent_hue: spec.accent_hue.unwrap_or(hue),
        sidebar: spec.sidebar.as_deref().unwrap_or(SIDEBAR_DARK),
    }
}

fn oklch(l: f64, c: f64, h: f64) -> String {
    format!("oklch({} {} {})", num(l), num(c.max(0.0)), num(wrap_hue(h)))
}

fn num(value: f64) -> String {
    let formatted = php::number_format_with(value, 4, ".", "");
    let formatted = formatted.trim_end_matches('0').trim_end_matches('.');

    if formatted.is_empty() || formatted == "-" {
        "0".into()
    } else {
        formatted.into()
    }
}

fn wrap_hue(hue: f64) -> f64 {
    ((hue % 360.0) + 360.0) % 360.0
}

fn clamp(value: f64, min: f64, max: f64) -> f64 {
    min.max(max.min(value))
}

fn on_color(background_l: f64, hue: f64, chroma: f64) -> String {
    let dark_chroma = (chroma * 0.16).min(0.04);
    let background = relative_luminance(background_l, chroma, hue);
    let dark = relative_luminance(0.16, dark_chroma, hue);
    let light = relative_luminance(0.99, 0.005, hue);

    if contrast_ratio(background, dark) >= contrast_ratio(background, light) {
        oklch(0.16, dark_chroma, hue)
    } else {
        oklch(0.99, 0.005, hue)
    }
}

/// OKLCH to linear sRGB, as PHP computes it: `deg2rad` divides by 180 first, and `** 3` is `pow`.
pub(crate) fn oklch_to_linear(l: f64, c: f64, h: f64) -> [f64; 3] {
    let h = h / 180.0 * PI;
    let a = c * h.cos();
    let b = c * h.sin();

    let l_ = l + 0.3963377774 * a + 0.2158037573 * b;
    let m_ = l - 0.1055613458 * a - 0.0638541728 * b;
    let s_ = l - 0.0894841775 * a - 1.2914855480 * b;

    let (lin_l, lin_m, lin_s) = (l_.powf(3.0), m_.powf(3.0), s_.powf(3.0));

    [
        4.0767416621 * lin_l - 3.3077115913 * lin_m + 0.2309699292 * lin_s,
        -1.2684380046 * lin_l + 2.6097574011 * lin_m - 0.3413193965 * lin_s,
        -0.0041960863 * lin_l - 0.7034186147 * lin_m + 1.7076147010 * lin_s,
    ]
}

fn relative_luminance(l: f64, c: f64, h: f64) -> f64 {
    let [r, g, b] = oklch_to_linear(l, c, h);

    0.2126 * r.max(0.0) + 0.7152 * g.max(0.0) + 0.0722 * b.max(0.0)
}

fn contrast_ratio(first: f64, second: f64) -> f64 {
    (first.max(second) + 0.05) / (first.min(second) + 0.05)
}

fn put(tokens: &mut Tokens, name: &str, value: String) {
    tokens.insert(name.to_owned(), Value::String(value));
}

fn statuses(tokens: &mut Tokens, statuses: [(&str, [f64; 3]); 4]) {
    for (name, [l, c, h]) in statuses {
        put(tokens, &format!("--{name}"), oklch(l, c, h));
        put(tokens, &format!("--{name}-foreground"), on_color(l, h, c));
    }
}

/// Light-mode token set.
pub fn light(spec: &PaletteSpec) -> Tokens {
    let s = normalise(spec);
    let (nh, nc, hue, chroma, primary_l) = (s.neutral_hue, s.neutral_chroma, s.hue, s.chroma, s.primary_l);
    let mut t = Tokens::new();

    put(&mut t, "--background", oklch(0.985, nc * 0.5, nh));
    put(&mut t, "--foreground", oklch(0.18, nc * 3.0, nh));
    put(&mut t, "--card", oklch(1.0, 0.0, nh));
    put(&mut t, "--card-foreground", oklch(0.18, nc * 3.0, nh));
    put(&mut t, "--popover", oklch(1.0, 0.0, nh));
    put(&mut t, "--popover-foreground", oklch(0.18, nc * 3.0, nh));
    put(&mut t, "--primary", oklch(primary_l, chroma, hue));
    put(&mut t, "--primary-foreground", on_color(primary_l, hue, chroma));
    put(&mut t, "--secondary", oklch(0.96, nc, nh));
    put(&mut t, "--secondary-foreground", oklch(0.25, chroma * 0.28, hue));
    put(&mut t, "--muted", oklch(0.96, nc * 0.8, nh));
    put(&mut t, "--muted-foreground", oklch(0.5, nc * 2.5, nh));
    put(&mut t, "--accent", oklch(0.94, chroma * 0.17, s.accent_hue));
    put(&mut t, "--accent-foreground", oklch(0.25, chroma * 0.45, s.accent_hue));
    put(&mut t, "--border", oklch(0.92, nc, nh));
    put(&mut t, "--input", oklch(0.92, nc, nh));
    put(&mut t, "--ring", oklch(primary_l, chroma, hue));
    statuses(&mut t, STATUS);
    sidebar(&mut t, &s, false);
    login_panel(&mut t, &s);
    charts(&mut t, &s, false);

    t
}

/// Dark-mode token set for the same preset.
pub fn dark(spec: &PaletteSpec) -> Tokens {
    let s = normalise(spec);
    let (nh, nc, hue, chroma) = (s.neutral_hue, s.neutral_chroma, s.hue, s.chroma);
    let primary_l = dark_primary_lightness(&s);
    let primary_c = chroma * DARK_PRIMARY_CHROMA;
    let mut t = Tokens::new();

    put(&mut t, "--background", oklch(0.16, nc * 2.0, nh));
    put(&mut t, "--foreground", oklch(0.96, nc * 0.5, nh));
    put(&mut t, "--card", oklch(0.21, nc * 3.0, nh));
    put(&mut t, "--card-foreground", oklch(0.96, nc * 0.5, nh));
    put(&mut t, "--popover", oklch(0.21, nc * 3.0, nh));
    put(&mut t, "--popover-foreground", oklch(0.96, nc * 0.5, nh));
    put(&mut t, "--primary", oklch(primary_l, primary_c, hue));
    put(&mut t, "--primary-foreground", on_color(primary_l, hue, primary_c));
    put(&mut t, "--secondary", oklch(0.25, nc * 3.0, nh));
    put(&mut t, "--secondary-foreground", oklch(0.9, nc, nh));
    put(&mut t, "--muted", oklch(0.22, nc * 2.5, nh));
    put(&mut t, "--muted-foreground", oklch(0.62, nc * 2.0, nh));
    put(&mut t, "--accent", oklch(0.27, chroma * 0.22, s.accent_hue));
    put(&mut t, "--accent-foreground", oklch(0.92, nc, s.accent_hue));
    put(&mut t, "--border", oklch(0.28, nc * 3.0, nh));
    put(&mut t, "--input", oklch(0.28, nc * 3.0, nh));
    put(&mut t, "--ring", oklch(primary_l, primary_c, hue));
    statuses(&mut t, STATUS_DARK);
    sidebar(&mut t, &s, true);
    login_panel(&mut t, &s);
    charts(&mut t, &s, true);

    t
}

fn sidebar(tokens: &mut Tokens, s: &Spec<'_>, dark: bool) {
    let (hue, chroma, nh, nc) = (s.hue, s.chroma, s.neutral_hue, s.neutral_chroma);
    let mode = if dark && s.sidebar == SIDEBAR_LIGHT {
        "raised"
    } else {
        s.sidebar
    };

    let (l, c, h, is_light) = match mode {
        SIDEBAR_INK if dark => (0.14, nc, nh, false),
        SIDEBAR_INK => (0.17, nc * 1.2, nh, false),
        SIDEBAR_DEEP if dark => (0.22, (chroma * 0.8).min(0.11), hue, false),
        SIDEBAR_DEEP => (0.30, (chroma * 0.75).min(0.13), hue, false),
        SIDEBAR_LIGHT => (0.97, nc * 1.5, nh, true),
        "raised" => (0.20, nc * 3.0, nh, false),
        _ if dark => (0.18, (chroma * 0.2).min(0.03), hue, false),
        _ => (0.21, (chroma * 0.22).min(0.04), hue, false),
    };

    let brand_l = if is_light {
        s.primary_l
    } else {
        (s.primary_l + 0.10).max(0.62)
    };

    put(tokens, "--sidebar", oklch(l, c, h));
    put(
        tokens,
        "--sidebar-foreground",
        if is_light {
            oklch(0.32, nc * 3.0, nh)
        } else {
            oklch(0.85, 0.02, h)
        },
    );
    put(tokens, "--sidebar-primary", oklch(brand_l, chroma, hue));
    put(tokens, "--sidebar-primary-foreground", on_color(brand_l, hue, chroma));
    put(
        tokens,
        "--sidebar-accent",
        if is_light {
            oklch(l - 0.05, c * 1.6, h)
        } else {
            oklch(l + 0.06, c * 1.25, h)
        },
    );
    put(
        tokens,
        "--sidebar-accent-foreground",
        if is_light {
            oklch(0.22, chroma * 0.4, hue)
        } else {
            oklch(0.98, 0.005, h)
        },
    );
    put(
        tokens,
        "--sidebar-border",
        if is_light {
            oklch(l - 0.07, c * 1.4, h)
        } else {
            oklch(l + 0.06, c * 1.1, h)
        },
    );
    put(tokens, "--sidebar-ring", oklch(brand_l, chroma, hue));
}

fn login_panel(tokens: &mut Tokens, s: &Spec<'_>) {
    let (hue, chroma) = (s.hue, s.chroma);
    let (l, c) = match s.sidebar {
        SIDEBAR_INK => (0.16, s.neutral_chroma * 1.2),
        SIDEBAR_DEEP => (0.28, (chroma * 0.8).min(0.13)),
        SIDEBAR_LIGHT => (clamp(s.primary_l - 0.06, 0.34, 0.52), chroma * 0.92),
        _ => (0.22, (chroma * 0.55).min(0.09)),
    };
    let is_light = l >= LIGHT_SURFACE_THRESHOLD;

    put(tokens, "--login-panel", oklch(l, c, hue));
    put(tokens, "--login-panel-foreground", on_color(l, hue, c));
    put(
        tokens,
        "--login-panel-muted",
        if is_light {
            oklch(0.38, c * 0.8, hue)
        } else {
            oklch((l + 0.48).min(0.78), c * 0.6, hue)
        },
    );
    put(
        tokens,
        "--login-panel-border",
        if is_light {
            oklch(l - 0.12, c, hue)
        } else {
            oklch(l + 0.12, c * 1.2, hue)
        },
    );
}

fn charts(tokens: &mut Tokens, s: &Spec<'_>, dark: bool) {
    let base = if dark {
        (s.primary_l + 0.13).max(0.62)
    } else {
        clamp(s.primary_l + 0.03, 0.5, 0.7)
    };
    let offsets = [0.0, 130.0, 205.0, 62.0, 285.0];
    let lightness = [base, base + 0.08, base + 0.13, base + 0.05, base + 0.02];
    let chromas = [s.chroma, 0.16, 0.17, 0.2, 0.18];

    for (i, offset) in offsets.into_iter().enumerate() {
        put(
            tokens,
            &format!("--chart-{}", i + 1),
            oklch(clamp(lightness[i], 0.45, 0.82), chromas[i], s.hue + offset),
        );
    }
}

/// The brand colour as an 11-stop Filament ramp.
pub fn filament_primary(spec: &PaletteSpec) -> Ramp {
    let s = normalise(spec);

    ramp(s.primary_l, dark_primary_lightness(&s), s.chroma, s.hue)
}

/// The neutral ramp Filament paints surfaces, borders and secondary text with.
pub fn filament_gray(spec: &PaletteSpec) -> Ramp {
    let s = normalise(spec);

    RAMP_GRAY
        .into_iter()
        .map(|(shade, l, multiple)| (shade, oklch(l, s.neutral_chroma * multiple, s.neutral_hue)))
        .collect()
}

/// Both ramps plus the named status palette.
pub fn filament(spec: &PaletteSpec) -> FilamentColors {
    let mut colors = vec![("primary", filament_primary(spec)), ("gray", filament_gray(spec))];
    colors.extend(filament_status_colors().0);

    FilamentColors(colors)
}

pub fn filament_status_colors() -> FilamentColors {
    const SHADES: [u16; 11] = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950];

    FilamentColors(
        STATUS_RAMPS
            .into_iter()
            .map(|(name, values)| (name, SHADES.into_iter().zip(values.map(str::to_owned)).collect()))
            .collect(),
    )
}

fn dark_primary_lightness(s: &Spec<'_>) -> f64 {
    clamp((s.primary_l + 0.13).max(0.62), 0.55, 0.80)
}

fn needs_dark_label(l600: f64, chroma: f64, hue: f64) -> bool {
    contrast_ratio(relative_luminance(l600, chroma, hue), relative_luminance(1.0, 0.0, hue)) < 4.5
}

fn ramp(l600: f64, l400: f64, chroma: f64, hue: f64) -> Ramp {
    let l400 = l400.max(l600 + 0.04);
    let l500 = (l600 + l400) / 2.0;
    let mut lightness = BTreeMap::from([(600, l600), (500, l500), (400, l400)]);

    for (shade, fraction) in RAMP_TINTS {
        lightness.insert(shade, l400 + (0.985 - l400) * fraction);
    }

    for (shade, mut fraction) in RAMP_SHADES {
        if shade == 950 && needs_dark_label(l600, chroma, hue) {
            fraction = RAMP_SHADES_PALE_950;
        }
        lightness.insert(shade, l600 - (l600 - RAMP_FLOOR) * fraction);
    }

    RAMP_CHROMA
        .into_iter()
        .map(|(shade, multiple)| {
            (
                shade,
                oklch(clamp(lightness[&shade], 0.10, 0.985), chroma * multiple, hue),
            )
        })
        .collect()
}

/// The compact swatch list of the preset grid.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct Swatches {
    pub primary: String,
    pub background: String,
    pub card: String,
    pub sidebar: String,
    pub sidebar_accent: String,
    pub accent: String,
    pub foreground: String,
    pub panel: String,
}

/// A token that the set is known to hold.
pub(crate) fn token<'a>(tokens: &'a Tokens, name: &str) -> &'a str {
    tokens.get(name).and_then(Value::as_str).unwrap_or_default()
}

pub fn swatches(spec: &PaletteSpec) -> Swatches {
    let light = light(spec);
    let get = |name| token(&light, name).to_owned();

    Swatches {
        primary: get("--primary"),
        background: get("--background"),
        card: get("--card"),
        sidebar: get("--sidebar"),
        sidebar_accent: get("--sidebar-accent"),
        accent: get("--accent"),
        foreground: get("--foreground"),
        panel: get("--login-panel"),
    }
}

/// Login-panel tokens from the tenant's `branding.panel_color`; `None` when the hex is unreadable.
pub fn login_panel_from_hex(hex: &str) -> Option<Tokens> {
    let [l, c, h] = hex_to_oklch(hex)?;
    let is_light = l >= LIGHT_SURFACE_THRESHOLD;
    let mut t = Tokens::new();

    put(&mut t, "--login-panel", oklch(l, c, h));
    put(&mut t, "--login-panel-foreground", on_color(l, h, c));
    put(
        &mut t,
        "--login-panel-muted",
        if is_light {
            oklch(0.38, c * 0.8, h)
        } else {
            oklch((l + 0.48).min(0.78), (c * 0.6).max(0.01), h)
        },
    );
    put(
        &mut t,
        "--login-panel-border",
        if is_light {
            oklch((l - 0.12).max(0.0), c, h)
        } else {
            oklch(l + 0.12, c * 1.2, h)
        },
    );

    Some(t)
}

/// PHP's `ltrim(trim($hex), '#')` with a short form doubled; `None` unless six hex digits remain.
pub(crate) fn hex_channels(hex: &str) -> Option<[u8; 3]> {
    let trimmed = hex
        .trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}'])
        .trim_start_matches('#');
    let mut bytes = trimmed.as_bytes().to_vec();
    if bytes.len() == 3 {
        bytes = vec![bytes[0], bytes[0], bytes[1], bytes[1], bytes[2], bytes[2]];
    }
    // `$` in PHP's pattern also allows one trailing newline, which `trim` has already removed.
    if bytes.len() != 6 || !bytes.iter().all(u8::is_ascii_hexdigit) {
        return None;
    }
    let channel = |at: usize| {
        let digit = |byte: u8| (byte as char).to_digit(16).unwrap_or(0) as u8;
        digit(bytes[at]) * 16 + digit(bytes[at + 1])
    };

    Some([channel(0), channel(2), channel(4)])
}

/// `#rgb` / `#rrggbb` as `[lightness, chroma, hue]`.
pub fn hex_to_oklch(hex: &str) -> Option<[f64; 3]> {
    let to_linear = |channel: f64| {
        if channel <= 0.04045 {
            channel / 12.92
        } else {
            ((channel + 0.055) / 1.055).powf(2.4)
        }
    };
    let [r, g, b] = hex_channels(hex)?.map(|channel| to_linear(f64::from(channel) / 255.0));

    let lms = [
        0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b,
        0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b,
        0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b,
    ];
    let [l_, m_, s_] = lms.map(|v| {
        if v < 0.0 {
            -((-v).powf(1.0 / 3.0))
        } else {
            v.powf(1.0 / 3.0)
        }
    });

    let lightness = 0.2104542553 * l_ + 0.7936177850 * m_ - 0.0040720468 * s_;
    let lab_a = 1.9779984951 * l_ - 2.4285922050 * m_ + 0.4505937099 * s_;
    let lab_b = 0.0259040371 * l_ + 0.7827717662 * m_ - 0.8086757660 * s_;

    let chroma = (lab_a.powf(2.0) + lab_b.powf(2.0)).sqrt();
    let hue = if chroma < 0.0001 {
        0.0
    } else {
        wrap_hue(lab_b.atan2(lab_a) * 180.0 / PI)
    };

    Some([clamp(lightness, 0.0, 1.0), chroma, hue])
}
