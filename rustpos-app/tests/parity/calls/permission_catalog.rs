use serde_json::Value;

use super::json;
use crate::args::Args;
use app::models::User;
use app::services::permission_catalog;

pub async fn call(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match method {
        "matrix" => {
            let limit_to: Option<Vec<String>> = args.to(0, "limitTo");
            json(Ok(permission_catalog::matrix(limit_to.as_deref())))
        }
        "entitledMatrix" => json(permission_catalog::entitled_matrix(args.to(0, "tenantId")).await),
        "grantableFor" => {
            let actor = match args.optional_model::<User>(0, "actor").await {
                Ok(actor) => actor,
                Err(error) => return Some(Err(error)),
            };
            json(permission_catalog::grantable_for(actor.as_ref()).await)
        }
        "labelledOptions" => Some(Ok(permission_catalog::labelled_options()
            .into_iter()
            .map(|(name, label)| (name, Value::from(label)))
            .collect())),
        "allPermissionNames" => json(Ok(permission_catalog::all_permission_names())),
        _ => None,
    }
}
