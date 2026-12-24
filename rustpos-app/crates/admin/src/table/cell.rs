//! The cell of `KIT.md`: a table column's value or an infolist entry's, as texts and icons.

use serde_json::{Map, Value, json};

use crate::cx::Cx;
use crate::dynamic::Dynamic;
use crate::format as texts;
use crate::props::Props;
use crate::value::{State, html_text};

/// Formats a value with the properties that columns and entries share. `cx.state()` is the value
/// before `formatStateUsing`, which is `format`.
pub async fn render(kind: &str, props: &Props, format: Option<&Dynamic>, cx: &Cx) -> laravel::Result<Value> {
    let state = shown_state(props, cx).await?;
    let cell = Cell {
        props,
        format,
        cx: cx.with_state(state.clone()),
    };
    let mut node = Map::new();
    put(&mut node, "type", kind.into());
    match kind {
        "TextColumn" | "TextEntry" => cell.texts(&mut node, state).await?,
        "IconColumn" | "IconEntry" => cell.icons(&mut node, state).await?,
        "ToggleColumn" | "SelectColumn" => cell.control(&mut node, state).await?,
        _ => cell.view(&mut node).await?,
    }
    // An empty cell shows its placeholder, without the tooltip.
    if node.contains_key("items") || !shows_items(kind) {
        cell.copy_props(&mut node, &["tooltip"]).await?;
    }
    cell.copy_props(&mut node, &["alignment", "url"]).await?;
    cell.copy_flags(&mut node, &[("openUrlInNewTab", "newTab")]).await?;
    put(&mut node, "attributes", props.get("extraAttributes", cx).await?);

    Ok(Value::Object(node))
}

fn shows_items(kind: &str) -> bool {
    kind.starts_with("Text") || kind.starts_with("Icon")
}

/// `getState()`: split by the separator, or the default when it's blank.
async fn shown_state(props: &Props, cx: &Cx) -> laravel::Result<Value> {
    let mut state = cx.state();
    if let (Value::String(text), Some(separator)) = (&state, props.text("separator", cx).await?) {
        let parts: Vec<Value> = text.split(&separator).map(Value::from).collect();
        state = if parts.len() == 1 && parts[0].blank() {
            Value::Null
        } else {
            parts.into()
        };
    }
    if state.blank() {
        state = props.get("default", cx).await?;
    }

    Ok(state)
}

/// Sets a property that has a value. HTML goes under the name with `Html`.
pub(crate) fn put(node: &mut Map<String, Value>, name: &str, value: Value) {
    if let Some(html) = html_text(&value) {
        let name = if name == "text" {
            "html".to_owned()
        } else {
            format!("{name}Html")
        };
        node.insert(name, html.into());
    } else if value.filled() && value != false {
        node.insert(name.to_owned(), value);
    }
}

struct Cell<'a> {
    props: &'a Props,
    format: Option<&'a Dynamic>,
    cx: Cx,
}

