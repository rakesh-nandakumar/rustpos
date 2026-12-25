//! Filament's Blade components that the views call, such as `filament.icon({..})`: the same
//! elements, classes and Alpine attributes as `vendor/filament/support/resources/views/components`.
//!
//! The shades that a color takes depend on the panel's palette, which the browser has, so a class
//! list holds `fi-color(button:primary)` and `ui/colors.ts` writes the classes for it.

mod tag;

use std::sync::{Arc, LazyLock};

use minijinja::value::{Kwargs, Object};
use minijinja::{Environment, Error, ErrorKind, State, Value};
use serde_json::Map;

use crate::php::text;
use tag::{Classes, Tag};

/// The heroicons that the PHP app names, each as `[attributes, paths]`: written by
/// `migration/tools/copy-assets.mjs`, the same set that the React screens draw.
static ICONS: LazyLock<Map<String, serde_json::Value>> =
    LazyLock::new(|| serde_json::from_str(include_str!("icons.json")).expect("copy-assets writes valid JSON"));

const SPINNER: &str = "<path clip-rule=\"evenodd\" d=\"M12 19C15.866 19 19 15.866 19 12C19 8.13401 15.866 5 12 5C8.13401 5 5 8.13401 5 12C5 15.866 8.13401 19 12 19ZM12 22C17.5228 22 22 17.5228 22 12C22 6.47715 17.5228 2 12 2C6.47715 2 2 6.47715 2 12C2 17.5228 6.47715 22 12 22Z\" fill-rule=\"evenodd\" fill=\"currentColor\" opacity=\"0.2\"></path><path d=\"M2 12C2 6.47715 6.47715 2 12 2V5C8.13401 5 5 8.13401 5 12H2Z\" fill=\"currentColor\"></path>";

pub fn add(environment: &mut Environment<'_>) {
    environment.add_global("filament", Value::from_object(Filament));
    environment.add_filter("heroicon", |name: &Value, set: &str| heroicon(name, set));
}

#[derive(Debug)]
struct Filament;

impl Object for Filament {
    fn call_method(self: &Arc<Self>, state: &State<'_, '_>, method: &str, args: &[Value]) -> Result<Value, Error> {
        // `{% call %}` gives its block last; a tag that closes itself has none.
        let (tag, block) = match args {
            [] => (Value::UNDEFINED, None),
            [only] if only.is_kwargs() => (Value::UNDEFINED, Some(only)),
            [tag] => (tag.clone(), None),
            [tag, block] => (tag.clone(), Some(block)),
            _ => return Err(Error::from(ErrorKind::TooManyArguments)),
        };
        let slot = match block {
            Some(block) => text(&content(block, state)?),
            None => String::new(),
        };
        let mut tag = Tag::new(&tag)?;

        let html = match method {
            // The screen already draws the element of a widget or a page, and a field's wrapper.
            "widget" | "panel_page" | "panel_page_simple" => slot,
            "dynamic" if tag.text("component") == "field-wrapper" => slot,
            // `<x-filament-actions::modals>`: the screen draws the open modals.
            "actions_modals" => String::new(),
            "icon" => icon(&mut tag)?,
            "svg" => svg(&mut tag)?,
            "loading_indicator" => spinner(&mut tag),
            "button" => button(&mut tag, &slot)?,
            "icon_button" => icon_button(&mut tag)?,
            "badge" => badge(&mut tag, &slot)?,
            "section" => section(&mut tag, &slot)?,
            "callout" => callout(&mut tag)?,
            "modal" => modal(&mut tag, &slot)?,
            "tabs" => tabs(&mut tag, &slot),
            "tabs_item" => tabs_item(&mut tag, &slot)?,
            "input" => input(&mut tag),
            "input_checkbox" => checkbox(&mut tag),
            "input_select" => select(&mut tag, &slot),
            "input_wrapper" => input_wrapper(&mut tag, &slot)?,
            _ => return Err(Error::from(ErrorKind::UnknownMethod)),
        };

        Ok(Value::from_safe_string(html))
    }
}

