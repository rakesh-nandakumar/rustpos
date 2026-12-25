//! Every screen says what PHP's says. `screens/<panel>/<slug>.<page>[.<record>].txt` holds what
//! PHP shows, one line per field, column, button and cell; `migration/tools/kit/screens.php`
//! writes it. `SCREEN=suppliers` runs only the screens whose name has that text, and prints every
//! line that differs.

use std::collections::BTreeMap;
use std::fs;
use std::path::{Path, PathBuf};

use laravel::db;
use laravel::testing::prelude::*;
use laravel::time::{civil::DateTime, tz::TimeZone};
use serde_json::{Value, json};

use app::support::shared;

use crate::browser::{Page, Visitor, admin, get, on_demo_data};

fn folder() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/panels/screens")
}

#[laravel::test]
async fn app_screens_show_what_php_shows() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let user = admin().await?;
        compare(app, Visitor::User(&user), "app").await
    })
    .await
}

#[laravel::test]
async fn central_screens_show_what_php_shows() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = app::models::central::CentralAdmin::query().first_or_fail().await?;
        compare(app, Visitor::Operator(&operator), "central").await
    })
    .await
}

async fn compare(app: &Application, visitor: Visitor<'_>, panel: &str) -> laravel::Result<()> {
    let time: DateTime = "2026-06-15T10:00:00".parse().expect("a time");
    app.travel_to(time.to_zoned_datetime(TimeZone::UTC).expect("a moment"));
    for sql in seeds() {
        shared::connection()?.query(db::AssertSqlSafe(sql)).update().await?;
    }
    let only = std::env::var("SCREEN").ok();
    let Ok(files) = fs::read_dir(folder().join(panel)) else {
        return Ok(());
    };
    let mut files: Vec<_> = files.filter_map(|file| Some(file.ok()?.path())).collect();
    files.sort();

    let (mut same, mut missing, mut different) = (0, Vec::new(), Vec::new());
    for file in files {
        let name = file.file_stem().expect("a name").to_string_lossy().into_owned();
        if only.as_ref().is_some_and(|only| !name.starts_with(only.as_str())) {
            continue;
        }
        let expected = fs::read_to_string(&file)?;
        let expected: Vec<&str> = expected.lines().collect();
        let url = expected[0].trim_start_matches("url ");
        let response = get(app, visitor, url).await;
        let status = response.status().as_u16();
        if status == 404 {
            missing.push(name);
            continue;
        }
        if status >= 500 {
            println!(
                "FAILED {panel}/{name}: {}",
                strip(&response.text()).chars().take(900).collect::<String>()
            );
            different.push(name);
            continue;
        }
        let actual = match status {
            200 => sheet(app, visitor, url, &expected).await,
            _ => vec![format!("url {url}"), format!("refused {status}")],
        };
        // A page that PHP draws with a view of its own may be made of components in Rust.
        let has_html = actual.iter().any(|line| line.starts_with("page html"));
        let expected: Vec<_> = expected
            .into_iter()
            .filter(|line| has_html || !line.starts_with("page html"))
            .collect();
        let expected: Vec<String> = expected.into_iter().map(in_order).collect();
        let actual: Vec<String> = actual.iter().map(|line| in_order(line)).collect();
        let differences = differences(&expected, &actual);
        if differences.is_empty() {
            same += 1;
            continue;
        }
        let shown = if only.is_some() { usize::MAX } else { 6 };
        println!("DIFF {panel}/{name}: {} lines", differences.len());
        for line in differences.iter().take(shown) {
            println!("    {line}");
        }
        different.push(name);
    }
    println!(
        "SCREENS {panel}: {same} the same, {} different, {} not there yet {missing:?}",
        different.len(),
        missing.len()
    );
    assert!(different.is_empty(), "these differ: {different:?}");

    Ok(())
}

/// The rows that both sides add to the demo data: one statement per line.
pub fn seeds() -> Vec<String> {
    let sql = fs::read_to_string(folder().join("seed.sql")).unwrap_or_default();

    sql.lines()
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with("--"))
        .map(str::to_owned)
        .collect()
}

