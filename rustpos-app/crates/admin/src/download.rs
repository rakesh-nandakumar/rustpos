//! `response()->streamDownload(..)` from an action. A screen's request answers JSON, so the file
//! waits on the disk for the browser, which asks for it at once.

use std::time::{Duration, SystemTime};

use data::support::digest;
use data::tenancy::context;
use futures_util::TryStreamExt;
use laravel::storage;
use laravel::str::uuid;
use serde::{Deserialize, Serialize};

use crate::cx::Cx;

const DISK: &str = "local";
const DIRECTORY: &str = "admin-downloads";

#[derive(Deserialize, Serialize)]
struct Details {
    name: String,
    mime: String,
    /// Who may have it.
    owner: String,
}

/// A file for the browser: what `GET _download/{id}` answers with.
pub struct Download {
    pub name: String,
    pub mime: String,
    pub bytes: Vec<u8>,
}

impl Cx {
    /// Gives the browser a file to save.
    pub async fn download_file(&self, name: &str, mime: &str, bytes: Vec<u8>) -> laravel::Result<()> {
        remove_old().await?;
        let disk = storage::disk(DISK)?;
        let id = uuid().to_string();
        let details = Details {
            name: name.to_owned(),
            mime: mime.to_owned(),
            owner: owner(),
        };
        disk.put(&format!("{DIRECTORY}/{id}"), bytes).await?;
        disk.put(&format!("{DIRECTORY}/{id}.json"), serde_json::to_string(&details)?)
            .await?;
        self.download(format!("{}/_download/{id}", crate::panel::current()?.url().await?));

        Ok(())
    }
}

/// The signed-in account, as the file's owner.
fn owner() -> String {
    let context = context::current();
    let id = context.principal().map(|principal| principal.id());

    digest::sha256(&format!("{}:{id:?}", context.is_central()))
}

/// The file with this name, when the signed-in account asked for it.
pub async fn find(id: &str) -> laravel::Result<Option<Download>> {
    if id.is_empty() || !id.bytes().all(|byte| byte.is_ascii_hexdigit() || byte == b'-') {
        return Ok(None);
    }
    let disk = storage::disk(DISK)?;
    let (path, details) = (format!("{DIRECTORY}/{id}"), format!("{DIRECTORY}/{id}.json"));
    if !disk.exists(&details).await? {
        return Ok(None);
    }
    let details: Details = disk.json(&details).await?;
    if details.owner != owner() {
        return Ok(None);
    }

    Ok(Some(Download {
        name: details.name,
        mime: details.mime,
        bytes: disk.get(&path).await?.to_vec(),
    }))
}

/// Files that the browser had an hour to get.
async fn remove_old() -> laravel::Result<()> {
    const HOUR: Duration = Duration::from_hours(1);

    let disk = storage::disk(DISK)?;
    let files: Vec<_> = disk.files(DIRECTORY).try_collect().await?;
    for path in files {
        let Some(modified) = disk.last_modified(&path).await? else {
            continue;
        };
        if SystemTime::now().duration_since(modified).is_ok_and(|age| age > HOUR) {
            disk.delete(&path).await?;
        }
    }

    Ok(())
}
