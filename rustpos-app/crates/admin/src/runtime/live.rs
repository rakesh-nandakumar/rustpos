//! A screen during one request, with its schemas by name and its open actions.

use std::collections::BTreeSet;
use std::sync::{LazyLock, Mutex, PoisonError};

use laravel::validation::InvalidInput;
use serde_json::{Value, json};

use crate::action::{Action, ActionKind};
use crate::cx::{Cancel, Cx, Halt};
use crate::export;
use crate::page::PageKind;
use crate::record::Record;
use crate::registry;
use crate::schema::Schema;
use crate::screen::Screen;
use crate::table::Table;
use crate::value::State;

/// `mountedActionSchema0`: the first part of the keys in the outermost modal.
const MODAL: &str = "mountedActionSchema";

pub(crate) struct Live<'a> {
    pub screen: &'a dyn Screen,
    pub cx: Cx,
}

/// An action whose name is in `mountedActions`.
pub(crate) struct Open {
    pub action: Action,
    /// What the action's own closures see: the row, the selection, the component's schema.
    pub cx: Cx,
    /// The modal's form, unless it has none.
    pub form: Option<Schema>,
    pub operation: &'static str,
}

impl Open {
    /// What the closures of the modal's form see.
    pub fn form_cx(&self, cx: &Cx) -> Cx {
        let path = self
            .form
            .as_ref()
            .map(|form| form.state_path.as_str())
            .unwrap_or_default();
        let form = cx
            .with_action(Value::Null, self.cx.arguments().clone())
            .with_operation(self.operation)
            .within(path);

        match self.cx.any_record() {
            Some(record) => form.with_record(record),
            None => form.without_record(),
        }
    }
}

