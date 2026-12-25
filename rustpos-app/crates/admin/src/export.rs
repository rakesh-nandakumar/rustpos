//! `Filament\Actions\Exports`: a table's rows as CSV and Excel files, with a message when they're
//! ready.
//!
//! PHP hands the work to its queue. Rust runs no queue worker while both apps are live, so it does
//! the work itself, beside the request. The row of `exports` and the files are the same.

use std::fmt;

use async_trait::async_trait;
use data::services::bell_notifications::{DownloadLink, Message};
use data::support::{clock, digest, exceptions, php, shared};
use data::tenancy::context;
use laravel::db::{Values, col};
use laravel::storage::{self, Disk};
use laravel::str::Str;
use laravel::{db::values, task};
use serde_json::Value;

use crate::action::{Action, ActionKind};
use crate::cx::Cx;
use crate::dynamic::{Dynamic, IntoDynamic};
use crate::notification::Notification;
use crate::props::dynamic;
use crate::query::Query;
use crate::record::Record;
use crate::registry;
use crate::schema::relations;
use crate::schema::{Actions, Checkbox, Component, Fieldset, Flex, TextInput};
use crate::table::{Table, TextColumn};
use crate::value::State;

const DISK: &str = "local";
/// How many rows one CSV file has: Filament's `$chunkSize`.
const CHUNK: u64 = 100;
const BOM: &str = "\u{feff}";

/// `Filament\Actions\Exports\ExportColumn`.
#[derive(Clone)]
pub struct ExportColumn {
    /// A column of the row, or a relation's: `customer.business_name`.
    pub name: &'static str,
    label: Option<String>,
    state: Option<Dynamic>,
    format: Option<Dynamic>,
    counts: Option<&'static str>,
}

impl ExportColumn {
    pub fn make(name: &'static str) -> Self {
        Self {
            name,
            label: None,
            state: None,
            format: None,
            counts: None,
        }
    }

    #[must_use]
    pub fn label(mut self, label: impl Into<String>) -> Self {
        self.label = Some(label.into());
        self
    }

    #[must_use]
    pub fn state<Marker>(mut self, state: impl IntoDynamic<Marker>) -> Self {
        self.state = Some(dynamic(state));
        self
    }

    /// The closure's `cx.state()` is the column's value.
    #[must_use]
    pub fn format_state_using<Marker>(mut self, format: impl IntoDynamic<Marker>) -> Self {
        self.format = Some(dynamic(format));
        self
    }

    /// `->counts('items')`.
    #[must_use]
    pub fn counts(mut self, relation: &'static str) -> Self {
        self.counts = Some(relation);
        self
    }

    /// `getLabel()`: without one, `customer.name` is "Customer".
    pub fn heading(&self) -> String {
        if let Some(label) = &self.label {
            return label.clone();
        }
        let name = self.name.rsplit_once('.').map_or(self.name, |(before, _)| before);
        let name = name.rsplit_once('.').map_or(name, |(_, last)| last);

        name.kebab().replace(['-', '_'], " ").upper_first()
    }

    /// `getFormattedState()`: a text, whatever the value was.
    async fn cell(&self, cx: &Cx, record: &Record) -> laravel::Result<String> {
        let cx = cx.with_record(record.clone());
        let state = match &self.state {
            Some(state) => state.get(&cx).await?,
            None => relations::read(record, self.name).await?,
        };
        let Some(format) = &self.format else {
            return Ok(match &state {
                Value::Array(items) => items.iter().map(State::text).collect::<Vec<_>>().join(", "),
                state => self.plain(record, state),
            });
        };
        let Value::Array(items) = state else {
            return Ok(format.get(&cx.with_state(state)).await?.text());
        };
        let mut texts = Vec::with_capacity(items.len());
        for item in items {
            texts.push(format.get(&cx.with_state(item)).await?.text());
        }

        Ok(texts.join(", "))
    }

    /// A date column that Eloquent casts prints with its time.
    fn plain(&self, record: &Record, state: &Value) -> String {
        let text = state.text();
        let is_date =
            self.state.is_none() && registry::model(record.class()).is_ok_and(|model| model.dates.contains(&self.name));

        match is_date && text.len() == 10 {
            true => format!("{text} 00:00:00"),
            false => text,
        }
    }
}

