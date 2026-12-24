//! The actions that a component's class gives it: a repeater's rows, and a select's new option.

use laravel::str::uuid;
use serde_json::{Map, Value, json};

use data::support::exceptions::logic;

use super::relations::Link;
use super::tree::Node;
use super::{state, validation};
use crate::action::Action;
use crate::cx::Cx;
use crate::format;
use crate::props::dynamic;
use crate::value::{self, State};

impl Node {
    /// `getLabel()`: its own, its relationship's, or one from its name.
    pub async fn label(&self) -> laravel::Result<Value> {
        let label = self.prop("label").await?;
        if value::html_text(&label).is_some() || label.filled() {
            return Ok(label);
        }
        let relation = self.relationship.as_ref().filter(|_| !self.props.has("label"));

        Ok(match (relation, &self.name) {
            (Some(relation), _) => format::action_label(&relation.name).into(),
            (None, Some(name)) => format::label(name).into(),
            (None, None) => Value::Null,
        })
    }

    /// One of a repeater's own actions, unless it doesn't have it now.
    pub async fn item_action(&self, name: &str) -> laravel::Result<Option<Action>> {
        let Some(item) = Item::of(name) else { return Ok(None) };
        if !item.is_allowed(self).await? {
            return Ok(None);
        }
        let node = self.clone();
        let action = Action::make(name).size("sm").action(move |cx: Cx| {
            let node = node.clone();
            async move { item.run(&node, cx.arguments()).await }
        });

        Ok(Some(match item {
            Item::Add => action.label(self.add_label().await?).color("gray").button(),
            Item::Clone => action
                .label("Clone")
                .icon("heroicon-m-square-2-stack")
                .color("gray")
                .icon_button(),
            Item::Delete => action
                .label("Delete")
                .icon("heroicon-m-trash")
                .color("danger")
                .icon_button(),
            Item::MoveUp => action
                .label("Move up")
                .icon("heroicon-m-arrow-up")
                .color("gray")
                .icon_button(),
            Item::MoveDown => action
                .label("Move down")
                .icon("heroicon-m-arrow-down")
                .color("gray")
                .icon_button(),
            Item::Reorder => action
                .label("Move")
                .icon("heroicon-m-arrows-up-down")
                .color("gray")
                .icon_button(),
        }))
    }

    async fn add_label(&self) -> laravel::Result<Value> {
        let own = self.prop("addActionLabel").await?;
        if !own.is_null() {
            return Ok(own);
        }

        Ok(format!("Add to {}", validation::lcfirst(&self.label().await?.text())).into())
    }

    /// `getCreateOptionAction()`.
    pub async fn create_option_action(&self) -> laravel::Result<Option<Action>> {
        let Some(form) = self.option_form.clone() else {
            return Ok(None);
        };
        if self.disabled().await? {
            return Ok(None);
        }
        let mut action = self
            .option_action
            .clone()
            .unwrap_or_else(|| Action::make("createOption"));
        let defaults = [
            ("label", "Create"),
            ("color", "gray"),
            ("icon", "heroicon-m-plus"),
            ("view", "iconButton"),
            ("modalHeading", "Create"),
            ("modalSubmitActionLabel", "Create"),
        ];
        for (name, default) in defaults {
            if !action.props.has(name) {
                action.props.set(name, dynamic(default));
            }
        }
        if let Some(link) = Link::of(self)? {
            action.props.set("model", dynamic(link.model.class));
        }
        if action.form.is_none() {
            action.form = Some(form);
        }
        if action.hooks.action.is_some() {
            return Ok(Some(action));
        }
        let node = self.clone();

        Ok(Some(action.action(move |cx: Cx| {
            let node = node.clone();
            async move { node.create_option(cx).await }
        })))
    }

