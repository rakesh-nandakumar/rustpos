//! The messages behind the panel's bell: rows of `notifications` that Filament reads and writes.
//!
//! PHP queues each one, and its worker writes the row. Rust runs no queue worker while both apps
//! are live, so it writes the row itself.

use laravel::db::Values;
use laravel::str;
use serde_json::{Value, json};

use crate::models::User;
use crate::support::{clock, json as php_json, shared};
use crate::tenancy::Scoped;

const DATABASE_NOTIFICATION: &str = "Filament\\Notifications\\DatabaseNotification";

/// A button of a message that opens an address in a new tab and marks the message as read.
pub struct DownloadLink {
    pub name: String,
    pub label: String,
    pub url: String,
}

/// `Notification::make()->title($title)->body($body)->warning()`.
pub struct Message {
    title: String,
    body: String,
    status: &'static str,
    icon: &'static str,
    actions: Vec<Value>,
}

impl Message {
    fn new(status: &'static str, icon: &'static str, title: &str, body: &str) -> Self {
        Self {
            title: title.to_owned(),
            body: body.to_owned(),
            status,
            icon,
            actions: Vec::new(),
        }
    }

    pub fn success(title: &str, body: &str) -> Self {
        Self::new("success", "heroicon-o-check-circle", title, body)
    }

    pub fn warning(title: &str, body: &str) -> Self {
        Self::new("warning", "heroicon-o-exclamation-circle", title, body)
    }

    pub fn danger(title: &str, body: &str) -> Self {
        Self::new("danger", "heroicon-o-x-circle", title, body)
    }

    #[must_use]
    pub fn links(mut self, links: impl IntoIterator<Item = DownloadLink>) -> Self {
        self.actions.extend(links.into_iter().map(|link| {
            json!({
                "name": link.name,
                "alpineClickHandler": null,
                "color": null,
                "event": null,
                "eventData": [],
                "dispatchDirection": false,
                "dispatchToComponent": null,
                "extraAttributes": [],
                "icon": null,
                "iconPosition": "before",
                "iconSize": null,
                "isOutlined": false,
                "isDisabled": false,
                "label": link.label,
                "shouldClose": false,
                "shouldMarkAsRead": true,
                "shouldMarkAsUnread": false,
                "shouldOpenUrlInNewTab": true,
                "shouldPostToUrl": false,
                "size": "sm",
                "tooltip": null,
                "url": link.url,
                "view": "filament::components.link",
            })
        }));
        self
    }

    /// `->sendToDatabase($users)`.
    pub async fn send_to(self, users: impl IntoIterator<Item = &User>) -> laravel::Result<()> {
        let message = php_json::encode(&json!({
            "actions": self.actions,
            "body": self.body,
            "color": null,
            "duration": "persistent",
            "icon": self.icon,
            "iconColor": self.status,
            "status": self.status,
            "title": self.title,
            "view": null,
            "viewData": [],
            "format": "filament",
        }));
        let ids: Vec<u64> = users.into_iter().map(|user| user.id).collect();
        for id in ids {
            let now = clock::now();
            let row = Values::new()
                .set("id", str::uuid().to_string())
                .set("type", DATABASE_NOTIFICATION)
                .set("notifiable_type", User::PHP_CLASS)
                .set("notifiable_id", id)
                .set("data", message.clone())
                .set("created_at", now)
                .set("updated_at", now);
            shared::table("notifications").insert(row).await?;
        }

        Ok(())
    }
}
