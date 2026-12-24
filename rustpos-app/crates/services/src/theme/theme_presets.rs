//! Port of `App\Support\Theme\ThemePresets`: the pre-built theme library.

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::tenant_theme;
use super::theme_palette::{self as palette, PaletteSpec, Tokens};

/// Matches the palette the app already shipped, so an unset tenant sees no change.
pub const DEFAULT_KEY: &str = "corporate-blue";

/// key, name, group, hue, chroma, primary_l, neutral_hue, neutral_chroma, sidebar.
type Preset = (
    &'static str,
    &'static str,
    &'static str,
    f64,
    f64,
    f64,
    Option<f64>,
    Option<f64>,
    &'static str,
);

const PRESETS: [Preset; 30] = [
    (
        "corporate-blue",
        "Corporate Blue",
        "Blue & Indigo",
        258.0,
        0.19,
        0.52,
        None,
        None,
        "dark",
    ),
    (
        "ocean-deep",
        "Ocean Deep",
        "Blue & Indigo",
        240.0,
        0.17,
        0.48,
        None,
        None,
        "deep",
    ),
    (
        "sky-breeze",
        "Sky Breeze",
        "Blue & Indigo",
        228.0,
        0.16,
        0.56,
        None,
        None,
        "light",
    ),
    (
        "steel-navy",
        "Steel Navy",
        "Blue & Indigo",
        250.0,
        0.1,
        0.45,
        None,
        Some(0.012),
        "ink",
    ),
    (
        "arctic-frost",
        "Arctic Frost",
        "Blue & Indigo",
        215.0,
        0.08,
        0.5,
        Some(220.0),
        None,
        "light",
    ),
    (
        "midnight-indigo",
        "Midnight Indigo",
        "Blue & Indigo",
        278.0,
        0.19,
        0.5,
        None,
        None,
        "ink",
    ),
    (
        "royal-violet",
        "Royal Violet",
        "Purple & Pink",
        295.0,
        0.19,
        0.52,
        None,
        None,
        "deep",
    ),
    (
        "plum-orchid",
        "Plum Orchid",
        "Purple & Pink",
        320.0,
        0.18,
        0.54,
        None,
        None,
        "deep",
    ),
    (
        "lavender-haze",
        "Lavender Haze",
        "Purple & Pink",
        292.0,
        0.12,
        0.56,
        Some(290.0),
        Some(0.012),
        "light",
    ),
    (
        "blush-pink",
        "Blush Pink",
        "Purple & Pink",
        350.0,
        0.15,
        0.55,
        Some(350.0),
        Some(0.012),
        "light",
    ),
    (
        "magenta-pop",
        "Magenta Pop",
        "Purple & Pink",
        340.0,
        0.2,
        0.55,
        None,
        None,
        "ink",
    ),
    (
        "aubergine",
        "Aubergine",
        "Purple & Pink",
        310.0,
        0.13,
        0.45,
        Some(305.0),
        Some(0.012),
        "deep",
    ),
    (
        "emerald-clean",
        "Emerald Clean",
        "Green & Teal",
        158.0,
        0.15,
        0.52,
        Some(160.0),
        None,
        "deep",
    ),
    (
        "forest-pine",
        "Forest Pine",
        "Green & Teal",
        148.0,
        0.11,
        0.45,
        Some(150.0),
        Some(0.012),
        "ink",
    ),
    (
        "teal-lagoon",
        "Teal Lagoon",
        "Green & Teal",
        195.0,
        0.13,
        0.52,
        Some(200.0),
        None,
        "deep",
    ),
    (
        "mint-fresh",
        "Mint Fresh",
        "Green & Teal",
        168.0,
        0.12,
        0.58,
        Some(170.0),
        Some(0.012),
        "light",
    ),
    (
        "sage-calm",
        "Sage Calm",
        "Green & Teal",
        140.0,
        0.07,
        0.5,
        Some(140.0),
        Some(0.014),
        "light",
    ),
    (
        "cyan-electric",
        "Cyan Electric",
        "Green & Teal",
        210.0,
        0.15,
        0.55,
        Some(210.0),
        None,
        "ink",
    ),
    (
        "amber-glow",
        "Amber Glow",
        "Warm & Earth",
        70.0,
        0.15,
        0.62,
        Some(75.0),
        None,
        "ink",
    ),
    (
        "sunset-orange",
        "Sunset Orange",
        "Warm & Earth",
        45.0,
        0.17,
        0.55,
        Some(50.0),
        None,
        "ink",
    ),
    (
        "terracotta",
        "Terracotta",
        "Warm & Earth",
        40.0,
        0.12,
        0.52,
        Some(45.0),
        Some(0.014),
        "deep",
    ),
    (
        "crimson-bold",
        "Crimson Bold",
        "Warm & Earth",
        22.0,
        0.19,
        0.52,
        Some(25.0),
        None,
        "ink",
    ),
    (
        "burgundy-wine",
        "Burgundy Wine",
        "Warm & Earth",
        15.0,
        0.13,
        0.45,
        Some(18.0),
        Some(0.012),
        "deep",
    ),
    (
        "desert-sand",
        "Desert Sand",
        "Warm & Earth",
        62.0,
        0.09,
        0.55,
        Some(68.0),
        Some(0.016),
        "light",
    ),
    (
        "minimal-slate",
        "Minimal Slate",
        "Neutral & Mono",
        250.0,
        0.045,
        0.45,
        None,
        Some(0.008),
        "ink",
    ),
    (
        "graphite-mono",
        "Graphite Mono",
        "Neutral & Mono",
        265.0,
        0.02,
        0.38,
        None,
        Some(0.004),
        "ink",
    ),
    (
        "warm-stone",
        "Warm Stone",
        "Neutral & Mono",
        65.0,
        0.035,
        0.42,
        Some(70.0),
        Some(0.01),
        "light",
    ),
    (
        "paper-white",
        "Paper White",
        "Neutral & Mono",
        250.0,
        0.06,
        0.4,
        None,
        Some(0.005),
        "light",
    ),
    (
        "charcoal-ink",
        "Charcoal Ink",
        "Neutral & Mono",
        240.0,
        0.03,
        0.32,
        None,
        Some(0.006),
        "ink",
    ),
    (
        "gunmetal",
        "Gunmetal",
        "Neutral & Mono",
        225.0,
        0.055,
        0.48,
        Some(230.0),
        Some(0.009),
        "dark",
    ),
];

