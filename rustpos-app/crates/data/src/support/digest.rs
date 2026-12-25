//! The hashes that point-filament stores (SHA-256, HMAC under the `APP_KEY`, and bcrypt), the
//! random codes that they are of, and MD5 for fingerprints and cache keys.

use std::fmt::Write as _;

use hmac::{Hmac, KeyInit, Mac};
use md5::Md5;
use sha2::{Digest, Sha256};

use super::exceptions;

/// `hash('sha256', $text)`.
pub fn sha256(text: &str) -> String {
    hex(&Sha256::digest(text))
}

/// `md5($text)`. Only for telling contents apart, never for a secret.
pub fn md5(text: &str) -> String {
    hex(&Md5::digest(text))
}

/// `hash_hmac('sha256', $text, (string) config('app.key'))`. The key is the setting's own text,
/// `base64:` and all, not the bytes it encodes.
pub fn keyed(text: &str) -> String {
    let config = laravel::config();
    let key = config.app.key.as_deref().unwrap_or_default();
    let mut mac = Hmac::<Sha256>::new_from_slice(key.as_bytes()).expect("HMAC accepts a key of any length");
    mac.update(text.as_bytes());

    hex(&mac.finalize().into_bytes())
}

/// `Hash::check($value, $hash)`, which takes as long as bcrypt does. PHP throws on a hash of
/// another algorithm.
pub async fn password_matches(value: &str, hash: Option<&str>) -> laravel::Result<bool> {
    let Some(hash) = hash.filter(|hash| !hash.is_empty()) else {
        return Ok(false);
    };
    if !(hash.starts_with("$2y$") && hash.len() == 60) {
        return Err(exceptions::runtime("This password does not use the Bcrypt algorithm."));
    }

    Ok(laravel::hash::check(value, hash).await)
}

/// `random_int($min, $max)`: every number in the range is as likely, from the system's secure source.
pub fn random_int(min: u64, max: u64) -> u64 {
    let span = max - min + 1;
    // Numbers past the last whole span would favour the low end of the range.
    let limit = u64::MAX - u64::MAX % span;

    loop {
        let number = getrandom::u64().expect("the system has a random source");
        if number < limit {
            return min + number % span;
        }
    }
}

fn hex(bytes: &[u8]) -> String {
    bytes
        .iter()
        .fold(String::with_capacity(bytes.len() * 2), |mut text, byte| {
            write!(text, "{byte:02x}").expect("writing to a string succeeds");
            text
        })
}
