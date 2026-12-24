//! Drawing, opening and running actions: `InteractsWithActions`.

use futures_util::future::BoxFuture;
use serde_json::{Map, Value, json};

use crate::action::{Action, ActionKind};
use crate::cx::Cx;
use crate::value::State;

use super::host::ucfirst;
use super::kinds::ShowsIcon;

/// How a button looks where it stands, unless the action says otherwise.
#[derive(Clone, Copy)]
struct Look {
    view: &'static str,
    size: &'static str,
    in_table: bool,
}

impl Look {
    /// A row's own actions are small links; everything else is a button.
    fn of(context: &Value) -> Self {
        let in_table = context.at("table").truthy();
        let in_row = in_table && context.at("recordKey").filled();

        Self {
            view: if in_row { "link" } else { "button" },
            size: if in_row { "sm" } else { "md" },
            in_table,
        }
    }
}

impl Action {
    /// The action node of `KIT.md`, or `None` when it's hidden or not authorized. `context` is
    /// what `mountAction` needs to find it again; `cx.arguments()` are sent along with it.
    pub async fn render(&self, cx: &Cx, context: &Value) -> laravel::Result<Option<Value>> {
        self.draw(cx, context, Look::of(context)).await
    }

    /// [`Self::render`] where Filament draws another kind of button by default: small icon buttons
    /// beside an input, small links in a section's header.
    pub async fn render_as(
        &self,
        cx: &Cx,
        context: &Value,
        view: &'static str,
        size: &'static str,
    ) -> laravel::Result<Option<Value>> {
        let look = Look {
            view,
            size,
            ..Look::of(context)
        };

        self.draw(cx, context, look).await
    }