/// What stands between the tags: `{{ $slot }}`.
fn content(block: &Value, state: &State<'_, '_>) -> Result<Value, Error> {
    Kwargs::try_from(block.clone())?
        .get::<Value>("caller")?
        .call(state, &[])
}

/// `Heroicon::tryFrom($name)?->getIconForSize(..)`: the drawing in the set `m` (20px) or `c` (16px),
/// or null when the name isn't one of Heroicon's cases.
pub fn heroicon(name: &Value, set: &str) -> Value {
    let name = text(name);
    let drawing = match name.starts_with("o-") {
        true => name,
        false => format!("{set}-{name}"),
    };

    match ICONS.contains_key(&drawing) {
        true => Value::from(format!("heroicon-{drawing}")),
        false => Value::from(()),
    }
}

/// `<x-filament::icon>`: the heroicon's SVG, with Filament's classes and the tag's other attributes.
fn icon(tag: &mut Tag) -> Result<String, Error> {
    let name = tag.text("icon");
    if name.is_empty() {
        return Ok(String::new());
    }
    let size = tag.text_or("size", "md");
    tag.class(&["fi-icon", &format!("fi-size-{size}")]);

    drawing(&name, tag)
}

/// `@svg($icon, $class)`: the drawing with only the classes that it's given.
fn svg(tag: &mut Tag) -> Result<String, Error> {
    let name = tag.text("icon");

    drawing(&name, tag)
}

fn drawing(name: &str, tag: &Tag) -> Result<String, Error> {
    let unknown = || Error::new(ErrorKind::InvalidOperation, format!("unknown icon {name}"));
    let found = ICONS.get(name.trim_start_matches("heroicon-")).ok_or_else(unknown)?;
    let (drawing, paths) = (
        found[0].as_object().ok_or_else(unknown)?,
        found[1].as_str().ok_or_else(unknown)?,
    );
    let drawing: String = drawing
        .iter()
        .map(|(attribute, value)| tag::attribute(attribute, value.as_str().unwrap_or_default()))
        .collect();

    Ok(format!(
        "<svg{}{drawing}{}>{paths}</svg>",
        tag.class_attribute(),
        tag.others()
    ))
}

/// `generate_icon_html($icon, attributes: ..)`: nothing without an icon.
fn small_icon(name: &str, size: &str, class: &str, others: &[(&str, &str)]) -> Result<String, Error> {
    if name.is_empty() {
        return Ok(String::new());
    }
    let mut tag = Tag::default();
    tag.class(&["fi-icon", &format!("fi-size-{size}"), class]);
    for (attribute, value) in others {
        tag.set(attribute, value);
    }

    drawing(name, &tag)
}

fn spinner(tag: &mut Tag) -> String {
    let size = tag.text_or("size", "md");
    tag.class(&["fi-icon", "fi-loading-indicator", &format!("fi-size-{size}")]);

    format!(
        "<svg fill=\"none\" viewBox=\"0 0 24 24\" xmlns=\"http://www.w3.org/2000/svg\" aria-hidden=\"true\"{}{}>{SPINNER}</svg>",
        tag.class_attribute(),
        tag.others(),
    )
}

/// What a button or a badge shows before or after its label: the icon and, while its own request
/// runs, a spinner in its place.
fn waiting_icon(icon: &str, size: &str, target: Option<&str>) -> Result<String, Error> {
    let Some(target) = target else {
        return small_icon(icon, size, "", &[]);
    };
    let waits = [("wire:loading.remove.delay.default", ""), ("wire:target", target)];
    let mut spinning = Tag::default();
    spinning.set("wire:loading.delay.default", "");
    spinning.set("wire:target", target);
    spinning.set_prop("size", size);

    Ok(small_icon(icon, size, "", &waits)? + &spinner(&mut spinning))
}

/// The first `wire:target` or `wire:click` that has a value: whose request the element waits for.
fn wire_target(tag: &Tag) -> Option<String> {
    tag.attributes()
        .find(|(name, value)| (name.starts_with("wire:target") || name.starts_with("wire:click")) && !value.is_empty())
        .map(|(_, value)| value.to_owned())
}

