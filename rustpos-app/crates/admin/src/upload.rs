//! Files on their way into a form: Livewire's `TemporaryUploadedFile`. The browser sends a file to
//! `POST _upload` and puts `livewire-file:<name>` in the field's state. The form's rules check the
//! file, and the screen then keeps it where it belongs.

use std::path::Path;
use std::time::{Duration, SystemTime};

use data::support::exceptions;
use futures_util::TryStreamExt;
use laravel::http::UploadedFile;
use laravel::storage::{self, Disk};
use laravel::str::uuid;
use serde::{Deserialize, Serialize};
use serde_json::Value;

const DISK: &str = "local";
const DIRECTORY: &str = "livewire-tmp";
const PREFIX: &str = "livewire-file:";

/// A file that a form got and nobody kept yet: `$state` of a `FileUpload` with `storeFiles(false)`.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
pub struct Upload {
    #[serde(skip)]
    id: String,
    /// Its name on the user's computer, which may be anything: `getClientOriginalName()`.
    pub name: String,
    /// In bytes.
    pub size: u64,
    /// By what's in it, when that's a known format: `getMimeType()`.
    pub mime: Option<String>,
}

fn disk() -> laravel::Result<Disk> {
    Ok(storage::disk(DISK)?)
}

/// Keeps a file that came to `POST _upload`, and returns the name that the browser knows it by.
/// The size limit of the request belongs to the route: Livewire's is 12 MB, or the largest
/// database archive.
pub async fn receive(file: &UploadedFile) -> laravel::Result<String> {
    remove_old().await?;
    let upload = Upload {
        id: uuid().to_string(),
        name: file.client_name().to_owned(),
        size: file.size(),
        mime: file.content_type().map(str::to_owned),
    };
    file.store_as(DIRECTORY, upload.id.clone()).disk(DISK).await?;
    disk()?.put(&upload.details(), serde_json::to_string(&upload)?).await?;

    Ok(upload.id)
}

/// Livewire's `cleanupOldUploads()`: files older than a day.
async fn remove_old() -> laravel::Result<()> {
    const DAY: Duration = Duration::from_hours(24);

    let disk = disk()?;
    let files: Vec<_> = disk.files(DIRECTORY).try_collect().await?;
    for file in files {
        let path = file;
        let Some(modified) = disk.last_modified(&path).await? else {
            continue;
        };
        if SystemTime::now().duration_since(modified).is_ok_and(|age| age > DAY) {
            disk.delete(&path).await?;
        }
    }

    Ok(())
}

/// Whether a stored file is still on its disk.
pub(crate) async fn exists(disk: Option<&str>, path: &str) -> laravel::Result<bool> {
    match disk {
        Some(disk) => Ok(storage::disk(disk)?.exists(path).await?),
        None => Ok(storage::exists(path).await?),
    }
}

impl Upload {
    /// Whether a state names an uploaded file, not one that's stored already.
    pub(crate) fn is_reference(state: &Value) -> bool {
        state.as_str().is_some_and(|text| text.starts_with(PREFIX))
    }

    /// The file of a field's state, unless it's something else or the file is gone.
    pub async fn from_state(state: &Value) -> laravel::Result<Option<Self>> {
        let Some(id) = state.as_str().and_then(|text| text.strip_prefix(PREFIX)) else {
            return Ok(None);
        };
        // The browser sends the name back, so it could name any other file.
        if id.is_empty() || !id.bytes().all(|byte| byte.is_ascii_hexdigit() || byte == b'-') {
            return Ok(None);
        }
        let known = Self {
            id: id.to_owned(),
            name: String::new(),
            size: 0,
            mime: None,
        };
        let disk = disk()?;
        if !disk.exists(&known.path()).await? || !disk.exists(&known.details()).await? {
            return Ok(None);
        }
        let details: Self = disk.json(&known.details()).await?;

        Ok(Some(Self {
            id: known.id,
            ..details
        }))
    }

    /// Where it is on the `local` disk.
    pub fn path(&self) -> String {
        format!("{DIRECTORY}/{}", self.id)
    }

    fn details(&self) -> String {
        format!("{DIRECTORY}/{}.json", self.id)
    }

    /// `$file->get()`.
    pub async fn bytes(&self) -> laravel::Result<Vec<u8>> {
        Ok(disk()?.get(&self.path()).await?.to_vec())
    }

    /// `$file->temporaryUrl()`: where the browser sees an image that isn't kept yet, or `None` for
    /// a file that it can't show.
    pub async fn temporary_url(&self) -> laravel::Result<Option<String>> {
        if self.preview_type().is_none() {
            return Ok(None);
        }

        Ok(Some(format!(
            "{}/_upload/{}",
            crate::panel::current()?.url().await?,
            self.id
        )))
    }

    /// The type that `GET _upload/{id}` answers with. Livewire also previews sounds, videos and SVG
    /// files; no form here takes one, and an SVG could carry a script.
    pub fn preview_type(&self) -> Option<&str> {
        const IMAGES: [&str; 5] = ["image/png", "image/gif", "image/bmp", "image/jpeg", "image/webp"];

        self.mime.as_deref().filter(|mime| IMAGES.contains(mime))
    }

    /// The file that `GET _upload/{id}` asks for.
    pub async fn find(id: &str) -> laravel::Result<Option<Self>> {
        Self::from_state(&format!("{PREFIX}{id}").into()).await
    }

    /// `$file->delete()`.
    pub async fn delete(&self) -> laravel::Result<()> {
        let disk = disk()?;
        disk.delete(&self.path()).await?;

        Ok(disk.delete(&self.details()).await?)
    }

    /// `getClientOriginalExtension()`, in small letters.
    pub fn extension(&self) -> String {
        Path::new(&self.name)
            .extension()
            .map(|extension| extension.to_string_lossy().to_lowercase())
            .unwrap_or_default()
    }

    /// Laravel's rules about a file.
    pub(crate) fn passes(&self, rule: &str, parameters: &[String]) -> laravel::Result<bool> {
        let kilobytes = self.size as f64 / 1024.0;
        let limit = || {
            parameters
                .first()
                .and_then(|limit| limit.trim().parse::<f64>().ok())
                .unwrap_or_default()
        };

        Ok(match rule {
            "file" | "nullable" | "required" => true,
            "max" => kilobytes <= limit(),
            "min" => kilobytes >= limit(),
            "size" => kilobytes == limit(),
            "extensions" => {
                !self.is_php(parameters) && parameters.iter().any(|known| known.to_lowercase() == self.extension())
            }
            "mimetypes" => !self.is_php(parameters) && self.has_type(parameters),
            rule => return Err(exceptions::logic(format!("The kit has no rule [{rule}] for files."))),
        })
    }

    /// `shouldBlockPhpUpload()`.
    fn is_php(&self, parameters: &[String]) -> bool {
        const PHP: [&str; 8] = ["php", "php3", "php4", "php5", "php7", "php8", "phtml", "phar"];

        !parameters.iter().any(|known| known == "php") && PHP.contains(&self.extension().trim())
    }

    fn has_type(&self, types: &[String]) -> bool {
        let Some(mime) = &self.mime else { return false };
        let group = mime.split('/').next().unwrap_or_default();

        types
            .iter()
            .any(|known| known == mime || *known == format!("{group}/*"))
    }
}
