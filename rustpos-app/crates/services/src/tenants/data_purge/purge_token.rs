//! `App\Services\Tenancy\DataPurge\PurgeToken`: the encrypted receipt that a preview gives the operator, and that a request to
//! delete or restore must bring. It names the tenant, the operator and exactly what was previewed,
//! and the server refuses it too soon after the preview, and too late.

use laravel::crypt;
use serde_json::{Map, Value};

use super::purge_config::{MIN_CONFIRM_SECONDS, TOKEN_TTL_SECONDS};
use crate::support::{exceptions, json};

pub const PURGE: &str = "purge";
pub const RESTORE: &str = "restore";

pub fn issue(kind: &str, mut claims: Map<String, Value>) -> laravel::Result<String> {
    claims.insert("kind".to_owned(), kind.into());
    claims.insert("issued_at".to_owned(), now().into());

    crypt::encrypt_string(&json::encode(&Value::Object(claims)))
}

/// The claims, when the token is of this kind and neither too young nor too old.
pub fn read(token: &str, kind: &str) -> laravel::Result<Map<String, Value>> {
    let claims = crypt::decrypt_string(token)
        .ok()
        .and_then(|text| serde_json::from_str::<Map<String, Value>>(&text).ok())
        .filter(|claims| claims.get("kind").and_then(Value::as_str) == Some(kind))
        .ok_or_else(|| invalid("This confirmation is not valid. Preview again."))?;

    let age = now() - claims.get("issued_at").and_then(Value::as_i64).unwrap_or(0);
    if age > TOKEN_TTL_SECONDS {
        return Err(invalid("This preview has expired. Preview again to continue."));
    }
    if age < MIN_CONFIRM_SECONDS {
        return Err(invalid(
            "Confirmed too quickly. Review the preview, wait for the countdown, then confirm.",
        ));
    }

    Ok(claims)
}

fn now() -> i64 {
    laravel::now().timestamp().as_second()
}

fn invalid(message: &str) -> laravel::Error {
    exceptions::invalid("token", message)
}