impl Cell<'_> {
    async fn copy_props(&self, node: &mut Map<String, Value>, names: &[&str]) -> laravel::Result<()> {
        for name in names {
            put(node, name, self.props.get(name, &self.cx).await?);
        }

        Ok(())
    }

    async fn copy_flags(&self, node: &mut Map<String, Value>, flags: &[(&str, &str)]) -> laravel::Result<()> {
        for (prop, name) in flags {
            put(node, name, self.props.flag(prop, &self.cx).await?.into());
        }

        Ok(())
    }

    async fn texts(&self, node: &mut Map<String, Value>, state: Value) -> laravel::Result<()> {
        if state.blank() {
            return self.copy_props(node, &["placeholder"]).await;
        }
        let badge = self.props.flag("badge", &self.cx).await?;
        let bulleted = self.props.flag("bulleted", &self.cx).await?;
        let lines = bulleted || self.props.flag("listWithLineBreaks", &self.cx).await?;
        let states = match state {
            Value::Array(states) => states,
            state => vec![state],
        };

        let mut items = Vec::with_capacity(states.len());
        if states.len() > 1 && !badge && !lines {
            items.push(self.joined(&states).await?);
        } else {
            for state in &states {
                let text = self.formatted(state).await?;
                items.push(self.item(state, text, badge).await?);
            }
        }
        put(node, "items", items.into());
        put(node, "badge", badge.into());
        put(node, "bulleted", bulleted.into());
        put(node, "listWithLineBreaks", lines.into());
        self.copy_flags(node, &[("wrap", "wrap")]).await?;
        self.copy_props(
            node,
            &[
                "size",
                "weight",
                "lineClamp",
                "description",
                "descriptionAbove",
                "iconPosition",
            ],
        )
        .await?;
        put(node, "font", self.props.get("fontFamily", &self.cx).await?);

        Ok(())
    }

    /// Several values in one text, separated by commas.
    async fn joined(&self, states: &[Value]) -> laravel::Result<Value> {
        let mut parts = Vec::with_capacity(states.len());
        for state in states {
            parts.push(self.formatted(state).await?);
        }
        let has_html = parts.iter().any(|part| html_text(part).is_some());
        let text = parts
            .iter()
            .map(|part| match html_text(part) {
                Some(html) => html.to_owned(),
                None if has_html => escape(&part.text()),
                None => part.text(),
            })
            .collect::<Vec<_>>()
            .join(", ");
        let state = Value::from(text.clone());
        let text = if has_html {
            crate::value::html(text)
        } else {
            state.clone()
        };

        self.item(&state, text, false).await
    }

    async fn item(&self, state: &Value, text: Value, badge: bool) -> laravel::Result<Value> {
        let cx = self.cx.with_state(state.clone());
        let mut item = Map::new();
        for name in ["color", "icon", "iconColor"] {
            put(&mut item, name, self.props.get(name, &cx).await?);
        }
        if badge && !item.contains_key("color") {
            put(&mut item, "color", "primary".into());
        }
        if self.props.flag("copyable", &cx).await? {
            let copied = match self.props.get("copyableState", &cx).await? {
                Value::Null => html_text(&text).map_or_else(|| text.text(), str::to_owned),
                state => state.text(),
            };
            let message = self
                .props
                .text("copyMessage", &cx)
                .await?
                .unwrap_or_else(|| "Copied".to_owned());
            item.insert("copy".to_owned(), json!({ "text": copied, "message": message }));
        }
        // A closure may format a value to nothing, which still shows its icon or badge.
        match html_text(&text) {
            Some(html) => item.insert("html".to_owned(), html.into()),
            None => item.insert("text".to_owned(), text.text().into()),
        };

        Ok(item.into())
    }

    /// `formatState($state)`.
    async fn formatted(&self, state: &Value) -> laravel::Result<Value> {
        let cx = self.cx.with_state(state.clone());
        let mut formatted = self.converted(state, &cx).await?;
        if formatted.is_array() || (formatted.is_object() && html_text(&formatted).is_none()) {
            formatted = formatted.to_string().into();
        }
        let mut is_html = self.props.flag("html", &cx).await?;
        let mut text = match html_text(&formatted) {
            Some(html) => {
                is_html = true;
                html.to_owned()
            }
            None => formatted.text(),
        };
        if let Some(limit) = self.count("limit", &cx).await? {
            text = texts::limit(&text, limit);
        }
        if let Some(words) = self.count("words", &cx).await? {
            text = texts::words(&text, words);
        }
        if let Some(prefix) = self.props.text("prefix", &cx).await? {
            text.insert_str(0, &prefix);
        }
        if let Some(suffix) = self.props.text("suffix", &cx).await? {
            text.push_str(&suffix);
        }

        Ok(if is_html { crate::value::html(text) } else { text.into() })
    }

    async fn count(&self, name: &str, cx: &Cx) -> laravel::Result<Option<usize>> {
        Ok(usize::try_from(self.props.get(name, cx).await?.int())
            .ok()
            .filter(|count| *count > 0))
    }

    /// `formatStateUsing(..)`, or what `money()`, `date()`, `since()` and `numeric()` set in its place.
    async fn converted(&self, state: &Value, cx: &Cx) -> laravel::Result<Value> {
        if let Some(format) = self.format {
            return format.get(cx).await;
        }
        if self.props.has("money") {
            let currency = self.props.get("money", cx).await?.text();
            return Ok(match texts::is_numeric(state) {
                true => texts::money(state.float(), &currency).into(),
                false => state.clone(),
            });
        }
        if let Some(format) = self.props.text("date", cx).await? {
            return self.dated(state, |text| texts::date(&format, text));
        }
        if self.props.flag("since", cx).await? {
            return self.dated(state, texts::since);
        }
        if self.props.flag("numeric", cx).await? && texts::is_numeric(state) {
            let places = self.props.get("decimalPlaces", cx).await?;
            let places = places
                .filled()
                .then(|| usize::try_from(places.int()).unwrap_or_default());
            return Ok(texts::number(state, places).into());
        }

        Ok(state.clone())
    }

    fn dated(&self, state: &Value, format: impl Fn(&str) -> laravel::Result<String>) -> laravel::Result<Value> {
        if state.blank() {
            return Ok(Value::Null);
        }

        Ok(format(&state.text())?.into())
    }

    async fn icons(&self, node: &mut Map<String, Value>, state: Value) -> laravel::Result<()> {
        if state.blank() {
            return self.copy_props(node, &["placeholder"]).await;
        }
        let states = match state {
            Value::Array(states) => states,
            state => vec![state],
        };
        let is_boolean = ["boolean", "trueIcon", "falseIcon", "trueColor", "falseColor"];
        let is_boolean = match self.props.has("boolean") {
            true => self.props.flag("boolean", &self.cx).await?,
            false => is_boolean.iter().any(|name| self.props.has(name)),
        };
        let mut items = Vec::with_capacity(states.len());
        for state in &states {
            items.extend(self.icon(state, is_boolean).await?);
        }
        put(node, "items", items.into());
        self.copy_flags(node, &[("listWithLineBreaks", "listWithLineBreaks"), ("wrap", "wrap")])
            .await?;

        self.copy_props(node, &["size"]).await
    }

    async fn icon(&self, state: &Value, is_boolean: bool) -> laravel::Result<Option<Value>> {
        let cx = self.cx.with_state(state.clone());
        let (icon_name, icon, color_name, color, answer) = match state.truthy() {
            true => ("trueIcon", "heroicon-o-check-circle", "trueColor", "success", "Yes"),
            false => ("falseIcon", "heroicon-o-x-circle", "falseColor", "danger", "No"),
        };
        let mut item = Map::new();
        for (name, boolean_name, default) in [("icon", icon_name, icon), ("color", color_name, color)] {
            put(&mut item, name, self.props.get(name, &cx).await?);
            if is_boolean && !item.contains_key(name) {
                let value = self.props.get(boolean_name, &cx).await?;
                put(&mut item, name, if value.is_null() { default.into() } else { value });
            }
        }
        if !item.contains_key("icon") {
            return Ok(None);
        }
        // What a screen reader says for the icon.
        let text = match self.props.text("tooltip", &cx).await? {
            Some(tooltip) => tooltip,
            None if is_boolean => answer.to_owned(),
            None => state.text(),
        };
        put(&mut item, "text", text.into());

        Ok(Some(item.into()))
    }

    async fn control(&self, node: &mut Map<String, Value>, state: Value) -> laravel::Result<()> {
        node.insert("state".to_owned(), state);
        self.copy_flags(node, &[("disabled", "disabled")]).await?;
        self.copy_props(node, &["options"]).await?;
        if self.props.has("options") {
            let selectable = self.props.flag_or("selectablePlaceholder", true, &self.cx).await?;
            let placeholder = self.props.text("placeholder", &self.cx).await?;
            node.insert("selectablePlaceholder".to_owned(), selectable.into());
            put(
                node,
                "placeholder",
                placeholder.unwrap_or_else(|| "Select an option".to_owned()).into(),
            );
        }

        Ok(())
    }

    async fn view(&self, node: &mut Map<String, Value>) -> laravel::Result<()> {
        let Some(name) = self.props.text("view", &self.cx).await? else {
            return Ok(());
        };
        let mut data = Map::new();
        data.insert("state".to_owned(), self.cx.state());
        if let Some(record) = self.cx.any_record() {
            data.insert("record".to_owned(), record.to_json());
        }
        if let Value::Object(more) = self.props.get("viewData", &self.cx).await? {
            data.extend(more);
        }
        let html = laravel::view::view(&name, Value::Object(data)).render()?.into_string();
        node.insert("html".to_owned(), html.into());

        Ok(())
    }
}

/// Laravel's `e($text)`.
fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#039;")
}