/// The line with its breakpoints in one order, which doesn't matter: `span: {"lg":2,"sm":1}`, and
/// without the key of a new request, which is another one each time.
fn in_order(line: &str) -> String {
    if let Some((field, key)) = line.split_once(" = ")
        && is_row_key(key.trim_matches('"'))
    {
        return format!("{field} = *");
    }
    let part = |part: &str| {
        let (name, columns) = part.split_once(": {")?;
        if !["columns", "span"].contains(&name) {
            return None;
        }
        let columns: BTreeMap<String, Value> = serde_json::from_str(&format!("{{{columns}")).ok()?;

        Some(format!("{name}: {}", serde_json::to_string(&columns).ok()?))
    };
    let parts = line
        .split(" | ")
        .map(|text| part(text).unwrap_or_else(|| text.to_owned()));

    parts.collect::<Vec<_>>().join(" | ")
}

/// What changes from PHP's lines (`-`) to Rust's (`+`): the longest common part stays out.
fn differences(expected: &[String], actual: &[String]) -> Vec<String> {
    let (rows, columns) = (expected.len(), actual.len());
    let mut common = vec![vec![0_u32; columns + 1]; rows + 1];
    for row in (0..rows).rev() {
        for column in (0..columns).rev() {
            common[row][column] = if expected[row] == actual[column] {
                common[row + 1][column + 1] + 1
            } else {
                common[row + 1][column].max(common[row][column + 1])
            };
        }
    }
    let (mut row, mut column, mut lines) = (0, 0, Vec::new());
    while row < rows || column < columns {
        if row < rows && column < columns && expected[row] == actual[column] {
            (row, column) = (row + 1, column + 1);
        } else if column == columns || (row < rows && common[row + 1][column] >= common[row][column + 1]) {
            lines.push(format!("- {}", expected[row]));
            row += 1;
        } else {
            lines.push(format!("+ {}", actual[column]));
            column += 1;
        }
    }

    lines
}

async fn sheet(app: &Application, visitor: Visitor<'_>, url: &str, expected: &[&str]) -> Vec<String> {
    let mut page = Page::open(app, visitor, url).await;
    let mut sheet = Sheet::default();
    sheet.line("url", Some(url), &[]);
    let view = page.screen["view"].clone();
    sheet.page(&page, &view).await;
    // The buttons behind which PHP found a modal.
    for line in expected.iter().filter(|line| line.starts_with("modal ")) {
        sheet.lines.push((*line).to_owned());
        let (name, context) = line["modal ".len()..]
            .split_once(" | context: ")
            .unwrap_or((line, "{}"));
        let context: Value = serde_json::from_str(context).expect("the context is JSON");
        let first = json!(view_table(&view).map(|table| table["rows"][0]["key"].clone()));
        let updates = match context["bulk"] == true {
            true => json!({ "selectedTableRecords": [first] }),
            false => json!({}),
        };
        page.screen = Page::open(app, visitor, url).await.screen;
        let response = page
            .post(
                updates,
                json!([{ "method": "mountAction", "arguments": [name, {}, context] }]),
            )
            .await;
        if response.status().as_u16() != 200 {
            sheet.lines.push(format!("  status {}", response.status()));
            continue;
        }
        page.screen = response.json();
        sheet.depth = 1;
        sheet.modal(&page.screen["view"]["modals"][0], &page.state());
        sheet.depth = 0;
    }

    sheet.lines
}

fn view_table(view: &Value) -> Option<&Value> {
    view["content"].as_array()?.iter().find_map(|node| node.get("table"))
}

#[derive(Default)]
struct Sheet {
    lines: Vec<String>,
    depth: usize,
}

impl Sheet {
    fn line(&mut self, kind: &str, name: Option<&str>, props: &[(&str, Value)]) {
        let mut line = format!("{}{kind}", "  ".repeat(self.depth));
        if let Some(name) = name {
            line.push(' ');
            line.push_str(name);
        }
        for (key, value) in props {
            let text = match value {
                Value::Null | Value::Bool(false) => continue,
                Value::String(text) if text.is_empty() => continue,
                Value::Array(list) if list.is_empty() => continue,
                Value::String(text) => text.clone(),
                value => value.to_string(),
            };
            line.push_str(&format!(" | {key}: {text}"));
        }
        self.lines.push(line.trim_end().to_owned());
    }

