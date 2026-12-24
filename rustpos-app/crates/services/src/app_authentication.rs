//! Filament's `AppAuthentication` for a landlord operator: the six digits of an authenticator app
//! (TOTP), and the recovery codes for when the app is lost.
//!
//! What was used is noted in PHP's cache and database, under PHP's locks: a code that signed
//! somebody in on one app is spent on the other.

use std::time::Duration;

use hmac::{Hmac, KeyInit, Mac};
use laravel::db::col;
use md5::{Digest, Md5};
use sha1::Sha1;

use crate::models::central::CentralAdmin;
use crate::support::{cache_lock, digest, exceptions, php_cache, shared};
use crate::tenancy::Scoped;

/// How many 30-second steps a code may be early or late.
const WINDOW: i64 = 8;

const PERIOD: i64 = 30;

/// `verifyCode($code, $secret, shouldPreventCodeReuse: true)`.
pub async fn verify_code(code: &str, secret: &str) -> laravel::Result<bool> {
    let key = format!("filament.app_authentication_codes.{}", md5(&format!("{secret}{code}")));
    let used = php_cache::integer(&key).await?;
    let now = laravel::now().timestamp().as_second() / PERIOD;
    let Some(step) = matching_step(code, &decode_secret(secret)?, now, used) else {
        return Ok(false);
    };
    // `verifyKeyNewer()` names the step only of a code that was used before.
    let step = if used.is_some() { step } else { now };
    php_cache::put_integer(&key, step, (WINDOW + 1) * 60).await?;

    Ok(true)
}

/// `verifyRecoveryCode($recoveryCode, $user)`. A code that matches is used up.
pub async fn verify_recovery_code(code: &str, admin: &CentralAdmin) -> laravel::Result<bool> {
    let owner = format!("{}:{}", CentralAdmin::PHP_CLASS, admin.id);
    let lock = format!("filament.app_authentication_recovery_codes.{}", md5(&owner));

    cache_lock::block(&lock, 10, Duration::from_secs(10), async || {
        shared::transaction(async |_| {
            let row = CentralAdmin::scoped().await?.filter(col("id").eq(admin.id));
            let Some(mut admin) = row.lock_for_update().first().await? else {
                return Ok(false);
            };
            let codes = admin.get_app_authentication_recovery_codes()?.unwrap_or_default();
            if codes.is_empty() {
                return Err(exceptions::logic(
                    "The user does not have any app authentication recovery codes.",
                ));
            }

            let mut remaining = Vec::with_capacity(codes.len());
            for hash in &codes {
                if !digest::password_matches(code, Some(hash)).await? {
                    remaining.push(hash.clone());
                }
            }
            let is_valid = remaining.len() < codes.len();
            if is_valid {
                admin.save_app_authentication_recovery_codes(Some(&remaining)).await?;
            }

            Ok(is_valid)
        })
        .await
    })
    .await
}

/// The step in the window whose code this is: one after `used`, when it was used before.
fn matching_step(code: &str, secret: &[u8], now: i64, used: Option<i64>) -> Option<i64> {
    let first = used.map_or(now - WINDOW, |used| (now - WINDOW).max(used + 1));

    (first..=now + WINDOW).find(|step| one_time_password(secret, *step) == code)
}

/// `oathTotp()`: RFC 6238 with SHA-1 and six digits.
fn one_time_password(secret: &[u8], step: i64) -> String {
    let mut mac = Hmac::<Sha1>::new_from_slice(secret).expect("HMAC accepts a key of any length");
    mac.update(&step.to_be_bytes());
    let hash = mac.finalize().into_bytes();
    let offset = usize::from(hash[19] & 0xf);
    let number = u32::from_be_bytes([hash[offset], hash[offset + 1], hash[offset + 2], hash[offset + 3]]);

    format!("{:06}", (number & 0x7fff_ffff) % 1_000_000)
}

/// Google2FA's `base32Decode()`, which refuses what Google's app can't hold.
fn decode_secret(secret: &str) -> laravel::Result<Vec<u8>> {
    let refuse = |class, message| Err(exceptions::exception(class, message));
    let secret = secret.to_ascii_uppercase();
    if !secret.bytes().all(|byte| matches!(byte, b'A'..=b'Z' | b'2'..=b'7')) {
        return refuse(
            "PragmaRX\\Google2FA\\Exceptions\\InvalidCharactersException",
            "Invalid characters in the base32 string.",
        );
    }
    if !secret.len().is_power_of_two() {
        return refuse(
            "PragmaRX\\Google2FA\\Exceptions\\IncompatibleWithGoogleAuthenticatorException",
            "This secret key is not compatible with Google Authenticator.",
        );
    }
    if secret.len() < 16 {
        return refuse(
            "PragmaRX\\Google2FA\\Exceptions\\SecretKeyTooShortException",
            "Secret key is too short. Must be at least 16 base32 characters",
        );
    }

    let (mut bits, mut count, mut bytes) = (0_u32, 0, Vec::new());
    for byte in secret.bytes() {
        let value = if byte.is_ascii_digit() {
            byte - b'2' + 26
        } else {
            byte - b'A'
        };
        bits = (bits << 5) | u32::from(value);
        count += 5;
        if count >= 8 {
            count -= 8;
            bytes.push((bits >> count) as u8);
        }
    }

    Ok(bytes)
}

fn md5(text: &str) -> String {
    Md5::digest(text).iter().map(|byte| format!("{byte:02x}")).collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    const SECRET: &str = "GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ";

    #[test]
    fn codes_are_those_of_rfc_6238() {
        let secret = decode_secret(SECRET).unwrap();
        assert_eq!(secret, b"12345678901234567890");

        for (time, code) in [(59, "287082"), (1_111_111_109, "081804"), (20_000_000_000, "353130")] {
            assert_eq!(one_time_password(&secret, time / PERIOD), code);
        }
    }

    #[test]
    fn a_code_counts_for_eight_steps_and_once() {
        let secret = decode_secret(SECRET).unwrap();
        let code = one_time_password(&secret, 1000);

        for (now, used, step) in [
            (1000, None, Some(1000)),
            (1008, None, Some(1000)),
            (992, None, Some(1000)),
            (1009, None, None),
            (991, None, None),
            (1000, Some(1000), None),
            (1000, Some(999), Some(1000)),
        ] {
            assert_eq!(matching_step(&code, &secret, now, used), step, "{now} {used:?}");
        }
    }

    #[test]
    fn secrets_that_google_refuses_are_errors() {
        for secret in ["GEZDGNBV", "GEZDGNBVGY3TQOJQGEZ", "GEZDGNBVGY3TQOJ1", ""] {
            assert!(decode_secret(secret).is_err(), "{secret}");
        }
    }
}
