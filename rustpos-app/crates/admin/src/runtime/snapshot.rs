//! The state of a screen between requests: the browser keeps it, and can't change it unseen.

use hmac::{Hmac, KeyInit, Mac};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use sha2::Sha256;

use data::tenancy::context;

#[derive(Debug, Default, Serialize, Deserialize)]
pub(crate) struct Snapshot {
    pub screen: String,
    pub params: Value,
    /// Null until the screen is mounted: a lazy one comes without it.
    pub state: Value,
    #[serde(default, skip_serializing_if = "Map::is_empty")]
    pub errors: Map<String, Value>,
    /// The screens inside this one, by key, with a digest of what they were given.
    #[serde(default, skip_serializing_if = "Map::is_empty")]
    pub children: Map<String, Value>,
}

impl Snapshot {
    /// The text for the browser, with its checksum.
    pub fn seal(&self) -> laravel::Result<(String, String)> {
        let text = serde_json::to_string(self)?;
        let checksum = hex(&signature(&text)?.finalize().into_bytes());

        Ok((text, checksum))
    }

    /// Reads what [`Self::seal`] wrote for the same panel and tenant.
    pub fn open(text: &str, checksum: &str) -> laravel::Result<Self> {
        let expired = || laravel::abort_with(419, "This page has expired.");
        let checksum = unhex(checksum).ok_or_else(expired)?;
        signature(text)?.verify_slice(&checksum).map_err(|_| expired())?;

        Ok(serde_json::from_str(text)?)
    }
}

/// The key is made from the `APP_KEY` for these snapshots only, and for one tenant's.
fn signature(text: &str) -> laravel::Result<Hmac<Sha256>> {
    let context = context::current();
    let owner = match context.tenant_id() {
        Some(tenant) if !context.is_central() => format!("tenant:{tenant}"),
        _ => "central".to_owned(),
    };
    let config = laravel::config();
    let key = config.app.key.as_deref().unwrap_or_default();
    let mut derived = keyed(key.as_bytes())?;
    derived.update(b"admin-screen:");
    derived.update(owner.as_bytes());
    let mut signature = keyed(&derived.finalize().into_bytes())?;
    signature.update(text.as_bytes());

    Ok(signature)
}

fn keyed(key: &[u8]) -> laravel::Result<Hmac<Sha256>> {
    Hmac::new_from_slice(key).map_err(|error| data::support::exceptions::runtime(error.to_string()))
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|byte| format!("{byte:02x}")).collect()
}

fn unhex(text: &str) -> Option<Vec<u8>> {
    let digits = text.as_bytes().chunks(2);

    digits
        .map(|pair| u8::from_str_radix(std::str::from_utf8(pair).ok()?, 16).ok())
        .collect()
}
