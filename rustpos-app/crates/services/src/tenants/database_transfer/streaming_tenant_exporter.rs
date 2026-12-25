//! `App\Services\Tenancy\DatabaseTransfer\StreamingTenantExporter`: a business's data into a file,
//! a chunk at a time, from one moment's view of the database. The business keeps trading meanwhile,
//! so no row is locked.

use std::collections::{HashMap, HashSet};
use std::fs::{File, OpenOptions};
use std::io::{Read, Seek, SeekFrom, Write};
use std::path::PathBuf;

use laravel::db::{Condition, col};
use laravel::model::create;
use laravel::str;
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::rows::{self, Row, Side, hex, text};
use super::sql_archive::{self, BODY_HEADER, RowEncoder, table_definition};
use super::tenant_database_export_service;
use super::tenant_database_service::{
    check_values, decrypt_mfa, drop_zero_links, is_actor, may_be_zero, remap_extras, rules, valid_key,
};
use super::transfer_schema::{Table, TransferSchema, external_name};
use super::{CHUNK_ROWS, FOLDER, disk, max_bytes, max_rows, refused, transfer_files};
use crate::models::central::{CentralAdmin, Tenant, TenantDatabaseBackup};
use crate::support::json::PhpJson;

/// Where an export that somebody watches reports how far it got.
#[derive(Clone, Debug)]
pub struct Progress(pub String);

#[derive(Clone, Debug, Default)]
pub struct State {
    pub stage: String,
    pub processed_rows: u64,
    pub total_rows: u64,
    pub bytes: u64,
}

struct Notify<'a> {
    progress: Option<&'a Progress>,
    state: State,
}

impl Notify<'_> {
    async fn stage(&mut self, stage: &str) -> laravel::Result<()> {
        self.state.stage = stage.to_owned();
        match self.progress {
            Some(Progress(operation)) => tenant_database_export_service::report(operation, &self.state).await,
            None => Ok(()),
        }
    }
}

pub async fn export(
    tenant: &Tenant,
    admin: &CentralAdmin,
    progress: Option<&Progress>,
    export_id: Option<&str>,
) -> laravel::Result<TenantDatabaseBackup> {
    let uuid = export_id.map_or_else(|| str::uuid().to_string(), str::to_owned);
    if !valid_key(&uuid, false) {
        return Err(refused("Invalid export reference."));
    }
    let path = format!("{FOLDER}/{uuid}.sql");
    let staging = format!("{FOLDER}/.{uuid}.partial");
    let disk = disk()?;
    let mut notify = Notify {
        progress,
        state: State::default(),
    };

    let result = async {
        notify.stage("Reading database schema").await?;
        // One moment's view, so that trade goes on during the export. Locking reads would read
        // past it.
        let side = Side::snapshot();
        let schema = TransferSchema::load(&side).await?;

        side.connection()?
            .transaction(async |_| write(&schema, tenant, admin, &uuid, &path, &staging, &mut notify).await)
            .await
    }
    .await;

    if result.is_err() {
        for file in [&path, &staging] {
            if let Err(cleanup) = disk.delete(file).await {
                tracing::error!(error = ?cleanup, "A database file could not be deleted");
            }
        }
    }

    result
}

struct Staging {
    file: File,
    hash: Sha256,
    bytes: u64,
}

const NOT_WRITTEN: &str = "The export could not be written. Check private temporary storage space.";

impl Staging {
    fn put(&mut self, text: &str) -> laravel::Result<()> {
        self.bytes += text.len() as u64;
        if self.bytes > max_bytes() {
            return Err(refused("The database exceeds the configured export size limit."));
        }
        self.file.write_all(text.as_bytes()).map_err(|_| refused(NOT_WRITTEN))?;
        self.hash.update(text.as_bytes());

        Ok(())
    }
}