fn color(component: &str, color: &str) -> String {
    format!("fi-color({component}:{color})")
}

/// `<x-filament::button>`.
fn button(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let element = tag.text_or("tag", "button");
    let size = tag.text_or("size", "md");
    let icon = tag.text("icon");
    let small = matches!(size.as_str(), "xs" | "sm");
    let icon_size = tag.text_or("iconSize", if small { "sm" } else { "md" });
    let is_outlined = tag.flag("outlined");
    let is_disabled = tag.flag("disabled");
    let is_after = tag.text("iconPosition") == "after";
    let name = tag.text_or("color", "primary");
    let badge = tag.html("badge");
    let badge_color = tag.text_or("badgeColor", "primary");
    let kind = tag.text_or("type", "button");
    let target = wire_target(tag);

    let classes = Classes::new()
        .with("fi-btn")
        .when(is_disabled, "fi-disabled")
        .when(is_outlined, "fi-outlined")
        .with(&format!("fi-size-{size}"))
        .with(&color(if is_outlined { "outlinedButton" } else { "button" }, &name));
    tag.class(&[&classes.0]);
    disable(tag, is_disabled);
    pressed(tag, &element, &kind, target.as_deref());

    let drawn = waiting_icon(&icon, &icon_size, target.as_deref())?;
    let (before, after) = if is_after {
        ("", drawn.as_str())
    } else {
        (drawn.as_str(), "")
    };
    let badge = match badge.is_empty() {
        true => String::new(),
        false => format!(
            "<div class=\"fi-btn-badge-ctn\"><span class=\"{} fi-badge fi-size-xs\">{badge}</span></div>",
            color("badge", &badge_color),
        ),
    };

    Ok(format!(
        "<{element}{}{}>{before}{slot}{after}{badge}</{element}>",
        tag.class_attribute(),
        tag.others()
    ))
}

/// `<x-filament::icon-button>`.
fn icon_button(tag: &mut Tag) -> Result<String, Error> {
    let element = tag.text_or("tag", "button");
    let size = tag.text_or("size", "md");
    let default_size = match size.as_str() {
        "xs" => "sm",
        "lg" | "xl" => "lg",
        _ => "md",
    };
    let icon_size = tag.text_or("iconSize", default_size);
    let (icon, label, kind) = (tag.text("icon"), tag.text("label"), tag.text_or("type", "button"));
    let is_disabled = tag.flag("disabled");
    let name = tag.text_or("color", "primary");
    let target = wire_target(tag);

    let classes = Classes::new()
        .with("fi-icon-btn")
        .when(is_disabled, "fi-disabled")
        .with(&format!("fi-size-{size}"))
        .with(&color("iconButton", &name));
    tag.class(&[&classes.0]);
    disable(tag, is_disabled);
    if !label.is_empty() {
        tag.set_default("aria-label", &label);
        tag.set_default("title", &label);
    }
    pressed(tag, &element, &kind, target.as_deref());

    Ok(format!(
        "<{element}{}{}>{}</{element}>",
        tag.class_attribute(),
        tag.others(),
        waiting_icon(&icon, &icon_size, target.as_deref())?,
    ))
}

fn disable(tag: &mut Tag, is_disabled: bool) {
    if is_disabled {
        tag.set("aria-disabled", "true");
        tag.set("disabled", "disabled");
    }
}

/// What a `<button>` or a link has besides its own attributes.
fn pressed(tag: &mut Tag, element: &str, kind: &str, target: Option<&str>) {
    let form = tag.text("formId");
    if !form.is_empty() {
        tag.set_default("form", &form);
    }
    if element == "button" {
        tag.set_default("type", kind);
        tag.set_default("wire:loading.attr", "disabled");
    }
    if let Some(target) = target {
        tag.set_default("wire:target", target);
    }
    if tag.text("target") == "_blank" {
        tag.set("target", "_blank");
    }
    let href = tag.text("href");
    if element == "a" && !href.is_empty() {
        tag.set("href", &href);
    }
    let tooltip = tag.text("tooltip");
    if !tooltip.is_empty() {
        let tooltip = serde_json::Value::from(tooltip);
        tag.set("x-tooltip", &format!("{{ content: {tooltip}, theme: $store.theme }}"));
    }
}