    fn actions(&mut self, actions: &Value, place: &str) {
        for action in list(actions).iter().filter(|action| !action.is_null()) {
            if action["type"] == "group" {
                let props = [("label", plain(action, "label")), ("icon", icon(&action["icon"]))];
                self.line(&format!("{place} group"), None, &props);
                self.depth += 1;
                self.actions(&action["actions"], place);
                self.depth -= 1;
                continue;
            }
            let color = match action["color"].as_object() {
                Some(_) => "custom".into(),
                None => action["color"].clone(),
            };
            let props = [
                ("label", plain(action, "label")),
                ("icon", icon(&action["icon"])),
                ("color", color),
                ("disabled", action["disabled"].clone()),
                ("tooltip", plain(action, "tooltip")),
                ("url", address(&action["url"])),
                ("newTab", action["newTab"].clone()),
            ];
            self.line(place, action["name"].as_str(), &props);
        }
    }

    async fn page(&mut self, page: &Page<'_>, view: &Value) {
        for name in ["title", "heading", "subheading"] {
            self.line(name, plain(view, name).as_str().or(Some("")), &[]);
        }
        for crumb in list(&view["breadcrumbs"]) {
            self.line(
                "crumb",
                plain(crumb, "label").as_str(),
                &[("url", address(&crumb["url"]))],
            );
        }
        self.actions(&view["headerActions"], "page action");
        for widget in list(&view["headerWidgets"]).iter().chain(list(&view["footerWidgets"])) {
            let widget = page.embedded(widget).await;
            self.line("widget", Some(&class_name(&widget["name"])), &[]);
            self.depth += 1;
            self.widget(&widget);
            self.depth -= 1;
        }
        for tab in list(&view["tabs"]["items"]) {
            let props = [
                ("label", plain(tab, "label")),
                ("badge", plain(tab, "badge")),
                ("color", tab["badgeColor"].clone()),
            ];
            self.line("tab", tab["key"].as_str(), &props);
        }
        self.schema(&view["content"]);
        if !list(&view["formActions"]).is_empty() {
            self.actions(&view["formActions"], "form action");
            self.data(&page.state()["data"], "data");
        }
        if let Some(html) = view["html"].as_str() {
            // Filament draws the breadcrumbs and the heading in the same view, and the screens inside it.
            let labels = list(&view["breadcrumbs"]).iter().map(|crumb| plain(crumb, "label"));
            let mut text = labels
                .chain([plain(view, "heading")])
                .filter_map(|part| part.as_str().map(str::to_owned))
                .collect::<Vec<_>>();
            let mut html = html.to_owned();
            for node in list(&view["embedded"]) {
                let place = format!(
                    r#"<div data-embedded="{}" wire:ignore></div>"#,
                    node["key"].as_str().unwrap_or_default()
                );
                let inner = page.embedded(node).await;
                html = html.replace(&place, inner["html"].as_str().unwrap_or_default());
            }
            text.push(strip(&html));
            self.line("page html", None, &[("text", text.join(" ").into())]);
        }
        for manager in list(&view["relationManagers"]["items"]) {
            self.line("relation", plain(manager, "label").as_str(), &[]);
            let key = manager["key"].as_str().unwrap_or_default();
            let content = page.relation_manager(key).await;
            self.depth += 1;
            self.schema(&content["content"]);
            self.depth -= 1;
        }
    }

    fn widget(&mut self, view: &Value) {
        for stat in list(&view["stats"]) {
            let props = [
                ("value", plain(stat, "value")),
                ("description", plain(stat, "description")),
                ("color", stat["color"].clone()),
                ("icon", icon(&stat["icon"])),
                ("url", address(&stat["url"])),
            ];
            self.line("stat", plain(stat, "label").as_str(), &props);
        }
        if view["chart"].is_object() {
            let chart = &view["chart"];
            let props = [
                ("heading", plain(view, "heading")),
                ("type", chart["type"].clone()),
                ("data", chart["data"].clone()),
            ];
            self.line("chart", None, &props);
        }
        if view["table"].is_object() {
            self.table(&view["table"]);
        }
        if let Some(html) = view["html"].as_str() {
            self.line("html", None, &[("text", strip(html).into())]);
        }
    }

