use std::collections::HashMap;

use app::services::document_number_service as service;
use serde_json::Value;

use super::json;
use crate::args::Args;

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    let kind = || args.text(0, "kind");

    match method {
        "next" => json(service::next(&kind()).await),
        "peek" => json(service::peek(&kind()).await),
        "preview" => json(service::preview(&kind()).await),
        "highestIssued" => json(service::highest_issued(&kind()).await),
        "resync" => json(service::resync().await.map(HashMap::<_, _>::from_iter)),
        _ => None,
    }
}