impl Live<'_> {
    pub async fn table(&self) -> laravel::Result<Option<Table>> {
        self.screen.table(&self.cx).await
    }

    /// A schema by its name, those of the open modals included.
    pub async fn schema(&self, name: &str) -> laravel::Result<Option<(Schema, Cx)>> {
        if let Some(index) = name.strip_prefix(MODAL) {
            let index: usize = index.parse().unwrap_or(usize::MAX);
            let open = self.open_actions().await?;

            return Ok(open
                .get(index)
                .and_then(|open| Some((open.form.clone()?, open.form_cx(&self.cx)))));
        }

        self.page_schema(name).await
    }

    /// The table's filters, whose selects search and run `afterStateUpdated` like a form's.
    async fn filters_schema(&self) -> laravel::Result<Option<(Schema, Cx)>> {
        let Some(table) = self.table().await? else {
            return Ok(None);
        };
        let path = match table.deferred(&self.cx).await? {
            true => "tableDeferredFilters",
            false => "tableFilters",
        };

        Ok(table
            .filters_schema(&self.cx, path)
            .await?
            .map(|schema| (schema, self.cx.clone())))
    }

    async fn page_schema(&self, name: &str) -> laravel::Result<Option<(Schema, Cx)>> {
        if name == "tableFiltersForm" {
            return self.filters_schema().await;
        }
        let schemas = self.screen.schemas(&self.cx).await?;

        Ok(schemas
            .into_iter()
            .find(|(known, _)| *known == name)
            .map(|(name, schema)| (schema.named(name), self.cx.clone())))
    }

    /// Every schema whose state is on the screen: the page's, then the modals' from the outside in.
    pub async fn all_schemas(&self) -> laravel::Result<Vec<(Schema, Cx)>> {
        let schemas = self.screen.schemas(&self.cx).await?;
        let mut schemas: Vec<_> = schemas
            .into_iter()
            .map(|(name, schema)| (schema.named(name), self.cx.clone()))
            .collect();
        schemas.extend(self.filters_schema().await?);
        for open in self.open_actions().await? {
            let cx = open.form_cx(&self.cx);
            schemas.extend(open.form.map(|form| (form, cx)));
        }

        Ok(schemas)
    }

    /// `getMountedActions()`: none when one of them can't be found any more.
    pub async fn open_actions(&self) -> laravel::Result<Vec<Open>> {
        let mounted = self.cx.property("mountedActions");
        let mut open: Vec<Open> = Vec::new();
        let mut names: Vec<String> = Vec::new();
        for (index, entry) in mounted.as_array().into_iter().flatten().enumerate() {
            let Some((action, cx)) = self.find(entry, &open).await? else {
                return Ok(Vec::new());
            };
            names.push(action.name.clone());
            let cx = cx.with_action(Value::Null, entry.at("arguments").clone());
            let mut entry = Open {
                action,
                cx,
                form: None,
                operation: interned(&names.join(".")),
            };
            entry.form = self.modal_form(&entry, index).await?;
            open.push(entry);
        }

        Ok(open)
    }

    /// `resolveActions()`: a component's action, the table's, or the screen's own.
    async fn find(&self, entry: &Value, open: &[Open]) -> laravel::Result<Option<(Action, Cx)>> {
        let name = entry.at("name").text();
        let context = entry.at("context");
        if name.is_empty() {
            return Ok(None);
        }
        if let Some(key) = context.at("schemaComponent").filled_text() {
            return self.find_in_schema(&key, &name, open).await;
        }
        if !open.is_empty() {
            return Ok(None);
        }
        if context.at("table").truthy() {
            return self.find_in_table(context, &name).await;
        }
        let actions = self.screen.actions(&self.cx).await?;

        Ok(named(&actions, &name, None).map(|action| (action, self.cx.clone())))
    }

    async fn find_in_schema(&self, key: &str, name: &str, open: &[Open]) -> laravel::Result<Option<(Action, Cx)>> {
        let schema_name = key.split('.').next().unwrap_or_default();
        let schema = match schema_name.strip_prefix(MODAL) {
            Some(index) => open
                .get(index.parse().unwrap_or(usize::MAX))
                .and_then(|open| Some((open.form.clone()?, open.form_cx(&self.cx)))),
            None => self.page_schema(schema_name).await?,
        };

        match schema {
            Some((schema, cx)) => schema.action(&cx, key, name).await,
            None => Ok(None),
        }
    }

    async fn find_in_table(&self, context: &Value, name: &str) -> laravel::Result<Option<(Action, Cx)>> {
        let Some(table) = self.table().await? else {
            return Ok(None);
        };
        if context.at("bulk").truthy()
            && let Some(action) = named(&table.toolbar_actions, name, Some(true))
        {
            let records = table.selected_records(&self.cx).await?;

            return Ok(Some((action, self.cx.with_records(records))));
        }
        let key = context.at("recordKey");
        if key.blank() {
            let actions = [
                &table.header_actions,
                &table.toolbar_actions,
                &table.empty_state_actions,
            ];

            return Ok(actions
                .iter()
                .find_map(|actions| named(actions, name, Some(false)))
                .map(|action| (action, self.cx.clone())));
        }
        let Some(record) = table.record(&self.cx, key).await? else {
            return Ok(None);
        };

        Ok(named(&table.record_actions, name, Some(false)).map(|action| (action, self.cx.with_record(record))))
    }

    /// `getMountedActionSchema()`: the action's own form, or the resource's for the built-in ones.
    async fn modal_form(&self, open: &Open, index: usize) -> laravel::Result<Option<Schema>> {
        let path = format!("mountedActions.{index}.data");
        let cx = open.form_cx(&self.cx).within(&path);
        let schema = match &open.action.form {
            Some(form) => Some(Schema::components(form.get(&cx).await?)),
            None => match open.action.exporter {
                Some(exporter) => Some(Schema::components(export::form(exporter).await?)),
                None => default_form(open.action.kind, &cx).await?,
            },
        };
        let Some(mut schema) = schema.filter(|schema| !schema.components.is_empty()) else {
            return Ok(None);
        };
        if open.action.kind == ActionKind::View {
            schema.props.set("disabled", crate::props::dynamic(true));
        }
        let record = open.record();
        // A select's new option is a row of its relationship.
        schema.model = match open.action.props.fixed("model") {
            Some(class) => registry::model(&class.text())?.class,
            None => record.as_ref().map_or(self.cx.host().model, Record::class),
        };
        schema.record = record;
        schema.operation = open.operation;

        Ok(Some(schema.state_path(path).named(format!("{MODAL}{index}"))))
    }

    /// `callSchemaComponent`.
    pub async fn call_component(&self, arguments: &[Value]) -> laravel::Result<Value> {
        let [key, method, rest] = [0, 1, 2].map(|index| arguments.get(index).cloned().unwrap_or_default());
        let key = key.text();
        let name = key.split('.').next().unwrap_or_default();
        let Some((schema, cx)) = self.schema(name).await? else {
            return Ok(Value::Null);
        };

        schema
            .call(&cx, &key, &method.text(), rest.as_array().map_or(&[], Vec::as_slice))
            .await
    }
}