/// `Filament\Actions\Exports\Exporter`.
#[async_trait]
pub trait Exporter: Send + Sync + 'static {
    /// Its PHP class, which the `exports` table remembers.
    fn class(&self) -> &'static str;

    /// The PHP class of its rows: `App\Models\Product`.
    fn model(&self) -> &'static str;

    /// What the last message calls it: "Your **product** export has completed".
    fn noun(&self) -> &'static str;

    async fn columns(&self) -> laravel::Result<Vec<ExportColumn>>;

    /// More relations that the columns' closures read.
    fn relations(&self) -> Vec<&'static str> {
        Vec::new()
    }
}

impl fmt::Debug for dyn Exporter {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(self.class())
    }
}

/// `$exporter($record)` for each row: the values of these columns, as texts.
pub async fn cells(
    exporter: &dyn Exporter,
    columns: &[ExportColumn],
    mut records: Vec<Record>,
    cx: &Cx,
) -> laravel::Result<Vec<Vec<String>>> {
    let own = columns.iter().filter(|column| column.state.is_none());
    let loaded = own.map(|column| match column.counts {
        Some(relation) => TextColumn::make(column.name).counts(relation),
        None => TextColumn::make(column.name),
    });
    let table = Table::new().columns(loaded).with(exporter.relations());
    table.load_with(&mut records).await?;

    let mut rows = Vec::with_capacity(records.len());
    for record in &records {
        let mut row = Vec::with_capacity(columns.len());
        for column in columns {
            row.push(column.cell(cx, record).await?);
        }
        rows.push(row);
    }

    Ok(rows)
}

/// PHP's `fputcsv($file, $row)`.
pub fn csv_line(row: &[String]) -> String {
    let quoted = |cell: &String| -> String {
        if !cell.contains([',', '"', '\\', '\n', '\r', '\t', ' ']) {
            return cell.clone();
        }
        let mut text = String::from('"');
        let mut escaped = false;
        for character in cell.chars() {
            if character == '\\' {
                escaped = true;
            } else if character == '"' && !escaped {
                text.push('"');
            } else {
                escaped = false;
            }
            text.push(character);
        }
        text.push('"');

        text
    };

    format!("{}\n", row.iter().map(quoted).collect::<Vec<_>>().join(","))
}

// The action's window.

/// The form of `ExportAction`: which columns, and what they're called.
pub(crate) async fn form(exporter: &'static dyn Exporter) -> laravel::Result<Vec<Component>> {
    let columns = exporter.columns().await?;
    let names: Vec<&'static str> = columns.iter().map(|column| column.name).collect();
    let mut fields = Vec::new();
    if columns.len() > 1 {
        fields.push(
            Actions::make([
                toggle_all("selectAll", "Select all", true, names.clone()),
                toggle_all("deselectAll", "Deselect all", false, names),
            ])
            .column_span_full(),
        );
    }
    for column in columns {
        let label = column.heading();
        fields.push(
            Flex::make([
                Checkbox::make("isEnabled")
                    .label(format!("{} enabled", column.name))
                    .hidden_label()
                    .default(true)
                    .live()
                    .prop("grow", false),
                TextInput::make("label")
                    .label(format!("{} label", column.name))
                    .hidden_label()
                    .default(label.clone())
                    .placeholder(label)
                    .disabled_when(|cx: Cx| !cx.get("isEnabled").truthy())
                    .required_when(|cx: Cx| cx.get("isEnabled").truthy()),
            ])
            .prop("verticalAlignment", "center")
            .state_path(column.name),
        );
    }

    Ok(vec![
        Fieldset::make("Columns")
            .columns(1)
            .schema(fields)
            .state_path("columnMap"),
    ])
}

fn toggle_all(name: &'static str, label: &'static str, on: bool, columns: Vec<&'static str>) -> Action {
    let seen = columns.clone();
    let is_on = |cx: &Cx, column: &str| cx.get(&format!("{column}.isEnabled")).truthy();

    Action::make(name)
        .label(label)
        .link()
        .size("sm")
        .visible_when(move |cx: Cx| seen.iter().any(|column| is_on(&cx, column) != on))
        .action(move |cx: Cx| {
            for column in &columns {
                cx.set(&format!("{column}.isEnabled"), on);
            }
            async { Ok(()) }
        })
}

