//! A scenario's `screen` step: opens a page of a panel and presses its buttons, as
//! `migration/tools/parity/screen.php` does in PHP.

use laravel::Application;
use serde_json::{Map, Value, json};

use crate::args::Args;
use crate::browser::{Page, Visitor, get};

/// What the page says after each press.
pub async fn press(app: &Application, visitor: Visitor<'_>, args: &Args) -> laravel::Result<Option<Value>> {
    let url = args.text(0, "url");
    let response = get(app, visitor, &url).await;
    match response.status().as_u16() {
        200 => {}
        404 => return Ok(None),
        status => return Ok(Some(json!([{ "refused": status }]))),
    }
    let mut page = Page::open(app, visitor, &url).await;
    if let Some(relation) = args.get(2, "relation").as_str() {
        page = page.into_relation_manager(relation).await;
    }

    let mut answers = Vec::new();
    let mut state = fields_of(&page.state());
    for press in args.get(1, "press").as_array().into_iter().flatten() {
        let now = page.state();
        let mut updates = Map::new();
        for (path, value) in press["set"].as_object().into_iter().flatten() {
            updates.insert(row_path(path, &now, true), value.clone());
        }
        let mut calls = Vec::new();
        if let Some(action) = press["mount"].as_str() {
            let part = |name: &str| {
                if press[name].is_null() {
                    json!({})
                } else {
                    press[name].clone()
                }
            };
            calls.push(json!({
                "method": "mountAction",
                "arguments": [action, part("arguments"), part("context")],
            }));
        }
        if let Some(fields) = press["submit"].as_object() {
            let mounted = now["mountedActions"].as_array().map_or(0, Vec::len);
            let last = mounted.saturating_sub(1);
            for (name, value) in fields {
                let path = format!("mountedActions.{last}.data.{name}");
                updates.insert(row_path(&path, &now, true), value.clone());
            }
            calls.push(json!({ "method": "callMountedAction", "arguments": [] }));
        } else if press["submit"].is_array() {
            calls.push(json!({ "method": "callMountedAction", "arguments": [] }));
        }
        if let Some(method) = press["call"].as_str() {
            let arguments = if press["args"].is_null() {
                json!([])
            } else {
                press["args"].clone()
            };
            calls.push(json!({ "method": method, "arguments": arguments }));
        }
        let response = page.post(Value::Object(updates), Value::Array(calls)).await;
        let status = response.status().as_u16();
        if status != 200 {
            if status == 500 {
                println!("{}", response.text());
            }
            answers.push(json!({ "refused": status }));
            break;
        }
        page.screen = response.json();
        if std::env::var("SHOW").is_ok() {
            println!("{}", page.state());
        }
        let before = std::mem::replace(&mut state, fields_of(&page.state()));
        let mut answer = answer(&page);
        answer["state"] = Value::Object(changes(&before, &state));
        if press["returns"] == true {
            answer["returned"] = page.screen["effects"]["returns"][0].clone();
        }
        answers.push(answer);
    }

    Ok(Some(Value::Array(answers)))
}

fn answer(page: &Page<'_>) -> Value {
    let effects = &page.screen["effects"];
    let page_state = page.state();
    let errors = page.screen["errors"].as_object().into_iter().flatten();
    let errors: Map<String, Value> = errors
        .map(|(field, messages)| {
            let first = messages.get(0).unwrap_or(messages);
            (row_path(field, &page_state, false), first.clone())
        })
        .collect();
    let notifications = effects["notifications"].as_array().into_iter().flatten();
    let notifications: Vec<Value> = notifications
        .map(|one| json!({ "title": text(&one["title"]), "body": text(&one["body"]), "status": one["status"] }))
        .collect();
    let mounted = page_state["mountedActions"].as_array();
    let modals: Vec<&Value> = mounted.into_iter().flatten().map(|action| &action["name"]).collect();

    json!({
        "errors": errors,
        "notifications": notifications,
        "redirect": effects["redirect"].as_str().map(|url| url.replace("http://localhost", "")),
        "download": effects["download"],
        "modals": modals,
    })
}

