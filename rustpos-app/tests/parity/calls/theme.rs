use app::services::theme::theme_palette::{self as palette, PaletteSpec};
use app::services::theme::{tenant_theme, theme_fonts as fonts, theme_presets as presets};
use serde_json::Value;

use super::json;
use crate::args::Args;

fn optional(args: &Args, index: usize, name: &str) -> Option<String> {
    args.to(index, name)
}

pub async fn palette(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let spec = || args.to::<PaletteSpec>(0, "spec");

    match method {
        "light" => json(Ok(palette::light(&spec()))),
        "dark" => json(Ok(palette::dark(&spec()))),
        "filamentPrimary" => json(Ok(palette::filament_primary(&spec()))),
        "filamentGray" => json(Ok(palette::filament_gray(&spec()))),
        "filament" => json(Ok(palette::filament(&spec()))),
        "filamentStatusColors" => json(Ok(palette::filament_status_colors())),
        "swatches" => json(Ok(palette::swatches(&spec()))),
        "loginPanelFromHex" => json(Ok(palette::login_panel_from_hex(&args.text(0, "hex")))),
        "hexToOklch" => json(Ok(palette::hex_to_oklch(&args.text(0, "hex")))),
        _ => None,
    }
}

pub async fn fonts(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let key = || optional(args, 0, "key");

    match method {
        "all" => json(Ok(fonts::all())),
        "has" => json(Ok(fonts::has(&args.text(0, "key")))),
        "stack" => json(Ok(fonts::stack(key().as_deref()))),
        "bunny" => json(Ok(fonts::bunny(key().as_deref()))),
        "radius" => json(Ok(fonts::radius(key().as_deref()))),
        "scale" => json(Ok(fonts::scale(key().as_deref()))),
        "catalogue" => json(Ok(fonts::catalogue())),
        _ => None,
    }
}

pub async fn presets(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let key = || optional(args, 0, "key");

    match method {
        "catalogue" => json(Ok(presets::catalogue())),
        "groups" => json(Ok(presets::groups())),
        "has" => json(Ok(presets::has(key().as_deref()))),
        "keys" => json(Ok(presets::keys())),
        "spec" => json(Ok(presets::spec(key().as_deref()))),
        "name" => json(Ok(presets::name(key().as_deref()))),
        "tokens" => json(Ok(presets::tokens(key().as_deref()))),
        "previewSets" => json(Ok(presets::preview_sets())),
        _ => None,
    }
}

/// PHP runs these on the instance that the setup binds, and ignores arguments that the method
/// doesn't take. So a step names the instance's theme and branding as its arguments.
pub async fn tenant(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method == "previewColourVars" {
        return json(Ok(tenant_theme::preview_colour_vars(&args.text(0, "presetKey"))));
    }
    if method == "fromSettings" {
        return json(Ok(tenant_theme::from_settings(args.get(0, "settings"))));
    }
    let theme = tenant_theme::TenantTheme::new(args.get(0, "theme").clone(), args.get(1, "branding").clone());

    match method {
        "presetKey" => json(Ok(theme.preset_key())),
        "tokens" => json(Ok(theme.tokens())),
        "typography" => json(Ok(theme.typography())),
        "fontUrl" => json(Ok(theme.font_url())),
        "filamentColors" => json(Ok(theme.filament_colors())),
        "previewVariables" => json(Ok(theme.preview_variables())),
        "css" => json(Ok(theme.css())),
        "toArray" => json(Ok(theme.to_array())),
        _ => None,
    }
}