async fn write(
    schema: &TransferSchema,
    tenant: &Tenant,
    admin: &CentralAdmin,
    uuid: &str,
    path: &str,
    staging: &str,
    notify: &mut Notify<'_>,
) -> laravel::Result<TenantDatabaseBackup> {
    notify.stage("Counting business records").await?;
    let mut counts: Vec<(String, u64)> = Vec::new();
    for (table, _) in schema.all() {
        let count = query(schema, table, tenant.id)?.count().await?;
        notify.state.total_rows += count;
        if notify.state.total_rows > max_rows() {
            return Err(refused("The database exceeds the configured row limit."));
        }
        counts.push((table.clone(), count));
    }

    // A checksum always has the same length: keep the first line's place, and write it again once
    // the body's checksum is known. The body is never copied.
    let placeholder = sql_archive::header(schema, &counts, &tenant.name, &"0".repeat(64)).await?;
    let unavailable = || refused("Private temporary storage is unavailable for the export.");
    let disk = disk()?;
    disk.make_directory(FOLDER).await?;
    let staged: PathBuf = disk.path(staging)?.ok_or_else(unavailable)?;
    let file = OpenOptions::new()
        .read(true)
        .write(true)
        .create_new(true)
        .open(&staged)
        .map_err(|_| unavailable())?;
    let mut target = Staging {
        file,
        hash: Sha256::new(),
        bytes: placeholder.len() as u64,
    };
    target
        .file
        .write_all(placeholder.as_bytes())
        .map_err(|_| refused(NOT_WRITTEN))?;
    notify.state.bytes = target.bytes;
    target.put(BODY_HEADER)?;

    for ((table, definition), (_, count)) in schema.all().zip(&counts) {
        let stage = format!("Exporting {}", external_name(table));
        notify.stage(&stage).await?;
        if *count > 0 {
            validate_relationships(schema, table, tenant.id, definition).await?;
        }
        target.put(&format!("{}\n", table_definition(schema, table)?))?;
        let encoder = RowEncoder::new(schema, table)?;
        let mut chunks = Chunks::new(schema, table, tenant.id, definition)?;
        let mut written = 0;
        while let Some(mut rows) = chunks.next().await? {
            prepare(schema, table, &mut rows, tenant.id).await?;
            // One write for each chunk, not one for every row.
            let buffer: String = rows.iter().map(|row| encoder.encode(row)).collect();
            target.put(&buffer)?;
            written += rows.len() as u64;
            notify.state.processed_rows += rows.len() as u64;
            notify.state.bytes = target.bytes;
            notify.stage(&stage).await?;
        }
        if written != *count {
            return Err(refused(format!(
                "Snapshot row count changed for {table}. Retry the export."
            )));
        }
    }

    notify.state.bytes = target.bytes;
    notify.stage("Finalizing SQL archive").await?;
    let body_hash = hex(&target.hash.clone().finalize());
    let header = sql_archive::header(schema, &counts, &tenant.name, &body_hash).await?;
    let not_finalized = || refused("The SQL archive header could not be finalized. Retry the export.");
    if placeholder.len() != header.len() {
        return Err(not_finalized());
    }
    let mut file = target.file;
    file.seek(SeekFrom::Start(0)).map_err(|_| not_finalized())?;
    file.write_all(header.as_bytes()).map_err(|_| refused(NOT_WRITTEN))?;
    file.sync_all()
        .map_err(|_| refused("The SQL archive header failed verification."))?;
    drop(file);

    notify.stage("Verifying saved backup").await?;
    let (bytes, expected) = (target.bytes, header.into_bytes());
    let source = staged.clone();
    let sha256 = laravel::task::spawn_blocking(move || verify(source, &expected, &body_hash, bytes)).await??;

    notify.stage("Saving private backup").await?;
    // A rename of the verified file, not a copy.
    disk.move_to(staging, path).await?;

    notify.stage("Recording verified backup").await?;
    let summary: Map<String, Value> = counts.into_iter().map(|(table, count)| (table, json!(count))).collect();

    create!(TenantDatabaseBackup {
        uuid: uuid.to_owned(),
        tenant_id: tenant.id,
        tenant_name: tenant.name.clone(),
        tenant_slug: tenant.slug.clone(),
        central_admin_id: Some(admin.id),
        reason: "export".to_owned(),
        path: path.to_owned(),
        bytes: bytes,
        sha256: sha256,
        summary: PhpJson(Value::Object(summary)),
    })
    .await
}

