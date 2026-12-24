//! `Filament\Notifications\Notification`.

use serde::Serialize;
use serde_json::{Value, json};

use crate::cx::Cx;

/// A message shown in the corner of the screen.
#[derive(Clone, Debug, Default, Serialize)]
pub struct Notification {
    title: Option<String>,
    body: Option<String>,
    status: Option<&'static str>,
    color: Option<String>,
    icon: Option<String>,
    /// Milliseconds, or `persistent`.
    duration: Option<Value>,
    actions: Vec<Value>,
}

impl Notification {
    pub fn make() -> Self {
        Self::default()
    }

    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = Some(title.into());
        self
    }

    #[must_use]
    pub fn body(mut self, body: impl Into<Option<String>>) -> Self {
        self.body = body.into();
        self
    }

    #[must_use]
    pub fn success(mut self) -> Self {
        self.status = Some("success");
        self
    }

    #[must_use]
    pub fn warning(mut self) -> Self {
        self.status = Some("warning");
        self
    }

    #[must_use]
    pub fn danger(mut self) -> Self {
        self.status = Some("danger");
        self
    }

    #[must_use]
    pub fn info(mut self) -> Self {
        self.status = Some("info");
        self
    }

    #[must_use]
    pub fn color(mut self, color: impl Into<String>) -> Self {
        self.color = Some(color.into());
        self
    }

    #[must_use]
    pub fn icon(mut self, icon: impl Into<String>) -> Self {
        self.icon = Some(icon.into());
        self
    }

    #[must_use]
    pub fn duration(mut self, milliseconds: u32) -> Self {
        self.duration = Some(milliseconds.into());
        self
    }

    #[must_use]
    pub fn persistent(mut self) -> Self {
        self.duration = Some("persistent".into());
        self
    }

    /// A link button below the message.
    #[must_use]
    pub fn link(mut self, label: impl Into<String>, url: impl Into<String>, new_tab: bool) -> Self {
        self.actions
            .push(json!({ "label": label.into(), "url": url.into(), "newTab": new_tab }));
        self
    }

    pub fn send(self, cx: &Cx) {
        cx.effects().notifications.push(self);
    }
}