    /// Makes the option from the modal's data, and chooses it.
    async fn create_option(&self, cx: Cx) -> laravel::Result<()> {
        let key = match (&self.hooks.create_option, Link::of(self)?) {
            (Some(create), _) => create(cx).await?,
            (None, Some(link)) => (link.model.create)(cx.data().clone()).await?.key(),
            (None, None) => {
                let path = self.path();
                let message = format!("Select field [{path}] must have a [createOptionUsing()] closure set.");

                return Err(logic(message));
            }
        };
        let state = if self.flag("multiple").await? {
            let mut chosen = self.state().as_array().cloned().unwrap_or_default();
            chosen.push(key);
            chosen.into()
        } else {
            key
        };
        self.set_state(state);

        self.updated_with_parents().await
    }
}

/// What a repeater's own action does.
#[derive(Clone, Copy)]
enum Item {
    Add,
    Clone,
    Delete,
    MoveUp,
    MoveDown,
    Reorder,
}

impl Item {
    fn of(name: &str) -> Option<Self> {
        Some(match name {
            "add" => Self::Add,
            "clone" => Self::Clone,
            "delete" => Self::Delete,
            "moveUp" => Self::MoveUp,
            "moveDown" => Self::MoveDown,
            "reorder" => Self::Reorder,
            _ => return None,
        })
    }

    async fn is_allowed(self, node: &Node) -> laravel::Result<bool> {
        if node.disabled().await? {
            return Ok(false);
        }
        let flag = |name: &'static str, default| node.props.flag_or(name, default, &node.cx);

        match self {
            Self::Add => {
                let most = node.prop("maxItems").await?;
                let count = value::entries(&node.raw()).len();
                let is_full = most.filled() && usize::try_from(most.int()).unwrap_or_default() <= count;

                Ok(!is_full && flag("addable", true).await?)
            }
            Self::Clone => flag("cloneable", false).await,
            Self::Delete => flag("deletable", true).await,
            Self::MoveUp | Self::MoveDown => {
                Ok(flag("reorderableWithButtons", false).await? && flag("reorderable", true).await?)
            }
            Self::Reorder => flag("reorderable", true).await,
        }
    }

    async fn run(self, node: &Node, arguments: &Value) -> laravel::Result<()> {
        let mut rows: Map<String, Value> = value::entries(&node.raw()).into_iter().collect();
        let key = arguments.at("item").text();
        match self {
            Self::Add => {
                let new = uuid().to_string();
                rows.insert(new.clone(), json!({}));
                node.set_raw(rows.into());
                if let Some(row) = node.row(&new).await? {
                    state::fill_defaults(&row).await?;
                }

                return node.updated_with_parents().await;
            }
            Self::Clone => {
                let copy = rows.get(&key).cloned().unwrap_or_default();
                rows.insert(uuid().to_string(), copy);
            }
            Self::Delete => {
                rows.shift_remove(&key);
            }
            Self::MoveUp | Self::MoveDown => rows = moved(rows, &key, matches!(self, Self::MoveUp)),
            Self::Reorder => {
                let keys = value::entries(arguments.at("items"))
                    .into_iter()
                    .map(|(_, key)| key.text());
                let mut sorted: Map<_, _> = keys
                    .filter_map(|key| rows.shift_remove(&key).map(|row| (key, row)))
                    .collect();
                sorted.extend(rows);
                rows = sorted;
            }
        }
        node.set_raw(rows.into());

        node.updated_with_parents().await
    }
}

/// `array_move_before()` and `array_move_after()`.
fn moved(rows: Map<String, Value>, key: &str, is_up: bool) -> Map<String, Value> {
    let mut rows: Vec<_> = rows.into_iter().collect();
    let place = rows.iter().position(|(known, _)| known == key);
    let other = place.and_then(|place| if is_up { place.checked_sub(1) } else { Some(place + 1) });
    if let (Some(place), Some(other)) = (place, other.filter(|other| *other < rows.len())) {
        rows.swap(place, other);
    }

    rows.into_iter().collect()
}
