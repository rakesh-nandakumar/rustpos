//! The files that a scenario writes, on empty disks of its own as PHP's runner gives it.

use laravel::storage::{self, FakeDisk};
use laravel::stream::TryStreamExt;
use serde_json::{Map, Value, json};
use sha1::{Digest, Sha1};

pub struct Disks([(&'static str, FakeDisk); 2]);

impl Disks {
    /// Takes the application's disks away for the whole run.
    pub fn fake() -> laravel::Result<Self> {
        Ok(Self([
            ("local", storage::fake("local")?),
            ("public", storage::fake("public")?),
        ]))
    }

    /// Deletes what the last scenario wrote.
    pub async fn empty(&self) -> laravel::Result<()> {
        for (_, disk) in &self.0 {
            let files: Vec<String> = disk.all_files("").try_collect().await?;
            for file in files {
                disk.delete(&file).await?;
            }
        }

        Ok(())
    }

    /// `{ "disk/path": { bytes, sha1 } }`, as the golden file has it.
    pub async fn written(&self) -> laravel::Result<Value> {
        let mut written = Map::new();
        for (name, disk) in &self.0 {
            let files: Vec<String> = disk.all_files("").try_collect().await?;
            for file in files {
                let bytes = disk.get(&file).await?;
                let sha1: String = Sha1::digest(&bytes).iter().map(|byte| format!("{byte:02x}")).collect();
                written.insert(format!("{name}/{file}"), json!({ "bytes": bytes.len(), "sha1": sha1 }));
            }
        }

        Ok(Value::Object(written))
    }
}
