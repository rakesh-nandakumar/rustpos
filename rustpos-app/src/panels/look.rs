//! What both panels' looks are made of: colours, render hooks and the user menu.

use std::fmt::Write;

use admin::action::Action;
use admin::runtime::Account;
use serde_json::{Map, Value, json};

use services::pwa::pwa_manifest;
use services::theme::theme_palette::{self, FilamentColors, Ramp};

/// `ColorManager::DEFAULT_COLORS`, by the name of the ramp.
const DEFAULT_COLORS: [(&str, &str); 6] = [
    ("danger", "red"),
    ("gray", "zinc"),
    ("info", "blue"),
    ("primary", "amber"),
    ("success", "green"),
    ("warning", "amber"),
];

/// One of Filament's own ramps: `Color::Slate`.
pub fn ramp(name: &str) -> Ramp {
    let ramps = theme_palette::filament_status_colors().0;

    ramps
        .into_iter()
        .find(|(ramp, _)| *ramp == name)
        .map(|(_, ramp)| ramp)
        .unwrap_or_default()
}

/// `AssetManager::renderStyles()`: every colour as CSS variables, Filament's defaults first.
pub fn css(colors: FilamentColors) -> String {
    let mut all: Vec<(&str, Ramp)> = DEFAULT_COLORS
        .iter()
        .map(|(name, color)| (*name, ramp(color)))
        .collect();
    for (name, shades) in colors.0 {
        match all.iter_mut().find(|(known, _)| *known == name) {
            Some((_, known)) => *known = shades,
            None => all.push((name, shades)),
        }
    }

    let (mut root, mut classes) = (String::new(), String::new());
    for (index, (name, shades)) in all.iter().enumerate() {
        let is_own = index >= DEFAULT_COLORS.len();
        if is_own {
            let _ = write!(classes, "\n.fi-color-{name} {{");
        }
        for (shade, color) in shades {
            let _ = write!(root, " --{name}-{shade}:{color};");
            if is_own {
                let _ = write!(classes, " --color-{shade}:var(--{name}-{shade});");
            }
        }
        if is_own {
            classes.push_str(" }");
        }
    }

    format!(":root {{{root} }}{classes}")
}

/// `UiAvatarsProvider`: the initials on the darkest gray.
pub fn avatar(name: &str, gray: &Ramp) -> String {
    let initials: Vec<String> = name
        .trim()
        .split(' ')
        .map(|part| part.chars().take(1).collect())
        .collect();
    let background = gray
        .get(&950)
        .and_then(|color| pwa_manifest::css_color_to_hex(color))
        .unwrap_or_default();

    format!(
        "https://ui-avatars.com/api/?name={}&format=svg&color=FFFFFF&background={}",
        initials.join("+"),
        background.replace('#', "%23"),
    )
}

/// The user menu: `getUserMenuItems()`.
pub fn account(name: &str, email: &str, gray: &Ramp, panel_url: &str) -> Account {
    Account {
        name: name.to_owned(),
        email: email.to_owned(),
        avatar: avatar(name, gray),
        menu: vec![
            Action::make("profile")
                .label("Profile")
                .icon("heroicon-m-user-circle")
                .url(format!("{panel_url}/profile")),
            Action::make("logout")
                .label("Sign out")
                .icon("heroicon-m-arrow-left-end-on-rectangle")
                .url(format!("{panel_url}/logout"))
                .prop("postToUrl", true),
        ],
    }
}

/// `->renderHook(..)`, in the order that the provider registers them.
#[derive(Default)]
pub struct Hooks(Map<String, Value>);

impl Hooks {
    pub fn html(&mut self, hook: &str, html: &str) {
        let before = self.0.get(hook).and_then(Value::as_str).unwrap_or_default();
        self.0.insert(hook.to_owned(), format!("{before}{html}").into());
    }

    /// Draws a view of `resources/views/filament/partials`. One that isn't ported leaves no gap.
    pub fn view(&mut self, hook: &str, partial: &str, data: Value) -> laravel::Result<()> {
        let name = format!("filament.partials.{partial}");
        if laravel::view::exists(&name) {
            let html = laravel::view::view(name, data).render()?.into_string();
            self.html(hook, &html);
        }

        Ok(())
    }

    /// The installable app's own: `PwaManifest`.
    pub async fn pwa(&mut self, till_outbox: bool) -> laravel::Result<()> {
        if pwa_manifest::enabled() {
            self.view("head", "pwa-head", json!({ "pwa": pwa_manifest::head().await? }))?;
            self.view("bodyEnd", "pwa-script", json!({ "till_outbox": till_outbox }))?;
            self.view("topbarEnd", "pwa-install-button", json!({ "placement": "topbar" }))?;
        }

        Ok(())
    }

    /// The hooks that both panels have around the menu and below the page.
    pub fn chrome(&mut self) -> laravel::Result<()> {
        let sidebar = json!({
            "is_sidebar_collapsible_on_desktop": true,
            "is_sidebar_fully_collapsible_on_desktop": true,
        });
        self.view("topbarLogoBefore", "sidebar-collapse-toggle", json!({}))?;
        self.view("sidebarNavStart", "sidebar-nav-search", sidebar)?;
        let year = crate::support::clock::now().year();

        self.view(
            "footer",
            "copyright-footer",
            json!({ "company": "Vellix Global", "year": year }),
        )
    }

    /// The hooks of the page, and those of its `<head>`.
    pub fn finish(mut self) -> (Map<String, Value>, String) {
        let head = self.0.remove("head").and_then(|html| html.as_str().map(str::to_owned));

        (self.0, head.unwrap_or_default())
    }
}