/// `<x-filament::badge>`.
fn badge(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let element = tag.text_or("tag", "span");
    let size = tag.text_or("size", "md");
    let icon = tag.text("icon");
    let icon_size = tag.text_or("iconSize", "sm");
    let is_disabled = tag.flag("disabled");
    let is_after = tag.text("iconPosition") == "after";
    let name = tag.text_or("color", "primary");
    let kind = tag.text_or("type", "button");
    let target = wire_target(tag);

    let classes = Classes::new()
        .with("fi-badge")
        .when(is_disabled, "fi-disabled")
        .with(&format!("fi-size-{size}"))
        .with(&color("badge", &name));
    tag.class(&[&classes.0]);
    disable(tag, is_disabled);
    pressed(tag, &element, &kind, target.as_deref());

    let drawn = waiting_icon(&icon, &icon_size, target.as_deref())?;
    let (before, after) = if is_after {
        ("", drawn.as_str())
    } else {
        (drawn.as_str(), "")
    };

    Ok(format!(
        "<{element}{}{}>{before}<span class=\"fi-badge-label-ctn\"><span class=\"fi-badge-label\">{slot}</span></span>{after}</{element}>",
        tag.class_attribute(),
        tag.others(),
    ))
}

/// `<x-filament::section>`.
fn section(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let (heading, description) = (tag.html("heading"), tag.html("description"));
    let (footer, after) = (tag.html("footer"), tag.html("afterHeader"));
    let (icon, icon_size) = (tag.text("icon"), tag.text_or("iconSize", "lg"));
    let icon_color = tag.text_or("iconColor", "gray");
    let heading_tag = tag.text_or("headingTag", "h2");
    let (is_collapsible, is_collapsed) = (tag.flag("collapsible"), tag.flag("collapsed"));
    let is_contained = tag.flag_or("contained", true);
    let has_content_element = tag.flag_or("hasContentEl", true);
    let has_header = [&heading, &description, &footer, &icon]
        .iter()
        .any(|text| !text.is_empty())
        && !(heading.is_empty() && description.is_empty() && icon.is_empty())
        || is_collapsible
        || !after.is_empty();

    let classes = Classes::new()
        .with("fi-section")
        .when(!is_contained, "fi-section-not-contained")
        .when(tag.flag("contentBefore"), "fi-section-has-content-before")
        .when(has_header, "fi-section-has-header")
        .when(tag.flag("aside"), "fi-aside")
        .when(tag.flag("compact"), "fi-compact")
        .when(is_collapsible, "fi-collapsible")
        .when(tag.flag("divided"), "fi-divided")
        .when(tag.flag("secondary"), "fi-secondary");
    tag.class(&[&classes.0]);
    tag.set_default("x-data", &format!("{{ isCollapsed: {is_collapsed} }}"));
    if is_collapsible {
        tag.set("x-bind:class", "isCollapsed && 'fi-collapsed'");
    }

    let mut html = format!("<section{}{}>", tag.class_attribute(), tag.others());
    if has_header {
        let toggles = match is_collapsible {
            true => {
                " x-on:click=\"if (! $event.target.closest('.fi-section-header-after-ctn')) isCollapsed = ! isCollapsed\""
            }
            false => "",
        };
        html += &format!("<header{toggles} class=\"fi-section-header\">");
        html += &small_icon(&icon, &icon_size, &color("plain", &icon_color), &[])?;
        if !heading.is_empty() || !description.is_empty() {
            html += "<div class=\"fi-section-header-text-ctn\">";
            if !heading.is_empty() {
                html += &format!("<{heading_tag} class=\"fi-section-header-heading\">{heading}</{heading_tag}>");
            }
            if !description.is_empty() {
                html += &format!("<p class=\"fi-section-header-description\">{description}</p>");
            }
            html += "</div>";
        }
        if !after.is_empty() {
            html += &format!("<div class=\"fi-section-header-after-ctn\">{after}</div>");
        }
        if is_collapsible {
            let mut chevron = Tag::default();
            chevron.set_prop("color", "gray");
            chevron.set_prop("icon", "heroicon-m-chevron-up");
            chevron.set_prop(
                "label",
                if is_collapsed {
                    "Expand section"
                } else {
                    "Collapse section"
                },
            );
            chevron.set("x-bind:aria-expanded", "(! isCollapsed).toString()");
            chevron.set("x-on:click.stop", "isCollapsed = ! isCollapsed");
            chevron.class(&["fi-section-collapse-btn"]);
            html += &icon_button(&mut chevron)?;
        }
        html += "</header>";
    }
    if !slot.trim().is_empty() || !footer.is_empty() {
        let cloak = if is_collapsible && is_collapsed { " x-cloak" } else { "" };
        html += &format!("<div{cloak} class=\"fi-section-content-ctn\">");
        html += &match has_content_element {
            true => format!("<div class=\"fi-section-content\">{slot}</div>"),
            false => slot.to_owned(),
        };
        if !footer.is_empty() {
            html += &format!("<footer class=\"fi-section-footer\">{footer}</footer>");
        }
        html += "</div>";
    }

    Ok(html + "</section>")
}