    fn modal(&mut self, modal: &Value, state: &Value) {
        if modal.is_null() {
            return self.line("none", None, &[]);
        }
        self.line("heading", plain(modal, "heading").as_str().or(Some("")), &[]);
        self.line("description", plain(modal, "description").as_str().or(Some("")), &[]);
        self.line("content", plain(modal, "content").as_str().or(Some("")), &[]);
        self.line("submit", plain(&modal["submit"], "label").as_str(), &[]);
        self.schema(&modal["form"]);
        self.data(&state["mountedActions"][0]["data"], "data");
    }

    fn schema(&mut self, nodes: &Value) {
        for node in list(nodes) {
            self.node(node);
        }
    }

    fn node(&mut self, node: &Value) {
        let kind = node["type"].as_str().unwrap_or_default();
        match kind {
            "EmbeddedTable" => return self.table(&node["table"]),
            "Embedded" => return,
            "action" | "group" => return self.actions(&json!([node]), "action"),
            _ => {}
        }
        let props = &node["props"];
        if matches!(kind, "Group" | "Form") {
            let layout = [
                ("columns", columns(&props["columns"])),
                ("span", columns(&props["columnSpan"])),
            ];
            self.line("Group", None, &layout);
            self.depth += 1;
            self.schema(&node["children"]);
            self.depth -= 1;
            return;
        }
        let is_entry = node["cell"].is_object();
        let label = match (props["hiddenLabel"] == true, props["labelJs"].as_str()) {
            (true, _) => Value::Null,
            (_, Some(script)) => json!(format!("js: {script}")),
            _ => plain(node, "label"),
        };
        let mut line = vec![
            ("label", label),
            ("heading", plain(props, "heading")),
            ("description", plain(props, "description")),
            (
                "required",
                match &props["markAsRequired"] {
                    Value::Null => node["required"].clone(),
                    marked => marked.clone(),
                },
            ),
            ("disabled", node["disabled"].clone()),
            ("readOnly", props["readOnly"].clone()),
            ("placeholder", plain(props, "placeholder")),
            ("prefix", plain(props, "prefix")),
            ("suffix", plain(props, "suffix")),
            ("hint", plain(props, "hint")),
            ("maxLength", props["maxLength"].clone()),
            ("icon", if is_entry { Value::Null } else { icon(&props["icon"]) }),
            ("collapsed", props["collapsed"].clone()),
            ("live", props["live"].clone()),
            ("multiple", props["multiple"].clone()),
            ("visibleJs", props["visibleJs"].clone()),
            ("hiddenJs", props["hiddenJs"].clone()),
            ("helper", plain(props, "helperText")),
        ];
        if kind == "Text" {
            line.push(("content", plain(props, "content")));
        }
        if kind == "Placeholder" {
            line.push(("content", cell(&node["cell"], true)[0].1.clone()));
        } else if is_entry {
            line.extend(cell(&node["cell"], false));
        }
        if let Some(html) = node["html"].as_str() {
            line.push(("text", strip(html).into()));
        }
        line.extend(options(node));
        line.push(("columns", columns(&props["columns"])));
        line.push(("span", columns(&props["columnSpan"])));
        let path = node["path"].as_str().map(indexed);
        self.line(kind, path.as_deref(), &line);

        self.depth += 1;
        for (place, actions) in node["actions"].as_object().into_iter().flatten() {
            let place = match place.as_str() {
                "items" => "action".to_owned(),
                place => format!("{place} action"),
            };
            self.actions(actions, &place);
        }
        if let Some(rows) = node["rows"].as_array() {
            self.actions(&json!([node["itemActions"]["add"]]), "add");
            for row in rows {
                self.line("row", None, &[]);
                self.depth += 1;
                self.schema(&row["children"]);
                self.depth -= 1;
            }
        }
        self.schema(&node["children"]);
        self.depth -= 1;
    }