/// Reads the file back: its first line, its body's checksum and its size. Returns the whole file's
/// checksum.
fn verify(path: PathBuf, header: &[u8], body_hash: &str, bytes: u64) -> laravel::Result<String> {
    let unreadable = |_| refused("The saved export could not be read for verification.");
    let mut file = File::open(path).map_err(unreadable)?;
    let mut first = vec![0; header.len()];
    file.read_exact(&mut first).map_err(unreadable)?;
    if first != header {
        return Err(refused("The SQL archive header failed verification."));
    }
    let mut body = Sha256::new();
    let mut whole = Sha256::new();
    whole.update(&first);
    let mut size = first.len() as u64;
    let mut buffer = vec![0; 1 << 20];
    loop {
        let read = file.read(&mut buffer).map_err(unreadable)?;
        if read == 0 {
            break;
        }
        body.update(&buffer[..read]);
        whole.update(&buffer[..read]);
        size += read as u64;
    }
    if hex(&body.finalize()) != body_hash || size != bytes {
        return Err(refused("The saved export failed its integrity check."));
    }

    Ok(hex(&whole.finalize()))
}

fn query(schema: &TransferSchema, table: &str, tenant_id: u64) -> laravel::Result<laravel::db::Builder> {
    if schema.tables.contains_key(table) {
        schema.owned(table, tenant_id)
    } else {
        Ok(schema.side().table(table))
    }
}

/// Every ordinary link of a table's rows must lead to a row of the file.
async fn validate_relationships(
    schema: &TransferSchema,
    table: &str,
    tenant_id: u64,
    definition: &Table,
) -> laravel::Result<()> {
    for (column, parent) in &definition.fks {
        if is_actor(definition, column, parent) {
            continue;
        }
        let parents = query(schema, parent, tenant_id)?.select(["id"]);
        let mut orphaned = query(schema, table, tenant_id)?
            .filter(col(column.clone()).is_not_null() & col(column.clone()).is_not_in(parents));
        if may_be_zero(definition, column) {
            orphaned = orphaned.filter(col(column.clone()).ne(0));
        }
        if orphaned.exists().await? {
            return Err(refused(format!(
                "Missing or foreign business reference: {table}.{column} -> {parent}."
            )));
        }
    }

    Ok(())
}

/// A table's rows, [`CHUNK_ROWS`] at a time: after the last key where the table has one, or by
/// offset where it has none.
struct Chunks {
    query: laravel::db::Builder,
    columns: Vec<String>,
    /// Each key column, and whether it holds whole numbers.
    keys: Vec<(String, bool)>,
    last: Option<Row>,
    offset: u64,
    done: bool,
}

impl Chunks {
    fn new(schema: &TransferSchema, table: &str, tenant_id: u64, definition: &Table) -> laravel::Result<Self> {
        let columns = schema.columns(table)?;
        let mut names: Vec<String> = Vec::new();
        if definition.columns.contains_key("id") {
            names.push("id".to_owned());
        } else {
            let unique = definition.unique.iter().find_map(|index| {
                let columns: Vec<String> = index.columns.iter().flatten().cloned().collect();
                let usable = !columns.is_empty()
                    && columns.len() == index.columns.len()
                    && columns.iter().all(|column| definition.required(column));

                usable.then_some(columns)
            });
            names.extend(unique.unwrap_or_default());
        }

        let mut query = query(schema, table, tenant_id)?;
        for column in if names.is_empty() { &columns } else { &names } {
            query = query.order_by(col(column.clone()).asc());
        }
        let keys = names
            .into_iter()
            .map(|name| {
                let integer = definition.columns.get(&name).is_some_and(|c| c.kind.contains("int"));

                (name, integer)
            })
            .collect();

        Ok(Self {
            query,
            columns,
            keys,
            last: None,
            offset: 0,
            done: false,
        })
    }