/// `<x-filament::callout>`.
fn callout(tag: &mut Tag) -> Result<String, Error> {
    let (heading, description) = (tag.html("heading"), tag.html("description"));
    let (footer, controls) = (tag.html("footer"), tag.html("controls"));
    let name = tag.text_or("color", "gray");
    let (icon, icon_size) = (tag.text("icon"), tag.text_or("iconSize", "lg"));
    let icon_color = tag.text_or("iconColor", &name);
    tag.class(&[&color("plain", &name), "fi-callout"]);

    let mut html = format!("<div{}{}>", tag.class_attribute(), tag.others());
    let icon_class = format!("{} fi-callout-icon", color("plain", &icon_color));
    html += &small_icon(&icon, &icon_size, &icon_class, &[("aria-hidden", "true")])?;
    if !heading.is_empty() || !description.is_empty() || !footer.is_empty() {
        html += "<div class=\"fi-callout-main\">";
        if !heading.is_empty() || !description.is_empty() {
            html += "<div class=\"fi-callout-text\">";
            if !heading.is_empty() {
                html += &format!("<h4 class=\"fi-callout-heading\">{heading}</h4>");
            }
            if !description.is_empty() {
                html += &format!("<p class=\"fi-callout-description\">{description}</p>");
            }
            html += "</div>";
        }
        if !footer.is_empty() {
            html += &format!("<div class=\"fi-callout-footer\">{footer}</div>");
        }
        html += "</div>";
    }
    if !controls.is_empty() {
        html += &format!("<div class=\"fi-callout-controls\">{controls}</div>");
    }

    Ok(html + "</div>")
}

