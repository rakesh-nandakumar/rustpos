use app::services::{column_width, whats_app};
use serde_json::Value;

use super::json;
use crate::args::Args;

pub async fn whats_app(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let first = || args.text(0, "phone");

    match method {
        "e164Digits" => json(Ok(whats_app::e164_digits(&first()))),
        "link" => json(Ok(whats_app::link(&first(), &args.text(1, "message")))),
        "isGroupInvite" => json(Ok(whats_app::is_group_invite(&args.text(0, "target")))),
        "linkForTarget" => json(Ok(whats_app::link_for_target(
            &args.text(0, "target"),
            &args.text(1, "message"),
        ))),
        _ => None,
    }
}

pub async fn column_width(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "of" => json(column_width::of(&args.text(0, "table"), &args.text(1, "column"), args.to(2, "intended")).await),
        _ => None,
    }
}