/// The fields of the page and of its open modals.
fn fields_of(state: &Value) -> Map<String, Value> {
    let mut all = Map::new();
    fields(&state["data"], "data", &mut all);
    for (index, action) in state["mountedActions"].as_array().into_iter().flatten().enumerate() {
        fields(&action["data"], &format!("modal.{index}"), &mut all);
    }

    all
}

/// What a press changed. A field that's gone is null.
fn changes(before: &Map<String, Value>, after: &Map<String, Value>) -> Map<String, Value> {
    let changed = after.iter().filter(|(path, value)| before.get(*path) != Some(value));
    let gone = before.keys().filter(|path| !after.contains_key(*path));

    changed
        .map(|(path, value)| (path.clone(), value.clone()))
        .chain(gone.map(|path| (path.clone(), Value::Null)))
        .collect()
}

/// `data.items.#0.quantity` with the row's own key, or the other way around.
fn row_path(path: &str, state: &Value, to_keys: bool) -> String {
    let mut data = state;
    let mut parts = Vec::new();
    for part in path.split('.') {
        let rows = || {
            data.as_object()
                .into_iter()
                .flatten()
                .map(|(key, _)| key)
                .filter(|key| is_row_key(key))
        };
        let number = part.strip_prefix('#').and_then(|number| number.parse().ok());
        let key = match number {
            Some(number) if to_keys => rows().nth(number).expect("the row is there").clone(),
            _ => part.to_owned(),
        };
        parts.push(match !to_keys && is_row_key(part) {
            true => rows()
                .position(|row| row == part)
                .map_or(key.clone(), |row| format!("#{row}")),
            false => key.clone(),
        });
        data = match data {
            Value::Array(items) => key
                .parse()
                .ok()
                .and_then(|index: usize| items.get(index))
                .unwrap_or(&Value::Null),
            data => &data[key.as_str()],
        };
    }

    parts.join(".")
}

/// The words of a text that may be HTML.
fn text(value: &Value) -> Option<String> {
    let html = value.as_str().filter(|text| !text.is_empty())?;
    let mut words = String::new();
    let mut is_tag = false;
    for letter in html.chars() {
        match letter {
            '<' => is_tag = true,
            '>' if is_tag => is_tag = false,
            _ if is_tag => {}
            letter => words.push(letter),
        }
    }
    let words = words
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&#039;", "'")
        .replace("&nbsp;", " ")
        .replace("&amp;", "&");

    Some(words.split_whitespace().collect::<Vec<_>>().join(" "))
}

/// Every field with its value, by path. Rows with a random key are numbered.
fn fields(data: &Value, path: &str, state: &mut Map<String, Value>) {
    let entries: Vec<(String, &Value)> = match data {
        Value::Object(entries) => entries.iter().map(|(key, value)| (key.clone(), value)).collect(),
        Value::Array(entries) => entries
            .iter()
            .enumerate()
            .map(|(key, value)| (key.to_string(), value))
            .collect(),
        _ => return,
    };
    let mut row = 0;
    for (key, value) in entries {
        if key == "created_at" || key == "updated_at" {
            continue;
        }
        let key = if is_row_key(&key) {
            row += 1;
            format!("#{}", row - 1)
        } else {
            key
        };
        let path = format!("{path}.{key}");
        match value {
            Value::Null => {}
            Value::Object(_) | Value::Array(_) => fields(value, &path, state),
            value => {
                state.insert(path, value.clone());
            }
        }
    }
}

fn is_row_key(key: &str) -> bool {
    let is_uuid = key.len() == 36 && key.bytes().filter(|byte| *byte == b'-').count() == 4;

    is_uuid || key.strip_prefix("record-").is_some_and(|id| id.parse::<u64>().is_ok())
}