/// `<x-filament::modal>`, which `open-modal` and `close-modal` events with its id open and close.
fn modal(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let id = tag.text("id");
    let (heading, description) = (tag.html("heading"), tag.html("description"));
    let (footer, actions) = (tag.html("footer"), tag.html("footerActions"));
    let trigger = tag.html("trigger");
    let (icon, icon_color) = (tag.text("icon"), tag.text_or("iconColor", "primary"));
    let width = tag.text_or("width", "sm");
    let alignment = tag.text_or("alignment", "start");
    let footer_alignment = tag.text_or("footerActionsAlignment", "start");
    let is_slide_over = tag.flag("slideOver");
    let has_close_button = tag.flag_or("closeButton", true);
    let closes_by_clicking_away = tag.flag_or("closeByClickingAway", true);
    let closes_by_escaping = tag.flag_or("closeByEscaping", true);
    let has_footer = !footer.is_empty() || !actions.is_empty();
    let has_content = !slot.trim().is_empty();
    let js_id = tag::js(&id);
    let close = match id.is_empty() {
        true => "close()".to_owned(),
        false => format!("$dispatch('close-modal', {{ id: {js_id} }})"),
    };

    let classes = Classes::new()
        .with("fi-modal fi-absolute-positioning-context")
        .when(is_slide_over, "fi-modal-slide-over fi-modal-slide-over-from-end")
        .when(tag.flag("stickyHeader"), "fi-modal-has-sticky-header")
        .when(tag.flag("stickyFooter"), "fi-modal-has-sticky-footer")
        .when(width == "screen", "fi-width-screen");
    tag.class(&[&classes.0]);
    let submit = tag.take("wire:submit.prevent");

    tag.set("aria-modal", "true");
    tag.set("role", if tag.flag("alert") { "alertdialog" } else { "dialog" });
    tag.set("tabindex", "-1");
    tag.set("x-cloak", "");
    tag.set("x-show", "isOpen");
    tag.set("x-trap.noreturn.noautofocus", "isTrapActive");
    tag.set("x-bind:class", "{ 'fi-modal-open': isOpen }");
    tag.set(
        "x-data",
        &format!("filamentModal({{ id: {js_id}, isScrollLocked: true, shouldRestoreFocus: true }})"),
    );
    if id.is_empty() {
        tag.set("x-on:close-modal.stop", "if (isOpen) close()");
        tag.set("x-on:close-modal-quietly.stop", "if (isOpen) closeQuietly()");
        tag.set("x-on:open-modal.stop", "if (! isOpen) open()");
    } else {
        tag.set("id", &id);
        tag.set("data-fi-modal-id", &id);
        let is_mine = format!("$event.detail.id === {js_id}");
        tag.set(
            "x-on:close-modal.window",
            &format!("if (({is_mine}) && isOpen) close()"),
        );
        tag.set(
            "x-on:close-modal-quietly.window",
            &format!("if (({is_mine}) && isOpen) closeQuietly()"),
        );
        tag.set(
            "x-on:open-modal.window",
            &format!("if (({is_mine}) && (! isOpen)) open()"),
        );
        if !heading.is_empty() {
            tag.set("aria-labelledby", &format!("{id}.heading"));
        }
    }

    let mut html = String::new();
    if !trigger.is_empty() {
        let opens = match id.is_empty() {
            true => "$el.nextElementSibling.dispatchEvent(new CustomEvent('open-modal'))".to_owned(),
            false => format!("$dispatch('open-modal', {{ id: {js_id} }})"),
        };
        let opens = tag::attribute("x-on:click", &opens);
        html += &format!("<div><div{opens} class=\"fi-modal-trigger\">{trigger}</div>");
    }
    html += &format!("<div{}{}>", tag.class_attribute(), tag.others());
    html += "<div aria-hidden=\"true\" x-show=\"isOpen\" x-transition.duration.300ms.opacity class=\"fi-modal-close-overlay\"></div>";
    let (away, clickable) = match closes_by_clicking_away {
        true => (tag::attribute("x-on:click.self", &close), " fi-clickable"),
        false => (String::new(), ""),
    };
    html += &format!("<div{away} class=\"fi-modal-window-ctn{clickable}\">");

    let mut window = Tag::default();
    if closes_by_escaping {
        window.set("x-on:keydown.window.escape", &format!("if (isTopmost()) {close}"));
    }
    window.set("x-show", "isWindowVisible");
    window.set("x-transition:enter", "fi-transition-enter");
    window.set("x-transition:leave", "fi-transition-leave");
    if width != "screen" {
        for part in ["enter-start", "enter-end", "leave-start", "leave-end"] {
            window.set(&format!("x-transition:{part}"), &format!("fi-transition-{part}"));
        }
    }
    if let Some(submit) = &submit {
        window.set("wire:submit.prevent", submit);
    }
    let classes = Classes::new()
        .with("fi-modal-window")
        .when(has_close_button, "fi-modal-window-has-close-btn")
        .when(has_content, "fi-modal-window-has-content")
        .when(has_footer, "fi-modal-window-has-footer")
        .when(!icon.is_empty(), "fi-modal-window-has-icon")
        .with(&format!("fi-align-{alignment} fi-width-{width}"));
    window.class(&[&classes.0]);
    let element = if submit.is_some() { "form" } else { "div" };
    html += &format!("<{element}{}{}>", window.class_attribute(), window.others());

    if !heading.is_empty() {
        let is_centered = !icon.is_empty() && description.is_empty() && matches!(alignment.as_str(), "start" | "left");
        let centered = if is_centered { " fi-vertical-align-center" } else { "" };
        html += &format!("<div class=\"fi-modal-header{centered}\">");
        if has_close_button {
            let mut button = Tag::default();
            for (name, value) in [
                ("color", "gray"),
                ("icon", "heroicon-o-x-mark"),
                ("iconSize", "lg"),
                ("label", "Close"),
            ] {
                button.set_prop(name, value);
            }
            if closes_by_escaping {
                button.set("tabindex", "-1");
            }
            button.set("x-on:click", &close);
            button.class(&["fi-modal-close-btn"]);
            html += &icon_button(&mut button)?;
        }
        if !icon.is_empty() {
            html += &format!(
                "<div class=\"fi-modal-icon-ctn\"><div class=\"{} fi-modal-icon-bg\">{}</div></div>",
                color("plain", &icon_color),
                small_icon(&icon, "lg", "", &[])?,
            );
        }
        let name = match id.is_empty() {
            true => String::new(),
            false => tag::attribute("id", &format!("{id}.heading")),
        };
        html += &format!("<div><h2{name} class=\"fi-modal-heading\">{heading}</h2>");
        if !description.is_empty() {
            html += &format!("<p class=\"fi-modal-description\">{description}</p>");
        }
        html += "</div></div>";
    }
    if has_content {
        html += &format!("<div class=\"fi-modal-content\">{slot}</div>");
    }
    if has_footer {
        let inner = match footer.is_empty() {
            true => format!("<div class=\"fi-modal-footer-actions\">{actions}</div>"),
            false => footer,
        };
        html += &format!("<div class=\"fi-modal-footer fi-align-{footer_alignment}\">{inner}</div>");
    }
    html += &format!("</{element}></div></div>");
    if !trigger.is_empty() {
        html += "</div>";
    }

    Ok(html)
}

