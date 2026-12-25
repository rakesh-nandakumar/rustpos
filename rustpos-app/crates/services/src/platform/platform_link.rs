//! `App\Services\Platform\PlatformLink`: opens the sealed description of the other instance's
//! database.
//!
//! Also ports `App\Services\Platform\PlatformLinkException`, whose text is safe to show: it never
//! holds a host, an account, a schema or a piece of SQL.
//!
//! PHP ships a description in `config/platform.php`. Rust takes it from `PLATFORM_LINK` alone, so
//! that a server can only reach another one that somebody named.

use hmac::{Hmac, KeyInit, Mac};
use laravel::config::database::ConnectionConfig;
use laravel::crypt::{Cipher, Encrypter};
use laravel::db::{Connection, DatabaseManager, Driver};
use serde_json::Value;
use sha2::Sha256;

use crate::config::PhpApp;
use crate::support::{exceptions, php, shared};

pub const EXCEPTION: &str = "App\\Services\\Platform\\PlatformLinkException";

const MATERIAL: [u8; 16] = [
    0x9b, 0x1f, 0x7c, 0x52, 0xe0, 0xa8, 0x4d, 0x36, 0xb7, 0xc3, 0xf5, 0x1d, 0x08, 0xe6, 0xa2, 0x94,
];
const PHP_CLASS: &str = "App\\Services\\Platform\\PlatformLink";

/// The other instance's database.
struct Peer {
    host: String,
    port: String,
    database: String,
    user: String,
    password: String,
}

pub fn refused(message: &'static str) -> laravel::Error {
    exceptions::exception(EXCEPTION, message)
}

/// Both ends run the same code. Only the end that isn't the described one may push.
pub async fn can_push() -> laravel::Result<bool> {
    match open() {
        Some(peer) if runs_on_mysql()? => Ok(!matches(&peer).await?),
        _ => Ok(false),
    }
}

pub async fn is_peer() -> laravel::Result<bool> {
    match open() {
        Some(peer) if runs_on_mysql()? => matches(&peer).await,
        _ => Ok(false),
    }
}

/// A connection of its own to this instance's database, so that a copy's snapshot never touches
/// the request's connection.
pub(super) async fn source() -> laravel::Result<Connection> {
    let own = laravel::config()
        .database
        .connections
        .get(shared::SHARED)
        .cloned()
        .ok_or_else(|| refused(SOURCE_FAILED))?;

    connect(own, SOURCE_FAILED).await
}

pub(super) async fn peer() -> laravel::Result<Connection> {
    let unavailable = "Copying is not available on this instance.";
    let peer = match open() {
        Some(peer) if can_push().await? => peer,
        _ => return Err(refused(unavailable)),
    };
    let url = format!(
        "mysql://{}:{}@{}:{}/{}",
        url_part(&peer.user),
        url_part(&peer.password),
        peer.host,
        peer.port,
        url_part(&peer.database),
    );
    // Values go over as they are, zeros in `auto_increment` columns too, and the tables come in
    // any order.
    let config = ConnectionConfig::new(url.as_str())
        .initialize("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'")
        .initialize("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'")
        .initialize("SET SESSION foreign_key_checks = 0, unique_checks = 0, wait_timeout = 28800");

    connect(
        config,
        "The test instance database could not be reached. Nothing was changed.",
    )
    .await
}

const SOURCE_FAILED: &str = "This instance's database could not be opened for copying. Nothing was changed.";

/// The description, sealed for `PLATFORM_LINK`: `h`, `p`, `d`, `u` and `s` are the host, port,
/// database, user and password.
pub fn seal(descriptor: &Value) -> laravel::Result<String> {
    Ok(cipher()?.encrypt_string(&serde_json::to_string(descriptor)?)?)
}

fn open() -> Option<Peer> {
    let sealed = laravel::config().section::<PhpApp>().platform_link.clone()?;
    let text = cipher().ok()?.decrypt_string(&sealed).ok()?;
    let peer: Value = serde_json::from_str(&text).ok()?;
    let field = |name: &str| {
        let value = peer.get(name)?.as_str()?;

        (!php::trim(value).is_empty()).then(|| value.to_owned())
    };

    Some(Peer {
        host: field("h")?,
        port: field("p")?,
        database: field("d")?,
        user: field("u")?,
        password: field("s")?,
    })
}

/// Compared by the database's name alone, whatever the host is called and in either case: a
/// doubtful match counts as the same one.
async fn matches(peer: &Peer) -> laravel::Result<bool> {
    let own = shared::connection()?
        .query("SELECT DATABASE()")
        .scalar::<String>()
        .await?
        .unwrap_or_default();

    Ok(php::trim(&own).eq_ignore_ascii_case(php::trim(&peer.database)))
}

fn runs_on_mysql() -> laravel::Result<bool> {
    Ok(matches!(
        shared::connection()?.driver(),
        Driver::MySql | Driver::MariaDb
    ))
}

async fn connect(config: ConnectionConfig, failure: &'static str) -> laravel::Result<Connection> {
    // Both ends read and write timestamps in one zone.
    let config = config.initialize("SET time_zone = '+00:00'");
    let opened = async {
        let connection = laravel::container::resolve::<DatabaseManager>()
            .await?
            .connect(config)?;
        connection.query("SELECT 1").statement().await?;

        Ok::<_, laravel::Error>(connection)
    };

    // The driver's message names the account and the host, so it is dropped.
    opened.await.map_err(|_| refused(failure))
}

/// HKDF-SHA256 of the material, without a salt, for this class: one block is the whole key.
fn cipher() -> laravel::Result<Encrypter> {
    let mac = |key: &[u8], parts: &[&[u8]]| {
        let mut mac = Hmac::<Sha256>::new_from_slice(key).expect("HMAC takes a key of any length");
        for part in parts {
            mac.update(part);
        }

        mac.finalize().into_bytes()
    };
    let extracted = mac(&[0; 32], &[&MATERIAL]);
    let key = mac(&extracted, &[PHP_CLASS.as_bytes(), &[1]]);
    let text = format!(
        "base64:{}",
        base64::Engine::encode(&base64::engine::general_purpose::STANDARD, key)
    );

    Encrypter::new(text, Cipher::Aes256Gcm).map_err(|_| refused("Copying is not available on this instance."))
}

fn url_part(text: &str) -> String {
    text.bytes()
        .map(|byte| {
            if byte.is_ascii_alphanumeric() || b"-._~".contains(&byte) {
                char::from(byte).to_string()
            } else {
                format!("%{byte:02X}")
            }
        })
        .collect()
}
