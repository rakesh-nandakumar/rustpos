//! Port of `App\Support\Theme\ThemeFonts`: the typography library.

use serde::Serialize;
use serde_json::{Map, Value, json};

/// Appended to every stack so emoji render regardless of the chosen family.
const EMOJI: &str = "'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol', 'Noto Color Emoji'";

#[derive(Clone, Copy, Debug, Serialize)]
pub struct Font {
    #[serde(skip)]
    pub key: &'static str,
    pub label: &'static str,
    pub category: &'static str,
    pub family: Option<&'static str>,
    pub stack: &'static str,
    pub bunny: Option<&'static str>,
}

const FONTS: [Font; 26] = [
    Font {
        key: "system",
        label: "System UI",
        category: "Sans",
        family: None,
        stack: "ui-sans-serif, system-ui, -apple-system, sans-serif",
        bunny: None,
    },
    Font {
        key: "inter",
        label: "Inter",
        category: "Sans",
        family: Some("Inter"),
        stack: "'Inter', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("inter:400,500,600,700"),
    },
    Font {
        key: "dm-sans",
        label: "DM Sans",
        category: "Sans",
        family: Some("DM Sans"),
        stack: "'DM Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("dm-sans:400,500,700"),
    },
    Font {
        key: "plus-jakarta-sans",
        label: "Plus Jakarta Sans",
        category: "Sans",
        family: Some("Plus Jakarta Sans"),
        stack: "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("plus-jakarta-sans:400,500,600,700"),
    },
    Font {
        key: "manrope",
        label: "Manrope",
        category: "Sans",
        family: Some("Manrope"),
        stack: "'Manrope', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("manrope:400,500,600,700"),
    },
    Font {
        key: "figtree",
        label: "Figtree",
        category: "Sans",
        family: Some("Figtree"),
        stack: "'Figtree', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("figtree:400,500,600,700"),
    },
    Font {
        key: "outfit",
        label: "Outfit",
        category: "Sans",
        family: Some("Outfit"),
        stack: "'Outfit', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("outfit:400,500,600,700"),
    },
    Font {
        key: "poppins",
        label: "Poppins",
        category: "Sans",
        family: Some("Poppins"),
        stack: "'Poppins', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("poppins:400,500,600,700"),
    },
    Font {
        key: "montserrat",
        label: "Montserrat",
        category: "Sans",
        family: Some("Montserrat"),
        stack: "'Montserrat', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("montserrat:400,500,600,700"),
    },
    Font {
        key: "work-sans",
        label: "Work Sans",
        category: "Sans",
        family: Some("Work Sans"),
        stack: "'Work Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("work-sans:400,500,600,700"),
    },
    Font {
        key: "nunito-sans",
        label: "Nunito Sans",
        category: "Sans",
        family: Some("Nunito Sans"),
        stack: "'Nunito Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("nunito-sans:400,500,600,700"),
    },
    Font {
        key: "rubik",
        label: "Rubik",
        category: "Sans",
        family: Some("Rubik"),
        stack: "'Rubik', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("rubik:400,500,600,700"),
    },
    Font {
        key: "source-sans-3",
        label: "Source Sans 3",
        category: "Sans",
        family: Some("Source Sans 3"),
        stack: "'Source Sans 3', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("source-sans-3:400,500,600,700"),
    },
    Font {
        key: "ibm-plex-sans",
        label: "IBM Plex Sans",
        category: "Sans",
        family: Some("IBM Plex Sans"),
        stack: "'IBM Plex Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("ibm-plex-sans:400,500,600,700"),
    },
    Font {
        key: "space-grotesk",
        label: "Space Grotesk",
        category: "Sans",
        family: Some("Space Grotesk"),
        stack: "'Space Grotesk', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("space-grotesk:400,500,600,700"),
    },
    Font {
        key: "lato",
        label: "Lato",
        category: "Sans",
        family: Some("Lato"),
        stack: "'Lato', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("lato:400,700"),
    },
    Font {
        key: "open-sans",
        label: "Open Sans",
        category: "Sans",
        family: Some("Open Sans"),
        stack: "'Open Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("open-sans:400,500,600,700"),
    },
    Font {
        key: "roboto",
        label: "Roboto",
        category: "Sans",
        family: Some("Roboto"),
        stack: "'Roboto', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("roboto:400,500,700"),
    },
    Font {
        key: "karla",
        label: "Karla",
        category: "Sans",
        family: Some("Karla"),
        stack: "'Karla', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("karla:400,500,600,700"),
    },
    Font {
        key: "public-sans",
        label: "Public Sans",
        category: "Sans",
        family: Some("Public Sans"),
        stack: "'Public Sans', ui-sans-serif, system-ui, sans-serif",
        bunny: Some("public-sans:400,500,600,700"),
    },
    Font {
        key: "playfair-display",
        label: "Playfair Display",
        category: "Serif",
        family: Some("Playfair Display"),
        stack: "'Playfair Display', ui-serif, Georgia, serif",
        bunny: Some("playfair-display:400,500,600,700"),
    },
    Font {
        key: "merriweather",
        label: "Merriweather",
        category: "Serif",
        family: Some("Merriweather"),
        stack: "'Merriweather', ui-serif, Georgia, serif",
        bunny: Some("merriweather:400,700"),
    },
    Font {
        key: "lora",
        label: "Lora",
        category: "Serif",
        family: Some("Lora"),
        stack: "'Lora', ui-serif, Georgia, serif",
        bunny: Some("lora:400,500,600,700"),
    },
    Font {
        key: "source-serif-4",
        label: "Source Serif 4",
        category: "Serif",
        family: Some("Source Serif 4"),
        stack: "'Source Serif 4', ui-serif, Georgia, serif",
        bunny: Some("source-serif-4:400,600,700"),
    },
    Font {
        key: "ibm-plex-mono",
        label: "IBM Plex Mono",
        category: "Mono",
        family: Some("IBM Plex Mono"),
        stack: "'IBM Plex Mono', ui-monospace, monospace",
        bunny: Some("ibm-plex-mono:400,500,600"),
    },
    Font {
        key: "jetbrains-mono",
        label: "JetBrains Mono",
        category: "Mono",
        family: Some("JetBrains Mono"),
        stack: "'JetBrains Mono', ui-monospace, monospace",
        bunny: Some("jetbrains-mono:400,500,700"),
    },
];