/// `<x-filament::tabs>`.
fn tabs(tag: &mut Tag, slot: &str) -> String {
    let label = tag.text_or("label", "Tabs");
    let classes = Classes::new()
        .with("fi-tabs")
        .when(tag.flag("contained"), "fi-contained")
        .when(tag.flag("vertical"), "fi-vertical");
    tag.class(&[&classes.0]);
    tag.set_default("aria-label", &label);

    format!("<nav{}{}>{slot}</nav>", tag.class_attribute(), tag.others())
}

/// `<x-filament::tabs.item>`.
fn tabs_item(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let element = tag.text_or("tag", "button");
    let (icon, alpine) = (tag.text("icon"), tag.text("alpineActive"));
    let (count, count_color) = (tag.html("badge"), tag.text_or("badgeColor", "primary"));
    let is_active = tag.flag("active");
    let is_after = tag.text("iconPosition") == "after";
    let kind = tag.text_or("type", "button");
    let classes = Classes::new()
        .with("fi-tabs-item")
        .when(alpine.is_empty() && is_active, "fi-active");
    tag.class(&[&classes.0]);
    if !alpine.is_empty() {
        tag.set("x-bind:class", &format!("{{ 'fi-active': {alpine} }}"));
    }
    let href = tag.text("href");
    match element.as_str() {
        "button" => tag.set("type", &kind),
        _ => tag.set("href", &href),
    }
    if is_active {
        tag.set_default("aria-current", if element == "a" { "page" } else { "true" });
    }

    let drawn = small_icon(&icon, "md", "", &[])?;
    let (before, after) = if is_after {
        ("", drawn.as_str())
    } else {
        (drawn.as_str(), "")
    };
    let count = match count.is_empty() {
        true => String::new(),
        false => {
            let mut small = Tag::default();
            small.set_prop("color", &count_color);
            small.set_prop("size", "sm");
            badge(&mut small, &count)?
        }
    };

    Ok(format!(
        "<{element}{}{}>{before}<span class=\"fi-tabs-item-label\">{slot}</span>{after}{count}</{element}>",
        tag.class_attribute(),
        tag.others(),
    ))
}