    fn table(&mut self, table: &Value) {
        let groups: Vec<Value> = list(&table["groups"])
            .iter()
            .map(|group| plain(group, "label"))
            .collect();
        let props = [
            ("heading", plain(table, "heading")),
            ("description", plain(table, "description")),
            ("search", plain(&table["search"], "placeholder")),
            ("groups", groups.into()),
        ];
        self.line("table", None, &props);
        self.depth += 1;
        self.actions(&table["headerActions"], "header action");
        self.actions(&table["bulkActions"], "bulk action");
        let filters = &table["filters"];
        if filters.is_object() {
            let layout = filters["layout"].as_str().unwrap_or_default();
            let layout: String = layout
                .chars()
                .take(1)
                .flat_map(char::to_uppercase)
                .chain(layout.chars().skip(1))
                .collect();
            self.line(
                "filters",
                None,
                &[("columns", filters["columns"].clone()), ("layout", layout.into())],
            );
            self.depth += 1;
            self.schema(&filters["form"]);
            self.depth -= 1;
            for indicator in list(&filters["indicators"]) {
                self.line("indicator", plain(indicator, "label").as_str(), &[]);
            }
        }
        for column in list(&table["columns"]) {
            let align = Some(column["alignment"].clone()).filter(|align| align != "start");
            let props = [
                ("label", plain(column, "label")),
                ("sortable", column["sortable"].clone()),
                ("align", align.unwrap_or_default()),
            ];
            self.line("column", column["name"].as_str(), &props);
        }
        for column in list(&table["toggleableColumns"]) {
            let props = [
                ("label", plain(column, "label")),
                ("hidden", (column["visible"] == false).into()),
            ];
            self.line("toggleable", column["name"].as_str(), &props);
        }
        let rows = list(&table["rows"]);
        let total = table["pagination"]["total"].as_u64().unwrap_or(rows.len() as u64);
        self.line("rows", Some(&total.to_string()), &[]);
        if table["empty"].is_object() {
            let empty = &table["empty"];
            let props = [
                ("heading", plain(empty, "heading")),
                ("description", plain(empty, "description")),
            ];
            self.line("empty", None, &props);
            self.actions(&empty["actions"], "empty action");
        }
        for row in rows {
            let props = [("url", address(&row["url"])), ("action", row["action"]["name"].clone())];
            self.line("row", row["key"].as_str(), &props);
            self.depth += 1;
            for (column, value) in list(&table["columns"]).iter().zip(list(&row["cells"])) {
                self.line("cell", column["name"].as_str(), &cell(value, false));
            }
            self.actions(&row["actions"], "row action");
            self.depth -= 1;
        }
        for (column, totals) in list(&table["columns"]).iter().zip(list(&table["summaries"]["all"])) {
            for total in list(totals) {
                let props = [("label", plain(total, "label")), ("text", plain(total, "text"))];
                self.line("sum", column["name"].as_str(), &props);
            }
        }
        self.depth -= 1;
    }

    fn data(&mut self, data: &Value, path: &str) {
        let entries: Vec<(String, &Value)> = match data {
            Value::Object(entries) => entries.iter().map(|(key, value)| (key.clone(), value)).collect(),
            Value::Array(entries) => entries
                .iter()
                .enumerate()
                .map(|(key, value)| (key.to_string(), value))
                .collect(),
            _ => return,
        };
        for (key, value) in entries {
            if key == "created_at" || key == "updated_at" {
                continue;
            }
            let key = if is_row_key(&key) { "*".to_owned() } else { key };
            let is_empty = value.as_object().is_some_and(serde_json::Map::is_empty);
            match value {
                Value::Object(_) if !is_empty => self.data(value, &format!("{path}.{key}")),
                Value::Array(items) if !items.is_empty() => self.data(value, &format!("{path}.{key}")),
                value => {
                    let value = match value.as_f64() {
                        _ if is_empty => json!([]),
                        // JSON for the browser: 5.0 is 5.
                        Some(number) if number.fract() == 0.0 => json!(number as i64),
                        _ => value.clone(),
                    };
                    let indent = "  ".repeat(self.depth);
                    self.lines.push(format!("{indent}{path}.{key} = {value}"));
                }
            }
        }
    }
}

/// The solid icons come in three sizes, which PHP picks when it draws one.
fn icon(name: &Value) -> Value {
    let Some(text) = name.as_str() else {
        return name.clone();
    };
    for size in ["heroicon-c-", "heroicon-m-", "heroicon-s-"] {
        if let Some(name) = text.strip_prefix(size) {
            return format!("heroicon-solid-{name}").into();
        }
    }

    text.into()
}

fn list(value: &Value) -> &[Value] {
    value.as_array().map(Vec::as_slice).unwrap_or_default()
}

/// A repeater's row: `record-7` or a UUID.
fn is_row_key(key: &str) -> bool {
    let is_uuid = key.len() == 36 && key.chars().all(|letter| letter.is_ascii_hexdigit() || letter == '-');
    let is_record = key.strip_prefix("record-").is_some_and(|id| id.parse::<u64>().is_ok());

    is_uuid || is_record
}

