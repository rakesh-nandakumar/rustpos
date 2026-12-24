//! Port of `App\Support\Theme\TenantTheme`: a tenant's saved theme as CSS, ramps and props.

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::theme_fonts as fonts;
use super::theme_palette::{self as palette, FilamentColors, Tokens, token};
use super::theme_presets::{self as presets, TokenSets};

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct TenantTheme {
    /// The `theme` section of `TenantSetting::toNestedArray()`.
    pub theme: Value,
    /// The `branding` section, for the panel colour override.
    pub branding: Value,
}

/// PHP's `(string) ($section[$key] ?? '')`, `None` for a missing or null value.
fn text(section: &Value, key: &str) -> Option<String> {
    match section.get(key)? {
        Value::Null => None,
        Value::String(text) => Some(text.clone()),
        Value::Bool(value) => Some(if *value { "1" } else { "" }.into()),
        value => Some(value.to_string()),
    }
}

/// The colour-only variable sets for a preset key.
pub fn preview_colour_vars(preset_key: &str) -> TokenSets {
    let TokenSets { mut light, mut dark } = presets::tokens(Some(preset_key));

    for (name, shades) in palette::filament(&presets::spec(Some(preset_key))).0 {
        for (shade, value) in shades {
            light.insert(format!("--{name}-{shade}"), json!(value));
            dark.insert(format!("--{name}-{shade}"), json!(value));
        }
    }

    let card = json!(token(&light, "--card"));
    light.insert("--color-white".into(), card);
    dark.insert("--color-white".into(), json!("#fff"));
    let ramp = dark_ramp(&dark);
    dark.extend(ramp);

    TokenSets { light, dark }
}

/// Build from a nested settings array.
pub fn from_settings(settings: &Value) -> TenantTheme {
    let section = |key| {
        settings
            .get(key)
            .filter(|value| !value.is_null())
            .cloned()
            .unwrap_or_else(|| json!([]))
    };

    TenantTheme {
        theme: section("theme"),
        branding: section("branding"),
    }
}

impl TenantTheme {
    pub fn new(theme: Value, branding: Value) -> Self {
        Self { theme, branding }
    }

    pub fn preset_key(&self) -> String {
        text(&self.theme, "preset")
            .filter(|key| presets::has(Some(key)))
            .unwrap_or_else(|| presets::DEFAULT_KEY.into())
    }

    fn font_key(&self) -> String {
        text(&self.theme, "font_body")
            .filter(|key| fonts::has(key))
            .unwrap_or_else(|| fonts::DEFAULT_BODY.into())
    }

    fn heading_font_key(&self) -> Option<String> {
        text(&self.theme, "font_heading").filter(|key| fonts::has(key))
    }

    fn with_panel_override(&self, sets: &mut TokenSets) {
        let color = text(&self.branding, "panel_color").unwrap_or_default();
        let color = color.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']);
        if color.is_empty() {
            return;
        }
        if let Some(panel) = palette::login_panel_from_hex(color) {
            sets.light.extend(panel.clone());
            sets.dark.extend(panel);
        }
    }

    /// Token sets with the branding panel override folded in.
    pub fn tokens(&self) -> TokenSets {
        let mut tokens = presets::tokens(Some(&self.preset_key()));
        self.with_panel_override(&mut tokens);

        tokens
    }

    /// Typography tokens, applied identically in light and dark mode.
    pub fn typography(&self) -> Tokens {
        let font = self.font_key();
        let heading = self.heading_font_key().unwrap_or_else(|| font.clone());

        [
            ("--font-sans-family", fonts::stack(Some(&font))),
            ("--font-heading-family", fonts::stack(Some(&heading))),
            ("--radius", fonts::radius(text(&self.theme, "radius").as_deref())),
            ("--root-font-size", fonts::scale(text(&self.theme, "scale").as_deref())),
            ("--radius-sm", "calc(var(--radius) * 0.5)".into()),
            ("--radius-md", "calc(var(--radius) * 0.75)".into()),
            ("--radius-lg", "var(--radius)".into()),
            ("--radius-xl", "calc(var(--radius) * 1.5)".into()),
            ("--radius-2xl", "calc(var(--radius) * 2)".into()),
        ]
        .into_iter()
        .map(|(name, value)| (name.to_owned(), Value::String(value)))
        .collect()
    }

    /// The stylesheet URL for the selected families, or `None` for system fonts.
    pub fn font_url(&self) -> Option<String> {
        let mut families: Vec<String> = Vec::new();
        for key in [Some(self.font_key()), self.heading_font_key()] {
            if let Some(family) = fonts::bunny(key.as_deref())
                && !families.contains(&family)
            {
                families.push(family);
            }
        }

        (!families.is_empty()).then(|| format!("https://fonts.bunny.net/css?family={}", families.join("|")))
    }

    /// The preset's brand and neutral ramps for Filament's colour registry.
    pub fn filament_colors(&self) -> FilamentColors {
        palette::filament(&presets::spec(Some(&self.preset_key())))
    }

