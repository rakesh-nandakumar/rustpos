//! `App\Services\Storage\StorageConfig`: the platform's one place for files, a Cloudflare R2 bucket.
//!
//! Each field comes from what Master Control → Storage saved, or else from the environment, so an
//! operator who saves only a bucket keeps the environment's credentials.

use laravel::config::app::Environment;
use laravel::config::filesystems::S3Disk;
use laravel::storage::{self, Disk};
use serde_json::Value;

use crate::config::R2;
use crate::models::central::StorageSetting;
use crate::support::{exceptions, php};
use crate::tenancy::context;

pub const NOT_CONFIGURED: &str = "App\\Exceptions\\StorageNotConfiguredException";

/// The configuration that counts.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Resolved {
    /// The bucket `local_dev` on a developer's machine: the `public` disk.
    Local,
    Bucket(Bucket),
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Bucket {
    pub bucket: String,
    pub region: String,
    pub endpoint: Option<String>,
    /// The bucket's public host.
    pub url: Option<String>,
    pub key: String,
    pub secret: String,
}

/// What is saved, as one request remembers it.
#[derive(Clone, Debug, Default)]
pub struct Remembered {
    pub quota_bytes: Option<u64>,
    pub resolved: Option<Resolved>,
}

/// The configuration, or `None` when there isn't enough of it to reach a bucket.
pub async fn resolve() -> laravel::Result<Option<Resolved>> {
    Ok(remembered().await.resolved)
}

/// `flush()`: the next question reads the saved row again.
pub fn flush() {
    context::current().forget_storage();
}

/// How much the platform may store, in bytes, or `None` for no limit.
pub async fn quota_bytes() -> laravel::Result<Option<u64>> {
    Ok(remembered().await.quota_bytes)
}

pub async fn is_configured() -> laravel::Result<bool> {
    Ok(resolve().await?.is_some())
}

/// `resolveOrFail()`.
pub async fn resolve_or_fail() -> laravel::Result<Resolved> {
    resolve().await?.ok_or_else(|| {
        exceptions::exception(
            NOT_CONFIGURED,
            "File storage is not configured. Add the Cloudflare R2 bucket and credentials in Master Control → \
             Storage, or set the CLOUDFLARE_R2_* values in .env.",
        )
    })
}

/// The disk of the configuration.
pub async fn disk() -> laravel::Result<Disk> {
    let bucket = match resolve_or_fail().await? {
        Resolved::Local => return Ok(storage::disk("public")?),
        Resolved::Bucket(bucket) => bucket,
    };
    let mut disk = S3Disk::new(bucket.bucket, bucket.region)
        .credentials(bucket.key, bucket.secret)
        .path_style();
    if let Some(endpoint) = bucket.endpoint {
        disk = disk.endpoint(endpoint);
    }
    if let Some(url) = bucket.url {
        disk = disk.public_url(url);
    }

    Ok(storage::build(disk)?)
}

/// One request reads the saved row and decrypts it once: a grid of products asks for each image.
async fn remembered() -> Remembered {
    let context = context::current();
    if let Some(known) = context.storage() {
        return known;
    }

    // Without the table, or without the key to read the row, the environment answers.
    let row = StorageSetting::current().await.ok().flatten();
    let config = laravel::config();
    let read = Remembered {
        quota_bytes: row.as_ref().and_then(|row| row.quota_bytes),
        resolved: layered(
            row.and_then(|row| row.decoded_config()).as_ref(),
            config.section::<R2>(),
        ),
    };
    context.remember_storage(read.clone());

    read
}

fn layered(stored: Option<&Value>, env: &R2) -> Option<Resolved> {
    if env.bucket.as_deref() == Some("local_dev") && laravel::config().app.env == Environment::Local {
        return Some(Resolved::Local);
    }

    // A blank field that was saved leaves the choice to the environment.
    let field = |name: &str, env: &Option<String>| {
        let saved = stored
            .and_then(|stored| stored[name].as_str())
            .filter(|text| !php::blank(Some(text)));

        saved.or(env.as_deref()).map(str::to_owned)
    };
    let given = |text: Option<String>| text.filter(|text| !php::blank(Some(text)));

    Some(Resolved::Bucket(Bucket {
        bucket: given(field("bucket", &env.bucket))?,
        key: given(field("key", &env.key))?,
        region: given(field("region", &env.region)).unwrap_or_else(|| "auto".to_owned()),
        endpoint: given(field("endpoint", &env.endpoint)),
        url: given(field("url", &env.url)),
        secret: field("secret", &env.secret).unwrap_or_default(),
    }))
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::{Bucket, R2, Resolved, layered};

    fn env() -> R2 {
        R2 {
            key: Some("env-key".to_owned()),
            secret: Some("env-secret".to_owned()),
            region: None,
            bucket: Some("env-bucket".to_owned()),
            url: Some("https://files.example".to_owned()),
            endpoint: Some("https://r2.example".to_owned()),
        }
    }

    #[test]
    fn saved_fields_come_before_the_environment() {
        let stored = json!({ "bucket": "saved", "key": " ", "region": null, "url": "https://cdn.example" });

        assert_eq!(
            layered(Some(&stored), &env()),
            Some(Resolved::Bucket(Bucket {
                bucket: "saved".to_owned(),
                region: "auto".to_owned(),
                endpoint: Some("https://r2.example".to_owned()),
                url: Some("https://cdn.example".to_owned()),
                key: "env-key".to_owned(),
                secret: "env-secret".to_owned(),
            }))
        );
    }

    #[test]
    fn a_bucket_and_a_key_are_the_least() {
        assert_eq!(layered(None, &R2 { key: None, ..env() }), None);
        assert_eq!(
            layered(
                None,
                &R2 {
                    bucket: Some(String::new()),
                    ..env()
                }
            ),
            None
        );
        assert!(layered(None, &env()).is_some());
    }
}