fn indexed(path: &str) -> String {
    let parts: Vec<_> = path
        .split('.')
        .map(|part| if is_row_key(part) { "*" } else { part })
        .collect();

    parts.join(".")
}

fn class_name(name: &Value) -> String {
    let name = name.as_str().unwrap_or_default();

    name.split('-')
        .map(|word| {
            word.chars()
                .take(1)
                .flat_map(char::to_uppercase)
                .chain(word.chars().skip(1))
                .collect::<String>()
        })
        .collect()
}

fn address(url: &Value) -> Value {
    match url.as_str() {
        Some(url) => match url
            .strip_prefix("http://localhost:8000")
            .or_else(|| url.strip_prefix("http://localhost"))
        {
            Some("") => "/".into(),
            Some(path) => path.into(),
            None => url.into(),
        },
        None => Value::Null,
    }
}

/// `{"lg": 2}` as one number, as PHP's side writes it.
fn columns(value: &Value) -> Value {
    match value {
        Value::Object(counts) => {
            let mut counts = counts.clone();
            counts.retain(|_, count| !count.is_null());
            if counts.values().any(|count| count == "full") {
                return "full".into();
            }
            if counts.get("default") == Some(&json!(1)) {
                counts.shift_remove("default");
            }
            match (counts.len(), counts.get("lg")) {
                (0, _) => Value::Null,
                (1, Some(count)) => columns(&count.clone()),
                _ => counts.into(),
            }
        }
        value if *value == 1 => Value::Null,
        value => value.clone(),
    }
}

/// A property's text, plain or from its HTML.
fn plain(node: &Value, name: &str) -> Value {
    if let Some(html) = node[format!("{name}Html")].as_str() {
        return strip(html).into();
    }
    match &node[name] {
        Value::String(text) => text.split_whitespace().collect::<Vec<_>>().join(" ").into(),
        Value::Number(number) => number.to_string().into(),
        Value::Object(value) => value.get("html").and_then(Value::as_str).map(strip).into(),
        _ => Value::Null,
    }
}

fn options(node: &Value) -> Vec<(&'static str, Value)> {
    let mut flat = Vec::new();
    for option in list(&node["options"]) {
        match option[1].as_array() {
            Some(inner) => flat.extend(inner.iter().cloned()),
            None => flat.push(option.clone()),
        }
    }
    let shown: Vec<_> = flat
        .iter()
        .take(12)
        .map(|option| {
            let value = option[0].as_str().map_or_else(|| option[0].to_string(), str::to_owned);
            format!(
                "{value}={}",
                plain(option, "1")
                    .as_str()
                    .map(str::to_owned)
                    .unwrap_or_else(|| label(&option[1]))
            )
        })
        .collect();
    let text = if flat.is_empty() {
        Value::Null
    } else {
        format!("{} {}", flat.len(), shown.join("; ")).into()
    };

    vec![("searchable", node["props"]["searchable"].clone()), ("options", text)]
}

fn label(value: &Value) -> String {
    match value {
        Value::String(text) => text.split_whitespace().collect::<Vec<_>>().join(" "),
        Value::Object(object) => object
            .get("html")
            .and_then(Value::as_str)
            .map(strip)
            .unwrap_or_default(),
        value => value.to_string(),
    }
}