/// What `ExportAction` does with its form: makes the row of `exports` and starts the work.
pub(crate) async fn start(
    exporter: &'static dyn Exporter,
    kind: ActionKind,
    table: Table,
    cx: &Cx,
) -> laravel::Result<()> {
    let chosen = cx.data().at("columnMap");
    let mut columns = exporter.columns().await?;
    columns.retain(|column| chosen.at(&format!("{}.isEnabled", column.name)).truthy());
    if columns.is_empty() {
        Notification::make()
            .title("No columns selected")
            .body("Please select at least one column to export.".to_owned())
            .danger()
            .send(cx);
        return Err(cx.halt());
    }
    let headings: Vec<String> = columns
        .iter()
        .map(|column| chosen.at(&format!("{}.label", column.name)).text())
        .collect();
    let user = context::current().user().ok_or_else(|| laravel::abort(401))?;
    let query = table.filtered_sorted_query(cx).await?;
    let rows = match kind {
        ActionKind::ExportBulk => Rows::Chosen(cx.any_records().to_vec()),
        _ => Rows::All(query, Box::new(table)),
    };
    let total = rows.count().await?;

    let now = clock::now();
    let row = Values::new()
        .set("user_id", user.id)
        .set("exporter", exporter.class())
        .set("total_rows", total)
        .set("file_disk", DISK)
        .set("created_at", now)
        .set("updated_at", now);
    let export = shared::table("exports").insert_get_id(row, "id").await?.unsigned_abs();
    let work = Work {
        exporter,
        export,
        file: format!("export-{export}-{}", plural_name(exporter.model())),
        columns,
        headings,
        total,
    };
    disk()?.delete_directory(&directory(export)).await?;
    shared::table("exports")
        .filter(col("id").eq(export))
        .update(values! { file_name: work.file.clone(), updated_at: now })
        .await?;

    // The work's queries need the tenant and the user of this request.
    let own_context = context::current().copy();
    let work_cx = Cx::new(Value::Null, Value::Null, "");
    task::background(own_context.scope(async move { work.run(rows, &work_cx).await }))?;

    let rows = match total {
        1 => "1 row".to_owned(),
        total => format!("{} rows", php::number_format(total as f64, 0)),
    };
    Notification::make()
        .title("Export started")
        .body(format!(
            "Your export has begun and {rows} will be processed in the background. You will receive a notification with the download link when it is complete."
        ))
        .success()
        .send(cx);

    Ok(())
}

/// `products`, `customer-loyalty-balances`.
fn plural_name(model: &str) -> String {
    let name = model.rsplit('\\').next().unwrap_or(model);

    name.kebab().replace('-', " ").plural().replace(' ', "-")
}

enum Rows {
    /// With the table, which adds its computed values.
    All(Query, Box<Table>),
    Chosen(Vec<Record>),
}

impl Rows {
    async fn count(&self) -> laravel::Result<u64> {
        match self {
            Self::All(query, _) => query.count().await,
            Self::Chosen(records) => Ok(records.len() as u64),
        }
    }

    async fn chunk(&self, page: u64) -> laravel::Result<Vec<Record>> {
        match self {
            Self::All(query, table) => {
                let mut records = query.rows(page * CHUNK, Some(CHUNK)).await?;
                table.compute(registry::model(query.class())?, &mut records).await?;

                Ok(records)
            }
            Self::Chosen(records) => Ok(records
                .iter()
                .skip((page * CHUNK) as usize)
                .take(CHUNK as usize)
                .cloned()
                .collect()),
        }
    }
}

struct Work {
    exporter: &'static dyn Exporter,
    export: u64,
    file: String,
    columns: Vec<ExportColumn>,
    headings: Vec<String>,
    total: u64,
}

impl Work {
    /// The jobs `PrepareCsvExport`, `ExportCsv`, `CreateXlsxFile` and `ExportCompletion`.
    async fn run(self, rows: Rows, cx: &Cx) -> laravel::Result<()> {
        let mut successful = 0;
        let written = self.write(&rows, cx, &mut successful).await;
        if let Err(error) = written {
            laravel::report(error);
        }
        let now = clock::now();
        shared::table("exports")
            .filter(col("id").eq(self.export))
            .update(values! {
                processed_rows: self.total,
                successful_rows: successful,
                completed_at: now,
                updated_at: now,
            })
            .await?;

        self.tell(successful).await
    }

    async fn write(&self, rows: &Rows, cx: &Cx, successful: &mut u64) -> laravel::Result<()> {
        let directory = directory(self.export);
        let disk = disk()?;
        let headers = format!("{BOM}{}", csv_line(&self.headings));
        disk.put(&format!("{directory}/headers.csv"), headers).await?;
        let mut sheet = vec![self.headings.clone()];
        for page in 0..self.total.div_ceil(CHUNK) {
            let left = self.total - page * CHUNK;
            let mut records = rows.chunk(page).await?;
            records.truncate(left as usize);
            let cells = cells(self.exporter, &self.columns, records, cx).await?;
            let text: String = cells.iter().map(|row| csv_line(row)).collect();
            disk.put(&format!("{directory}/{:0>16}.csv", page + 1), text).await?;
            *successful += cells.len() as u64;
            sheet.extend(cells);
        }
        let workbook = task::spawn_blocking(move || workbook(&sheet)).await??;

        Ok(disk.put(&format!("{directory}/{}.xlsx", self.file), workbook).await?)
    }