impl Open {
    /// The record that the modal's form belongs to: none for a new row.
    pub fn record(&self) -> Option<Record> {
        self.cx.any_record().filter(|_| self.action.kind != ActionKind::Create)
    }
}

/// `getDefaultActionSchemaResolver()`: the form of the resource or the relation manager.
async fn default_form(kind: ActionKind, cx: &Cx) -> laravel::Result<Option<Schema>> {
    let host = cx.host();
    if !matches!(kind, ActionKind::Create | ActionKind::Edit | ActionKind::View) {
        return Ok(None);
    }
    let page = host.page.filter(|page| page.kind() != PageKind::Page);
    let form = match (host.relation, page, host.resource) {
        (Some(relation), ..) => Some(relation.form(cx).await?),
        (None, Some(page), Some(resource)) => {
            let infolist = match page.infolist(cx).await? {
                Some(infolist) => Some(infolist),
                None => resource.infolist(cx).await?,
            };
            match (infolist.filter(|_| kind == ActionKind::View), page.form(cx).await?) {
                (Some(infolist), _) => Some(infolist),
                (None, Some(form)) => Some(form),
                (None, None) => Some(resource.form(cx).await?),
            }
        }
        _ => None,
    };

    Ok(form.map(Schema::with_two_columns))
}

/// An action by its name, inside groups too. With `bulk`, only one that is, or isn't, for the
/// selected rows.
fn named(actions: &[Action], name: &str, bulk: Option<bool>) -> Option<Action> {
    actions.iter().find_map(|action| match action.kind.is_group() {
        true => named(&action.actions, name, bulk),
        false => (action.name == name && bulk.is_none_or(|bulk| action.kind.is_bulk() == bulk)).then(|| action.clone()),
    })
}

/// The names of nested actions as an operation, `create.addItem`, kept for as long as the process
/// runs. Only actions that exist get here, so there are few.
fn interned(name: &str) -> &'static str {
    static NAMES: LazyLock<Mutex<BTreeSet<&'static str>>> = LazyLock::new(Mutex::default);
    let mut names = NAMES.lock().unwrap_or_else(PoisonError::into_inner);
    if let Some(known) = names.get(name) {
        return known;
    }
    let name: &'static str = Box::leak(name.to_owned().into_boxed_str());
    names.insert(name);

    name
}

/// What ended an action early.
pub(crate) enum Stop {
    Halt,
    Cancel,
    Invalid(laravel::Error),
    Failed(laravel::Error),
}

impl From<laravel::Error> for Stop {
    fn from(error: laravel::Error) -> Self {
        if error.downcast_ref::<Halt>().is_some() {
            Self::Halt
        } else if error.downcast_ref::<Cancel>().is_some() {
            Self::Cancel
        } else if error.downcast_ref::<InvalidInput>().is_some() {
            Self::Invalid(error)
        } else {
            Self::Failed(error)
        }
    }
}

/// A new entry of `mountedActions`.
pub(crate) fn entry(name: &str, arguments: &Value, context: &Value) -> Value {
    let object = |value: &Value| if value.is_object() { value.clone() } else { json!({}) };

    json!({ "name": name, "arguments": object(arguments), "context": object(context), "data": {} })
}
