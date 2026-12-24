use serde_json::Value;

use super::json;
use crate::args::Args;
use app::models::User;
use app::services::{menu_renderer, menu_sync};

/// `App\Services\MenuSync`.
pub async fn sync(method: &str) -> Option<laravel::Result<Value>> {
    match method {
        "run" => json(menu_sync::run().await),
        _ => None,
    }
}

/// `App\Services\MenuRenderer`.
pub async fn render(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match (method, args.model::<User>(0, "user").await) {
        ("forUser", Ok(user)) => json(menu_renderer::for_user(&user).await),
        ("forUser", Err(error)) => Some(Err(error)),
        _ => None,
    }
}