/// `<x-filament::input>`.
fn input(tag: &mut Tag) -> String {
    let classes = Classes::new()
        .with("fi-input")
        .when(tag.flag("inlinePrefix"), "fi-input-has-inline-prefix")
        .when(tag.flag("inlineSuffix"), "fi-input-has-inline-suffix");
    tag.class(&[&classes.0]);

    format!("<input{}{}/>", tag.class_attribute(), tag.others())
}

/// `<x-filament::input.checkbox>`.
fn checkbox(tag: &mut Tag) -> String {
    let is_valid = tag.flag_or("valid", true);
    tag.class(&["fi-checkbox-input", if is_valid { "fi-valid" } else { "fi-invalid" }]);

    format!("<input type=\"checkbox\"{}{}/>", tag.class_attribute(), tag.others())
}

/// `<x-filament::input.select>`.
fn select(tag: &mut Tag, slot: &str) -> String {
    let classes = Classes::new()
        .with("fi-select-input")
        .when(tag.flag("inlinePrefix"), "fi-select-input-has-inline-prefix");
    tag.class(&[&classes.0]);

    format!("<select{}{}>{slot}</select>", tag.class_attribute(), tag.others())
}

/// `<x-filament::input.wrapper>`.
fn input_wrapper(tag: &mut Tag, slot: &str) -> Result<String, Error> {
    let (prefix, suffix) = (tag.html("prefix"), tag.html("suffix"));
    let icon_of = |place: &str| -> Result<String, Error> {
        let name = tag.text(&format!("{place}Icon"));
        let shade = tag.text_or(&format!("{place}IconColor"), "gray");

        small_icon(&name, "md", &color("plain", &shade), &[])
    };
    let (prefix_icon, suffix_icon) = (icon_of("prefix")?, icon_of("suffix")?);
    let (alpine_disabled, alpine_valid) = (tag.text("alpineDisabled"), tag.text("alpineValid"));
    let is_plain = alpine_disabled.is_empty() && alpine_valid.is_empty();
    let classes = Classes::new()
        .with("fi-input-wrp")
        .when(is_plain && tag.flag("disabled"), "fi-disabled")
        .when(is_plain && !tag.flag_or("valid", true), "fi-invalid");
    let (inline_prefix, inline_suffix) = (tag.flag("inlinePrefix"), tag.flag("inlineSuffix"));
    tag.class(&[&classes.0]);
    if !is_plain {
        let mut states = String::new();
        if !alpine_disabled.is_empty() {
            states += &format!("'fi-disabled': {alpine_disabled}, ");
        }
        if !alpine_valid.is_empty() {
            states += &format!("'fi-invalid': ! ({alpine_valid}), ");
        }
        tag.set("x-bind:class", &format!("{{ {states}}}"));
    }

    let label = |text: &str| match text.is_empty() {
        true => String::new(),
        false => format!("<span class=\"fi-input-wrp-label\">{text}</span>"),
    };
    let mut html = format!("<div{}{}>", tag.class_attribute(), tag.others());
    if !prefix.is_empty() || !prefix_icon.is_empty() {
        let classes = Classes::new()
            .with("fi-input-wrp-prefix fi-input-wrp-prefix-has-content")
            .when(inline_prefix, "fi-inline")
            .when(!prefix.is_empty(), "fi-input-wrp-prefix-has-label");
        html += &format!("<div class=\"{}\">{prefix_icon}{}</div>", classes.0, label(&prefix));
    }
    html += &format!("<div class=\"fi-input-wrp-content-ctn\">{slot}</div>");
    if !suffix.is_empty() || !suffix_icon.is_empty() {
        let classes = Classes::new()
            .with("fi-input-wrp-suffix")
            .when(inline_suffix, "fi-inline")
            .when(!suffix.is_empty(), "fi-input-wrp-suffix-has-label");
        html += &format!("<div class=\"{}\">{}{suffix_icon}</div>", classes.0, label(&suffix));
    }

    Ok(html + "</div>")
}