    /// Every custom property the live preview needs, per mode.
    pub fn preview_variables(&self) -> TokenSets {
        let mut sets = preview_colour_vars(&self.preset_key());
        self.with_panel_override(&mut sets);

        let typography = self.typography();
        sets.light.extend(typography.clone());
        sets.dark.extend(typography);

        sets
    }

    /// The `<style>` body injected into the document head.
    pub fn css(&self) -> String {
        let TokenSets { light, dark } = self.tokens();
        let mut root = light.clone();
        root.extend(self.typography());

        format!(
            ":root{{{}}}.dark{{{}}}html{{font-size:var(--root-font-size);}}{}",
            declarations(&root),
            declarations(&dark),
            filament_css(&light, &dark),
        )
    }

    /// The shape shared to the frontend on every tenant request.
    pub fn to_array(&self) -> Value {
        let preset = self.preset_key();
        let raw = |key, default: &str| {
            self.theme
                .get(key)
                .filter(|value| !value.is_null())
                .cloned()
                .unwrap_or_else(|| json!(default))
        };

        json!({
            "preset": preset,
            "preset_name": presets::name(Some(&preset)),
            "font_body": self.font_key(),
            "font_heading": self.heading_font_key(),
            "radius": raw("radius", fonts::DEFAULT_RADIUS),
            "scale": raw("scale", fonts::DEFAULT_SCALE),
        })
    }
}

fn filament_css(light: &Tokens, dark: &Tokens) -> String {
    format!(
        ":root{{--color-white:{};}}.dark{{{}}}{TYPE_CSS}{}{AUTH_CSS}",
        sanitise(token(light, "--card")),
        declarations(&dark_ramp(dark)),
        sidebar_css(),
    )
}

const TYPE_CSS: &str = ".fi-body{font-family:var(--font-sans-family);}\
.fi-body :is(.fi-header-heading,.fi-section-header-heading,\
.fi-simple-header-heading,.fi-modal-heading,.fi-logo)\
{font-family:var(--font-heading-family);}";

fn dark_ramp(dark: &Tokens) -> Tokens {
    [
        ("--gray-50", "--foreground"),
        ("--gray-100", "--foreground"),
        ("--gray-200", "--secondary-foreground"),
        ("--gray-300", "--secondary-foreground"),
        ("--gray-400", "--muted-foreground"),
        ("--gray-500", "--muted-foreground"),
        ("--gray-600", "--border"),
        ("--gray-700", "--border"),
        ("--gray-800", "--secondary"),
        ("--gray-900", "--card"),
        ("--gray-950", "--background"),
    ]
    .into_iter()
    .map(|(shade, from)| (shade.to_owned(), json!(token(dark, from))))
    .collect()
}

const AUTH_CSS: &str = ".fi-body .fi-simple-layout{background-color:var(--login-panel);}\
.fi-body .fi-simple-layout .fi-copyright-footer p{color:var(--login-panel-muted);}";

const SIDEBAR_RULES: [(&str, &str); 9] = [
    (
        ".fi-body .fi-sidebar, .fi-body .fi-sidebar.fi-sidebar-open, .fi-body .fi-sidebar .fi-sidebar-header",
        "background-color:var(--sidebar);--tw-ring-color:var(--sidebar-border);",
    ),
    (".fi-body .fi-sidebar .fi-logo", "color:var(--sidebar-foreground);"),
    (
        ".fi-body .fi-sidebar-item-btn > .fi-sidebar-item-label",
        "color:var(--sidebar-foreground);",
    ),
    (
        ".fi-body .fi-sidebar-item-btn > .fi-icon",
        "color:color-mix(in oklab, var(--sidebar-foreground) 70%, transparent);",
    ),
    (
        ".fi-body .fi-sidebar .fi-sidebar-group-label",
        "color:color-mix(in oklab, var(--sidebar-foreground) 65%, transparent);",
    ),
    (
        ".fi-body .fi-sidebar-item.fi-active > .fi-sidebar-item-btn",
        "background-color:var(--sidebar-accent);",
    ),
    (
        ".fi-body .fi-sidebar-item.fi-active > .fi-sidebar-item-btn > .fi-sidebar-item-label, .fi-body .fi-sidebar-item.fi-active > .fi-sidebar-item-btn > .fi-icon",
        "color:var(--sidebar-accent-foreground);",
    ),
    (
        ".fi-body .fi-sidebar-item.fi-sidebar-item-has-url > .fi-sidebar-item-btn:hover, .fi-body .fi-sidebar-item.fi-sidebar-item-has-url > .fi-sidebar-item-btn:focus-visible",
        "background-color:color-mix(in oklab, var(--sidebar-accent) 60%, transparent);",
    ),
    (
        "@media(min-width:64rem)",
        ".fi-body .fi-sidebar{background-color:var(--sidebar);}",
    ),
];

fn sidebar_css() -> String {
    SIDEBAR_RULES
        .iter()
        .map(|(selector, body)| format!("{selector}{{{body}}}"))
        .collect()
}

fn declarations(declarations: &Tokens) -> String {
    declarations
        .iter()
        .map(|(property, value)| format!("{property}:{};", sanitise(value.as_str().unwrap_or_default())))
        .collect()
}

fn sanitise(value: &str) -> String {
    value.replace(['<', '>', '{', '}', ';'], "")
}