    fn draw<'a>(&'a self, cx: &'a Cx, context: &'a Value, look: Look) -> BoxFuture<'a, laravel::Result<Option<Value>>> {
        Box::pin(async move {
            if self.is_hidden(cx).await? {
                return Ok(None);
            }
            let mut node = self.appearance(cx, look).await?;
            if self.kind.is_group() {
                let actions = self.draw_group(cx, context, look).await?;
                if actions.is_empty() {
                    return Ok(None);
                }
                node.insert("type".to_owned(), "group".into());
                node.insert("actions".to_owned(), actions.into());
            } else {
                self.add_behaviour(cx, context, &mut node).await?;
            }
            node.retain(|_, value| !value.is_null());

            Ok(Some(node.into()))
        })
    }

    async fn draw_group(&self, cx: &Cx, context: &Value, look: Look) -> laravel::Result<Vec<Value>> {
        let look = Look {
            view: "grouped",
            size: "md",
            ..look
        };
        let mut nodes = Vec::new();
        for action in &self.actions {
            nodes.extend(action.draw(cx, context, look).await?);
        }

        Ok(nodes)
    }

    async fn appearance(&self, cx: &Cx, look: Look) -> laravel::Result<Map<String, Value>> {
        let view = match (self.props.text("view", cx).await?, self.kind) {
            (Some(view), _) => view,
            (None, ActionKind::Group) if look.view != "grouped" => "iconButton".to_owned(),
            (None, ActionKind::BulkGroup) => "button".to_owned(),
            (None, _) => look.view.to_owned(),
        };
        let size = self
            .props
            .text("size", cx)
            .await?
            .unwrap_or_else(|| look.size.to_owned());
        let attributes = self.props.get("extraAttributes", cx).await?;
        let key_bindings = match self.props.get("keyBindings", cx).await? {
            Value::Null => json!(self.kind.defaults().key_bindings),
            bindings => bindings,
        };
        let node = json!({
            "type": "action",
            "name": self.name,
            "label": self.label_text(cx).await?,
            "labelHidden": self.props.flag("hiddenLabel", cx).await?.then_some(true),
            "icon": self.icon_name(cx, look, &view, &size).await?,
            "iconPosition": self.props.get("iconPosition", cx).await?,
            "color": self.color_name(cx).await?,
            "view": view,
            "size": size,
            "outlined": self.props.flag("outlined", cx).await?,
            "disabled": self.props.flag("disabled", cx).await?,
            "tooltip": self.props.get("tooltip", cx).await?,
            "badge": self.props.text("badge", cx).await?,
            "badgeColor": self.props.get("badgeColor", cx).await?,
            "keyBindings": key_bindings.filled().then_some(key_bindings),
            "attributes": if attributes.is_null() { json!({}) } else { attributes },
        });

        match node {
            Value::Object(node) => Ok(node),
            _ => Ok(Map::new()),
        }
    }

    /// What a click does: follow the address, submit the form, run a script or mount the action.
    async fn add_behaviour(&self, cx: &Cx, context: &Value, node: &mut Map<String, Value>) -> laravel::Result<()> {
        if let Some(script) = self.props.text("alpineClickHandler", cx).await? {
            node.insert("script".to_owned(), script.into());
        } else if let Some(form) = self.props.text("submit", cx).await? {
            node.insert("submit".to_owned(), form.into());
        } else if let Some(url) = self.address(cx).await? {
            node.insert("url".to_owned(), url.into());
            node.insert(
                "newTab".to_owned(),
                self.props.flag("openUrlInNewTab", cx).await?.into(),
            );
            if self.props.flag("postToUrl", cx).await? {
                node.insert("post".to_owned(), true.into());
            }
        } else if let Some(method) = self.props.text("call", cx).await? {
            node.insert("call".to_owned(), json!({ "method": method, "arguments": [] }));
        } else {
            node.insert("mount".to_owned(), self.mounts(cx, context));
        }

        Ok(())
    }

    fn mounts(&self, cx: &Cx, context: &Value) -> Value {
        let mut context = if context.is_object() {
            context.clone()
        } else {
            json!({})
        };
        if self.kind.is_bulk() {
            context["bulk"] = true.into();
        }
        let arguments = if cx.arguments().is_object() {
            cx.arguments().clone()
        } else {
            json!({})
        };

        json!({ "name": self.name, "arguments": arguments, "context": context })
    }

    // The properties, with the defaults of the action's class.

    pub(crate) async fn label_text(&self, cx: &Cx) -> laravel::Result<String> {
        let label = self.props.get("label", cx).await?;
        if !label.is_null() {
            return Ok(label.text());
        }

        match self.kind.defaults().label {
            Some(label) => cx.host().text(label, cx.any_record().as_ref()).await,
            None => Ok(label_of(&self.name)),
        }
    }

    pub(crate) async fn color_name(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        let color = self.props.text("color", cx).await?;

        Ok(color.or_else(|| self.kind.defaults().color.map(str::to_owned)))
    }

    async fn icon_name(&self, cx: &Cx, look: Look, view: &str, size: &str) -> laravel::Result<Option<String>> {
        match self.props.get("icon", cx).await? {
            Value::Null => {}
            // `->icon(false)` takes a default icon away.
            icon => return Ok(icon.filled_text()),
        }
        let defaults = self.kind.defaults();
        let shows = match defaults.shows_icon {
            ShowsIcon::Always => true,
            ShowsIcon::InTablesAndGroups => look.in_table || view == "grouped",
            ShowsIcon::InGroups => view == "grouped",
        };

        Ok(defaults.icon.filter(|_| shows).map(|icon| heroicon(icon, view, size)))
    }

    /// `getUrl()`: its own address, or the resource's page for it.
    pub(crate) async fn address(&self, cx: &Cx) -> laravel::Result<Option<String>> {
        if self.props.has("url") {
            return self.props.text("url", cx).await;
        }

        cx.host().url_of(self.kind, cx.any_record().as_ref()).await
    }

    // Who may see and run it.

    /// `isHidden()`: hidden, not visible, or not authorized.
    pub(crate) async fn is_hidden(&self, cx: &Cx) -> laravel::Result<bool> {
        Ok(self.is_hidden_by_props(cx).await? || !self.is_authorized(cx).await?)
    }

    /// `isDisabled()`: an action that's hidden can't run either.
    pub(crate) async fn is_disabled(&self, cx: &Cx) -> laravel::Result<bool> {
        Ok(self.props.flag("disabled", cx).await? || self.is_hidden(cx).await?)
    }

    async fn is_authorized(&self, cx: &Cx) -> laravel::Result<bool> {
        if self.props.has("authorize") {
            return self.props.flag("authorize", cx).await;
        }

        cx.host().allows(self.kind, cx.any_record().as_ref()).await
    }

    async fn is_hidden_by_props(&self, cx: &Cx) -> laravel::Result<bool> {
        let hidden = match self.props.has("hidden") {
            true => self.props.flag("hidden", cx).await?,
            false => self.is_hidden_by_kind(cx),
        };

        Ok(hidden || !self.props.flag_or("visible", true, cx).await?)
    }

    /// The `hidden(..)` that the built-in classes set for deleted rows.
    fn is_hidden_by_kind(&self, cx: &Cx) -> bool {
        let trashed = || cx.any_record().is_some_and(|record| record.get("deleted_at").filled());
        let filter = cx.property("tableFilters.trashed");
        let filtered = filter.get("value");

        match self.kind {
            ActionKind::Delete => trashed(),
            ActionKind::Restore | ActionKind::ForceDelete => !trashed(),
            // "Only trashed" is `false`, "with trashed" is `true`, and blank is without them.
            ActionKind::DeleteBulk => filtered.is_some_and(|value| value.filled() && !value.truthy()),
            ActionKind::RestoreBulk | ActionKind::ForceDeleteBulk => filtered.is_some_and(State::blank),
            _ => false,
        }
    }
}

/// `Heroicon::getIconForSize()`: the set follows the size that the button draws its icon in.
fn heroicon(name: &str, view: &str, size: &str) -> String {
    let set = match (view, size) {
        ("badge", _) | ("button" | "link", "xs" | "sm") | ("iconButton", "xs") => "c",
        ("iconButton", "lg" | "xl") => "s",
        _ => "m",
    };

    format!("heroicon-{set}-{name}")
}

/// Filament's label of an action's name: `sendReminder` is "Send reminder".
fn label_of(name: &str) -> String {
    let name = name.split('.').next().unwrap_or_default();
    let mut words = String::new();
    for character in name.chars() {
        if character.is_uppercase() && !words.is_empty() {
            words.push(' ');
        }
        words.extend(character.to_lowercase());
    }

    ucfirst(&words.replace(['-', '_'], " "))
}