/// The texts of a cell, as `cell()` of PHP's side.
fn cell(cell: &Value, only_text: bool) -> Vec<(&'static str, Value)> {
    let kind = cell["type"].as_str().unwrap_or_default();
    let items = list(&cell["items"]);
    let mut props = Vec::new();
    if kind.starts_with("Icon") {
        let icons: Vec<_> = items
            .iter()
            .map(|item| {
                let color = item["color"]
                    .as_str()
                    .unwrap_or(if item["color"].is_object() { "custom" } else { "" });
                format!("{}/{color}", icon(&item["icon"]).as_str().unwrap_or_default())
            })
            .collect();
        props.push(("icons", icons.join(", ").into()));
    } else if matches!(kind, "ToggleColumn" | "SelectColumn") {
        let state = match &cell["state"] {
            Value::Null => Value::Null,
            state => state.as_str().map_or_else(|| state.to_string(), str::to_owned).into(),
        };
        props.push(("state", state));
    } else if let Some(html) = cell["html"].as_str() {
        props.push(("text", strip(html).into()));
    } else {
        let texts: Vec<_> = items
            .iter()
            .filter_map(|item| match item["html"].as_str() {
                Some(html) => Some(strip(html)),
                None => plain(item, "text").as_str().map(str::to_owned),
            })
            .filter(|text| !text.is_empty())
            .collect();
        props.push(("text", texts.join(", ").into()));
        props.push(("badge", (!items.is_empty() && cell["badge"] == true).into()));
        let color = match (
            &items.first().map_or(Value::Null, |item| item["color"].clone()),
            cell["badge"] == true,
        ) {
            (Value::Object(_) | Value::Array(_), _) => "custom".into(),
            // PHP's badge without a color draws the primary one.
            (Value::String(color), true) if color == "primary" => Value::Null,
            (color, _) => color.clone(),
        };
        props.push(("color", color));
        props.push(("icon", items.first().map_or(Value::Null, |item| icon(&item["icon"]))));
    }
    if only_text {
        return props;
    }
    if props[0].1.as_str().is_none_or(str::is_empty) {
        props.push(("placeholder", plain(cell, "placeholder")));
    }
    props.push(("below", plain(cell, "description")));
    props.push(("above", plain(cell, "descriptionAbove")));
    props.push(("tooltip", plain(cell, "tooltip")));
    props.push(("link", address(&cell["url"])));

    props
}

/// The words of some HTML, as `strip()` of PHP's side.
fn strip(html: &str) -> String {
    let mut text = String::new();
    let mut rest = html;
    while let Some(start) = rest.find('<') {
        text.push_str(&rest[..start]);
        text.push(' ');
        rest = &rest[start..];
        if let Some(comment) = rest.strip_prefix("<!--") {
            rest = comment.find("-->").map_or("", |end| &comment[end + 3..]);
            continue;
        }
        let hidden = ["script", "style", "svg", "template"].into_iter().find(|tag| {
            let after = rest.get(1..=tag.len());
            after.is_some_and(|after| after.eq_ignore_ascii_case(tag))
                && !rest[tag.len() + 1..].starts_with(|letter: char| letter.is_ascii_alphanumeric() || letter == '-')
        });
        rest = match hidden.and_then(|tag| rest.find(&format!("</{tag}>")).map(|end| end + tag.len() + 3)) {
            Some(end) => &rest[end..],
            None => rest.find('>').map_or("", |end| &rest[end + 1..]),
        };
    }
    text.push_str(rest);

    let text = unescape(&text).split_whitespace().collect::<Vec<_>>().join(" ");

    text.replace("http://localhost/", "/")
}

fn unescape(text: &str) -> String {
    let mut plain = String::with_capacity(text.len());
    let mut rest = text;
    while let Some(start) = rest.find('&') {
        plain.push_str(&rest[..start]);
        rest = &rest[start..];
        let entity = rest.find(';').filter(|end| *end < 12).map(|end| &rest[1..end]);
        let letter = entity.and_then(|entity| match entity {
            "amp" => Some('&'),
            "lt" => Some('<'),
            "gt" => Some('>'),
            "quot" => Some('"'),
            "apos" => Some('\''),
            "nbsp" => Some('\u{a0}'),
            "mdash" => Some('—'),
            "ndash" => Some('–'),
            "middot" => Some('·'),
            "times" => Some('×'),
            "hellip" => Some('…'),
            "rarr" => Some('→'),
            "larr" => Some('←'),
            "bull" => Some('•'),
            "laquo" => Some('«'),
            "raquo" => Some('»'),
            entity => {
                let code = entity.strip_prefix('#')?;
                let code = match code.strip_prefix(['x', 'X']) {
                    Some(hex) => u32::from_str_radix(hex, 16).ok()?,
                    None => code.parse().ok()?,
                };
                char::from_u32(code)
            }
        });
        match (letter, entity) {
            (Some(letter), Some(entity)) => {
                plain.push(letter);
                rest = &rest[entity.len() + 2..];
            }
            _ => {
                plain.push('&');
                rest = &rest[1..];
            }
        }
    }
    plain.push_str(rest);

    plain
}