    async fn next(&mut self) -> laravel::Result<Option<Vec<Row>>> {
        if self.done {
            return Ok(None);
        }
        let mut query = self.query.clone();
        if let (Some(last), false) = (&self.last, self.keys.is_empty()) {
            query = query.filter(self.after(last)?);
        } else if self.keys.is_empty() {
            query = query.offset(self.offset);
        }
        let rows = rows::get(query.limit(CHUNK_ROWS as u64), &self.columns).await?;
        self.done = rows.len() < CHUNK_ROWS;
        self.offset += rows.len() as u64;
        self.last = rows.last().cloned();

        Ok((!rows.is_empty()).then_some(rows))
    }

    /// `(k1 > a) or (k1 = a and k2 > b) or ...`
    fn after(&self, last: &Row) -> laravel::Result<Condition> {
        let compare = |(name, integer): &(String, bool), greater: bool| -> laravel::Result<Condition> {
            let value = text(last, name).ok_or_else(|| refused("A key of the export is empty."))?;
            let column = col(name.clone());

            Ok(match value.parse::<i64>() {
                Ok(number) if *integer => {
                    if greater {
                        column.gt(number)
                    } else {
                        column.eq(number)
                    }
                }
                _ => {
                    let value = value.to_owned();
                    if greater { column.gt(value) } else { column.eq(value) }
                }
            })
        };
        let mut either: Option<Condition> = None;
        for (index, key) in self.keys.iter().enumerate() {
            let mut all = compare(key, true)?;
            for previous in &self.keys[..index] {
                all = compare(previous, false)? & all;
            }
            either = Some(match either {
                Some(either) => either | all,
                None => all,
            });
        }

        either.ok_or_else(|| refused("A key of the export is empty."))
    }
}

/// `prepareExportChunk()`: nulls names that lead nowhere, opens what is encrypted, makes file
/// paths portable and checks every value and embedded id, loading only the ids that the chunk
/// names.
async fn prepare(schema: &TransferSchema, table: &str, rows: &mut [Row], tenant_id: u64) -> laravel::Result<()> {
    let definition = schema.definition(table)?;
    let columns = schema.columns(table)?;
    let rules = rules(definition, &columns);
    let integer = schema.integer_key(table);
    let actors: Vec<&String> = definition
        .fks
        .iter()
        .filter(|(column, parent)| is_actor(definition, column, parent))
        .map(|(column, _)| column)
        .collect();

    let mut needed: HashMap<String, HashSet<String>> = HashMap::new();
    for row in rows.iter_mut() {
        drop_zero_links(definition, row);
        for column in &actors {
            if let Some(id) = text(row, column) {
                needed.entry("users".into()).or_default().insert(id.to_owned());
            }
        }
        remap_extras(table, row, tenant_id, &mut |parent, id| {
            let key = id.as_str().map_or_else(|| id.to_string(), str::to_owned);
            needed.entry(parent.to_owned()).or_default().insert(key);

            Some(id.clone())
        })?;
    }

    let mut found: HashMap<String, HashSet<String>> = HashMap::new();
    for (parent, ids) in needed {
        if schema.definition(&parent).is_err() {
            continue;
        }
        let ids: Vec<String> = ids.into_iter().collect();
        for chunk in ids.chunks(500) {
            let lookup = query(schema, &parent, tenant_id)?.filter(col("id").is_in(chunk.to_vec()));
            let present = rows::get(lookup, &["id".to_owned()]).await?;
            found
                .entry(parent.clone())
                .or_default()
                .extend(present.iter().filter_map(|row| text(row, "id").map(str::to_owned)));
        }
    }
    let known = |parent: &str, id: &str| found.get(parent).is_some_and(|ids| ids.contains(id));

    for row in rows {
        for column in &actors {
            if text(row, column).is_some_and(|id| !known("users", id)) {
                row.insert((*column).clone(), None);
            }
        }
        if table == "users" {
            decrypt_mfa(row)?;
        }
        transfer_files::rewrite(row, None)?;
        remap_extras(table, row, tenant_id, &mut |parent, id| {
            let key = id.as_str().map_or_else(|| id.to_string(), str::to_owned);

            known(parent, &key).then(|| id.clone())
        })?;
        check_values(table, row, &rules)?;
        if definition.columns.contains_key("id") && !valid_key(text(row, "id").unwrap_or_default(), integer) {
            return Err(refused(format!("Invalid primary key in {table}.")));
        }
    }

    Ok(())
}
