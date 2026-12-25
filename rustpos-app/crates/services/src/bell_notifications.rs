//! The messages behind the panel's bell: rows of `notifications` that Filament reads and writes.
//!
//! PHP queues each one, and its worker writes the row. Rust runs no queue worker while both apps
//! are live, so it writes the row itself.

use laravel::db::Values;
use laravel::str;
use serde_json::json;

use crate::models::User;
use crate::support::{clock, json as php_json, shared};
use crate::tenancy::Scoped;

const DATABASE_NOTIFICATION: &str = "Filament\\Notifications\\DatabaseNotification";

/// `Notification::make()->title($title)->body($body)->warning()->sendToDatabase($users)`.
pub async fn warn(users: &[User], title: &str, body: &str) -> laravel::Result<()> {
    let message = json!({
        "actions": [],
        "body": body,
        "color": null,
        "duration": "persistent",
        "icon": "heroicon-o-exclamation-circle",
        "iconColor": "warning",
        "status": "warning",
        "title": title,
        "view": null,
        "viewData": [],
        "format": "filament",
    });
    let message = php_json::encode(&message);

    for user in users {
        let now = clock::now();
        let row = Values::new()
            .set("id", str::uuid().to_string())
            .set("type", DATABASE_NOTIFICATION)
            .set("notifiable_type", User::PHP_CLASS)
            .set("notifiable_id", user.id)
            .set("data", message.clone())
            .set("created_at", now)
            .set("updated_at", now);
        shared::table("notifications").insert(row).await?;
    }

    Ok(())
}
