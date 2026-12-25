//! `App\Services\Tenancy\DataPurge\PurgeBackup`: the deleted rows, in a private gzipped file with one JSON object per line, in
//! this order. PHP's restore reads the files of this one, and the other way round.
//!
//! ```text
//! header    {type, version, tenant_id, created_at, order: [tables…], columns: {table: [cols…]}}
//! rows      {type, table, rows: [{col: value…}…]}          parents first, ascending id
//! nullify   {type, table, column, loose, rows: {id: old}}  rows that were only unlinked
//! reconcile {type, changes: [{kind, table, id, column, …}…]}
//! footer    {type, counts: {table: n}}
//! ```

use std::fs::File;
use std::io::{BufRead, BufReader, BufWriter, Read, Write};

use flate2::Compression;
use flate2::read::MultiGzDecoder;
use flate2::write::GzEncoder;
use laravel::config::filesystems::LocalDisk;
use laravel::storage::{self, Disk};
use laravel::task;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

use super::aborted;
use super::purge_config::BACKUP_DIRECTORY;
use super::purge_graph::JsonRow;
use crate::config::TenancyPurge;
use crate::support::json as php_json;

pub const VERSION: u64 = 1;

/// A line ends after this many bytes of rows, or this many rows.
const CHUNK_BYTES: usize = 1_000_000;
const CHUNK_ROWS: usize = 200;

const NOT_WRITTEN: &str = "The backup file could not be written (disk full?), so nothing was deleted.";

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Finished {
    pub bytes: u64,
    pub sha256: String,
}

pub fn relative_path_for(tenant_id: u64, uuid: &str) -> String {
    format!("{BACKUP_DIRECTORY}/{tenant_id}/{uuid}.ndjson.gz")
}

/// Where point-filament keeps its private files, or the `local` disk.
pub fn disk() -> laravel::Result<Disk> {
    match &laravel::config().section::<TenancyPurge>().backup_root {
        Some(root) => Ok(storage::build(LocalDisk::new(root))?),
        None => Ok(storage::disk("local")?),
    }
}

pub fn absolute_path(relative_path: &str) -> laravel::Result<std::path::PathBuf> {
    disk()?
        .path(relative_path)?
        .ok_or_else(|| aborted("Backups must be on a disk of this server."))
}

pub async fn exists(relative_path: &str) -> laravel::Result<bool> {
    disk()?.exists(relative_path).await
}

pub async fn delete(relative_path: &str) -> laravel::Result<()> {
    disk()?.delete(relative_path).await
}

/// The file's SHA-256.
pub async fn checksum(relative_path: &str) -> laravel::Result<String> {
    let path = absolute_path(relative_path)?;

    task::spawn_blocking(move || {
        let mut hash = Sha256::new();
        let mut file = File::open(path)?;
        let mut buffer = vec![0; 1 << 20];
        loop {
            match file.read(&mut buffer)? {
                0 => break,
                length => hash.update(&buffer[..length]),
            }
        }

        Ok(hash.finalize().iter().map(|byte| format!("{byte:02x}")).collect())
    })
    .await?
}

/// Writes one backup. When the purge fails, [`abort`](Self::abort) takes the file away.
#[derive(Default)]
pub struct PurgeBackup {
    writer: Option<GzEncoder<BufWriter<File>>>,
    relative_path: Option<String>,
}

impl PurgeBackup {
    pub async fn open(&mut self, relative_path: &str) -> laravel::Result<()> {
        let failed = || aborted("The backup file could not be created, so nothing was deleted.");

        if let Some((folder, _)) = relative_path.rsplit_once('/') {
            disk()?.make_directory(folder).await.map_err(|_| failed())?;
        }
        let file = File::create(absolute_path(relative_path)?).map_err(|_| failed())?;
        self.writer = Some(GzEncoder::new(BufWriter::new(file), Compression::new(6)));
        self.relative_path = Some(relative_path.to_owned());

        Ok(())
    }

    pub fn write(&mut self, record: &Value) -> laravel::Result<()> {
        // The two line separators are the only characters that PHP escapes here and serde doesn't.
        let line = serde_json::to_string(record)?
            .replace('\u{2028}', "\\u2028")
            .replace('\u{2029}', "\\u2029");
        let writer = self.writer.as_mut().ok_or_else(|| aborted(NOT_WRITTEN))?;

        writeln!(writer, "{line}").map_err(|_| aborted(NOT_WRITTEN))
    }

    /// Writes the rows in groups, so that no line grows without end.
    pub fn write_rows(&mut self, table: &str, rows: Vec<JsonRow>) -> laravel::Result<()> {
        let mut group = Vec::new();
        let mut bytes = 0;
        for row in rows {
            let row = Value::Object(row);
            bytes += php_json::encode(&row).len();
            group.push(row);
            if group.len() >= CHUNK_ROWS || bytes >= CHUNK_BYTES {
                self.write_group(table, std::mem::take(&mut group))?;
                bytes = 0;
            }
        }
        if !group.is_empty() {
            self.write_group(table, group)?;
        }

        Ok(())
    }

    fn write_group(&mut self, table: &str, rows: Vec<Value>) -> laravel::Result<()> {
        self.write(&json!({ "type": "rows", "table": table, "rows": rows }))
    }

    /// Closes the file. Only when all of it is on the disk may the purge go on.
    pub async fn finish(&mut self) -> laravel::Result<Finished> {
        let (Some(writer), Some(path)) = (self.writer.take(), self.relative_path.as_deref()) else {
            return Err(aborted(NOT_WRITTEN));
        };
        let written = writer
            .finish()
            .and_then(|buffer| buffer.into_inner().map_err(std::io::IntoInnerError::into_error))
            .and_then(|file| file.sync_all());
        written.map_err(|_| aborted(NOT_WRITTEN))?;

        Ok(Finished {
            bytes: disk()?.size(path).await?,
            sha256: checksum(path).await?,
        })
    }

    /// Deletes what was written: the purge failed, and the database is as it was.
    pub async fn abort(&mut self) {
        // An open file can't be deleted on Windows.
        drop(self.writer.take());
        if let Some(path) = self.relative_path.take()
            && let Err(error) = delete(&path).await
        {
            tracing::warn!(path, ?error, "The backup of a failed purge could not be deleted");
        }
    }
}

/// The records of a backup, one after the other.
pub fn read(relative_path: &str) -> laravel::Result<impl Iterator<Item = laravel::Result<Value>>> {
    let file =
        File::open(absolute_path(relative_path)?).map_err(|_| aborted("The backup file could not be opened."))?;
    let mut file = BufReader::new(file);
    // PHP's gzopen() reads a file that isn't compressed as it is.
    let is_gzip = file.fill_buf()?.starts_with(&[0x1f, 0x8b]);
    let reader: Box<dyn Read + Send> = if is_gzip {
        Box::new(MultiGzDecoder::new(file))
    } else {
        Box::new(file)
    };
    let lines = BufReader::new(reader).lines();

    Ok(lines
        .map(|line| {
            let line = line.map_err(|_| corrupted())?;

            Ok(line.trim().to_owned())
        })
        .filter(|line| line.as_ref().map_or(true, |line| !line.is_empty()))
        .map(|line: laravel::Result<String>| serde_json::from_str(&line?).map_err(|_| corrupted())))
}

fn corrupted() -> laravel::Error {
    aborted("The backup file is corrupted and cannot be restored.")
}