    async fn tell(&self, successful: u64) -> laravel::Result<()> {
        let Some(user) = context::current().user() else {
            return Ok(());
        };
        let failed = self.total.saturating_sub(successful);
        let rows = |count: u64| {
            let count_text = php::number_format(count as f64, 0);
            let noun = if count == 1 { "row" } else { "rows" };
            format!("{count_text} {noun}")
        };
        let mut body = format!(
            "Your {} export has completed and {} exported.",
            self.exporter.noun(),
            rows(successful)
        );
        if failed > 0 {
            body.push_str(&format!(" {} failed to export.", rows(failed)));
        }
        let message = match failed {
            0 => Message::success("Export completed", &body),
            failed if failed == self.total => Message::danger("Export completed", &body),
            _ => Message::warning("Export completed", &body),
        };
        let message = match failed < self.total || self.total == 0 {
            true => message.links([self.link("csv", "Download .csv"), self.link("xlsx", "Download .xlsx")]),
            false => message,
        };

        message.send_to([&*user]).await
    }

    fn link(&self, format: &'static str, label: &'static str) -> DownloadLink {
        DownloadLink {
            name: format!("download_{format}"),
            label: label.to_owned(),
            url: download_url(self.export, format),
        }
    }
}

/// `URL::signedRoute('filament.exports.download', .., absolute: false)`: PHP answers it too.
fn download_url(export: u64, format: &str) -> String {
    let url = format!("/filament/exports/{export}/download?authGuard=web&format={format}");
    let signature = digest::keyed(&url);

    format!("{url}&signature={signature}")
}

fn directory(export: u64) -> String {
    format!("filament_exports/{export}")
}

fn disk() -> laravel::Result<Disk> {
    Ok(storage::disk(DISK)?)
}

/// The Excel file, whose cells are all texts, as PHP makes it from the CSV files.
fn workbook(rows: &[Vec<String>]) -> laravel::Result<Vec<u8>> {
    let mut workbook = rust_xlsxwriter::Workbook::new();
    let sheet = workbook.add_worksheet();
    for (row, cells) in rows.iter().enumerate() {
        for (column, cell) in cells.iter().enumerate().filter(|(_, cell)| !cell.is_empty()) {
            // Excel refuses more than this in one cell.
            let cell: String = cell.chars().take(32_767).collect();
            sheet
                .write_string(row as u32, column as u16, cell)
                .map_err(|error| exceptions::runtime(error.to_string()))?;
        }
    }

    workbook
        .save_to_buffer()
        .map_err(|error| exceptions::runtime(error.to_string()))
}

/// A finished export's file, for the user who asked for it: its name and its bytes.
pub async fn download(export: u64, format: &str, user_id: u64) -> laravel::Result<Option<(String, Vec<u8>)>> {
    let row: Option<(u64, Option<String>)> = shared::table("exports")
        .filter(col("id").eq(export))
        .select(["user_id", "file_name"])
        .first()
        .await?;
    let Some((owner, Some(file))) = row else {
        return Ok(None);
    };
    if owner != user_id {
        return Err(laravel::abort(403));
    }
    let (disk, directory) = (disk()?, directory(export));
    let name = format!("{file}.{format}");
    let bytes = match format {
        "xlsx" => match disk.exists(&format!("{directory}/{name}")).await? {
            true => disk.get(&format!("{directory}/{name}")).await?.to_vec(),
            false => return Ok(None),
        },
        "csv" => {
            use futures_util::TryStreamExt;

            let mut files: Vec<String> = disk.files(&directory).try_collect().await?;
            files.retain(|file| file.ends_with(".csv") && !file.ends_with("headers.csv"));
            files.sort();
            let headers = format!("{directory}/headers.csv");
            if !disk.exists(&headers).await? {
                return Ok(None);
            }
            let mut bytes = disk.get(&headers).await?.to_vec();
            for file in files {
                bytes.extend_from_slice(&disk.get(&file).await?);
            }
            bytes
        }
        _ => return Ok(None),
    };

    Ok(Some((name, bytes)))
}