pub const DEFAULT_BODY: &str = "inter";

/// Radius options offered in the UI: key, label, `--radius` value.
pub const RADII: [(&str, &str, &str); 6] = [
    ("none", "Sharp", "0rem"),
    ("xs", "Subtle", "0.25rem"),
    ("sm", "Small", "0.375rem"),
    ("md", "Medium", "0.5rem"),
    ("lg", "Large", "0.75rem"),
    ("xl", "Extra large", "1rem"),
];

pub const DEFAULT_RADIUS: &str = "md";

/// Global type scale: key, label, root font size.
pub const SCALES: [(&str, &str, &str); 4] = [
    ("compact", "Compact", "15px"),
    ("default", "Default", "16px"),
    ("comfortable", "Comfortable", "17px"),
    ("large", "Large", "18px"),
];

pub const DEFAULT_SCALE: &str = "default";

fn font(key: &str) -> Option<&'static Font> {
    FONTS.iter().find(|font| font.key == key)
}

pub fn all() -> Map<String, Value> {
    FONTS.iter().map(|font| (font.key.to_owned(), json!(font))).collect()
}

pub fn has(key: &str) -> bool {
    font(key).is_some()
}

/// A font key's full CSS font stack, falling back to the default.
pub fn stack(key: Option<&str>) -> String {
    let font = key
        .and_then(font)
        .or_else(|| self::font(DEFAULT_BODY))
        .expect("the default font exists");

    format!("{}, {EMOJI}", font.stack)
}

/// The bunny.net descriptor for a key, or `None` for system fonts.
pub fn bunny(key: Option<&str>) -> Option<String> {
    key.and_then(font).and_then(|font| font.bunny).map(str::to_owned)
}

fn option(options: &[(&str, &str, &'static str)], key: Option<&str>, default: &str) -> String {
    let find = |key: &str| options.iter().find(|option| option.0 == key);

    key.and_then(find)
        .or_else(|| find(default))
        .expect("the default exists")
        .2
        .to_owned()
}

pub fn radius(key: Option<&str>) -> String {
    option(&RADII, key, DEFAULT_RADIUS)
}

pub fn scale(key: Option<&str>) -> String {
    option(&SCALES, key, DEFAULT_SCALE)
}

/// The shape of the Inertia prop that drives the typography controls.
pub fn catalogue() -> Value {
    let options = |options: &[(&str, &str, &str)]| -> Vec<Value> {
        options
            .iter()
            .map(|(key, label, value)| json!({ "key": key, "label": label, "value": value }))
            .collect()
    };

    json!({
        "fonts": FONTS
            .iter()
            .map(|font| json!({ "key": font.key, "label": font.label, "category": font.category, "stack": font.stack }))
            .collect::<Vec<_>>(),
        "radii": options(&RADII),
        "scales": options(&SCALES),
    })
}