/// The light and dark token sets of one theme.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct TokenSets {
    pub light: Tokens,
    pub dark: Tokens,
}

fn find(key: &str) -> Option<&'static Preset> {
    PRESETS.iter().find(|preset| preset.0 == key)
}

fn to_spec(preset: &Preset) -> PaletteSpec {
    let &(_, name, group, hue, chroma, primary_l, neutral_hue, neutral_chroma, sidebar) = preset;

    PaletteSpec {
        name: Some(name.into()),
        group: Some(group.into()),
        hue: Some(hue),
        chroma: Some(chroma),
        primary_l: Some(primary_l),
        neutral_hue,
        neutral_chroma,
        accent_hue: None,
        sidebar: Some(sidebar.into()),
    }
}

/// Every preset, expanded into what the Theme Manager needs.
pub fn catalogue() -> Vec<Value> {
    PRESETS
        .iter()
        .map(|preset| {
            let spec = to_spec(preset);

            json!({
                "key": preset.0,
                "name": preset.1,
                "group": preset.2,
                "swatches": palette::swatches(&spec),
                "tokens": { "light": palette::light(&spec), "dark": palette::dark(&spec) },
            })
        })
        .collect()
}

/// The group names, in declaration order.
pub fn groups() -> Vec<String> {
    let mut groups: Vec<String> = Vec::new();
    for preset in &PRESETS {
        if !groups.iter().any(|group| group == preset.2) {
            groups.push(preset.2.into());
        }
    }

    groups
}

pub fn has(key: Option<&str>) -> bool {
    key.and_then(find).is_some()
}

pub fn keys() -> Vec<String> {
    PRESETS.iter().map(|preset| preset.0.into()).collect()
}

/// A preset key's spec, falling back to the default.
pub fn spec(key: Option<&str>) -> PaletteSpec {
    to_spec(
        key.and_then(find)
            .or_else(|| find(DEFAULT_KEY))
            .expect("the default preset exists"),
    )
}

pub fn name(key: Option<&str>) -> String {
    spec(key).name.unwrap_or_default()
}

pub fn tokens(key: Option<&str>) -> TokenSets {
    let spec = spec(key);

    TokenSets {
        light: palette::light(&spec),
        dark: palette::dark(&spec),
    }
}

/// The colour variable sets of every preset, by key, for the live preview.
pub fn preview_sets() -> serde_json::Map<String, Value> {
    PRESETS
        .iter()
        .map(|preset| (preset.0.to_owned(), json!(tenant_theme::preview_colour_vars(preset.0))))
        .collect()
}
