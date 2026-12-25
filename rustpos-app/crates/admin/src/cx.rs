//! What a closure of a screen can see and do: Filament's `$get`, `$set`, `$record`, `$state`,
//! `$livewire`, `$operation`, `$arguments` and `$data`, in one handle.

use std::collections::{BTreeMap, HashSet};
use std::sync::{Arc, Mutex, MutexGuard};

use laravel::validation::InvalidInput;
use serde::Serialize;
use serde_json::{Value, json};

use crate::notification::Notification;
use crate::record::{Record, Related};
use crate::runtime::Host;
use crate::schema::casts::Casts;
use crate::schema::relations::Rows;
use crate::value::{self, State};

/// Stops an action or a save without an error message: Filament's `Halt` and `$action->halt()`.
#[derive(Clone, Copy, Debug, thiserror::Error)]
#[error("halted")]
pub struct Halt;

/// How an action ended, when it says so itself.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Status {
    Success,
    Failure,
}

/// Closes the open action without running the rest of it: `$action->cancel()`.
#[derive(Clone, Copy, Debug, thiserror::Error)]
#[error("cancelled")]
pub struct Cancel;

/// What the browser does after a request, besides showing the new state.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Effects {
    pub notifications: Vec<Notification>,
    pub redirect: Option<String>,
    /// Whether the redirect may stay inside the single-page app.
    pub navigate: bool,
    pub download: Option<String>,
    /// Browser events: `$this->dispatch('name', ...)`.
    pub dispatches: Vec<Value>,
    /// Scripts to run: `$this->js(..)`.
    pub scripts: Vec<String>,
    pub returns: Vec<Value>,
}

/// One request's state of a screen.
pub struct Shared {
    state: Mutex<Value>,
    old: Value,
    effects: Mutex<Effects>,
    errors: Mutex<BTreeMap<String, Vec<String>>>,
    record: Mutex<Option<Record>>,
    /// The route's parameters and the query string.
    params: Value,
    operation: &'static str,
    /// What the screen remembers until the request ends: its PHP class's protected properties.
    kept: Mutex<BTreeMap<&'static str, Value>>,
    /// How the fields that this request came across keep their state.
    casts: Mutex<Casts>,
    /// The rows that repeaters got as their defaults, by state path.
    default_rows: Mutex<BTreeMap<String, Value>>,
    /// The `after_state_updated` calls that ran: each runs once per value.
    ran: Mutex<HashSet<String>>,
    /// The rows that repeaters with a relationship found, by state path and owner.
    rows: Mutex<BTreeMap<String, Arc<Rows>>>,
    status: Mutex<Option<Status>>,
    /// What the page method that runs now returns, and whether it changes nothing on the screen.
    answer: Mutex<Option<Value>>,
}

/// See the module's documentation. Cloning it is cheap.
#[derive(Clone)]
pub struct Cx {
    shared: Arc<Shared>,
    /// The state path of the schema that holds the component.
    container: Arc<str>,
    /// The component's own state path.
    path: Arc<str>,
    /// The record in place of the screen's, or `Some(None)` where there's none: a repeater's new row.
    record: Option<Option<Record>>,
    /// A bulk action's rows, or in a cell the rows of its page.
    records: Arc<Vec<Record>>,
    row_number: Option<u64>,
    state: Option<Value>,
    data: Arc<Value>,
    arguments: Arc<Value>,
    operation: &'static str,
    /// The page or relation manager that everything belongs to.
    host: Arc<Host>,
}

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(std::sync::PoisonError::into_inner)
}

fn join(container: &str, path: &str) -> String {
    match (container, path) {
        ("", path) => path.to_owned(),
        (container, "") => container.to_owned(),
        (container, path) => format!("{container}.{path}"),
    }
}

impl Cx {
    pub fn new(state: Value, params: Value, operation: &'static str) -> Self {
        Self {
            shared: Arc::new(Shared {
                old: state.clone(),
                state: Mutex::new(state),
                effects: Mutex::default(),
                errors: Mutex::default(),
                record: Mutex::default(),
                params,
                operation,
                kept: Mutex::default(),
                casts: Mutex::default(),
                default_rows: Mutex::default(),
                ran: Mutex::default(),
                rows: Mutex::default(),
                status: Mutex::default(),
                answer: Mutex::default(),
            }),
            container: "".into(),
            path: "".into(),
            record: None,
            records: Arc::default(),
            row_number: None,
            state: None,
            data: Arc::new(Value::Null),
            arguments: Arc::new(Value::Null),
            operation,
            host: Arc::default(),
        }
    }

    // State.

    /// `$get('type')`, relative to the component's schema. `../` goes up one level, a leading `/`
    /// starts from the screen's own properties. A field's value reads as the field casts it: a
    /// numeric input's is a number, a select's key is an integer when it looks like one.
    pub fn get(&self, path: &str) -> Value {
        self.cast_property(&self.absolute(path))
    }

    /// `$set('type', $value)`.
    pub fn set(&self, path: &str, value: impl Into<Value>) {
        let path = self.absolute(path);
        let value = lock(&self.shared.casts).set(&path, value.into());
        self.set_property(&path, value);
    }

    /// A field's state as its closures see it: `$component->getState()`.
    pub(crate) fn cast_property(&self, path: &str) -> Value {
        lock(&self.shared.casts).get(path, self.property(path))
    }

    /// `$livewire->$name`, or a path inside it, as the browser sent it.
    pub fn property(&self, path: &str) -> Value {
        lock(&self.shared.state).at(path).clone()
    }

    pub fn set_property(&self, path: &str, value: impl Into<Value>) {
        value::set(&mut lock(&self.shared.state), path, value.into());
    }

    pub fn has_property(&self, path: &str) -> bool {
        value::has(&lock(&self.shared.state), path)
    }

    pub fn forget_property(&self, path: &str) {
        value::forget(&mut lock(&self.shared.state), path);
    }

    /// The value before this request's changes: `$old`.
    pub fn old(&self) -> Value {
        match self.shared.old.at(&self.path) {
            old if old.blank() => Value::Null,
            old => lock(&self.shared.casts).get(&self.path, old.clone()),
        }
    }

    /// `$state`: the component's or column's own value.
    pub fn state(&self) -> Value {
        match &self.state {
            Some(state) => state.clone(),
            None => self.cast_property(&self.path),
        }
    }

    /// The component's absolute state path.
    pub fn path(&self) -> &str {
        &self.path
    }

    pub fn container(&self) -> &str {
        &self.container
    }

    /// Filament's `resolveRelativeStatePath()`.
    pub fn absolute(&self, path: &str) -> String {
        if let Some(path) = path.strip_prefix('/') {
            return path.to_owned();
        }
        let (mut container, mut path) = (&*self.container, path);
        while let Some(rest) = path.strip_prefix("../") {
            container = container.rsplit_once('.').map_or("", |(parent, _)| parent);
            path = rest;
        }

        join(container, path.trim_start_matches("./"))
    }

    // The record and the operation.

    /// `$record` as its model.
    ///
    /// # Panics
    ///
    /// When there's no record, or it's another model: PHP's `TypeError`.
    pub fn record<M: Send + Sync + 'static>(&self) -> Arc<M> {
        self.find_record()
            .unwrap_or_else(|| panic!("the record isn't a {}", std::any::type_name::<M>()))
    }

    /// `?Model $record`.
    pub fn find_record<M: Send + Sync + 'static>(&self) -> Option<Arc<M>> {
        self.any_record()?.model()
    }

    pub fn any_record(&self) -> Option<Record> {
        self.record.clone().unwrap_or_else(|| lock(&self.shared.record).clone())
    }

    /// `$records` of a bulk action, as their models. In a cell, the rows of the page: what one query
    /// for all of them finds can be kept with [`Self::keep`].
    pub fn records<M: Send + Sync + 'static>(&self) -> Vec<Arc<M>> {
        self.records.iter().filter_map(Record::model).collect()
    }

    pub fn any_records(&self) -> &[Record] {
        &self.records
    }

    /// `rowIndex()` of a cell: its row's place in the whole list, from 1.
    pub fn row_number(&self) -> Option<u64> {
        self.row_number
    }

    /// `$record->customer`, when the table or schema loaded it: see `Table::with`.
    pub fn related<M: Send + Sync + 'static>(&self, name: &str) -> Option<Arc<M>> {
        match self.any_record()?.related(name)? {
            Related::One(record) => record.as_ref()?.model(),
            _ => None,
        }
    }

    /// `$record->items`, when the table or schema loaded them.
    pub fn related_many<M: Send + Sync + 'static>(&self, name: &str) -> Vec<Arc<M>> {
        match self.any_record().as_ref().and_then(|record| record.related(name)) {
            Some(Related::Many(records)) => records.iter().filter_map(Record::model).collect(),
            _ => Vec::new(),
        }
    }

    /// The screen's own record, whichever row this handle is about: a relation manager's owner.
    /// `$this->getOwnerRecord()` of a relation manager, in a row's closures too.
    pub fn owner<M: Send + Sync + 'static>(&self) -> Arc<M> {
        let owner = self.screen_record().and_then(|record| record.model());

        owner.unwrap_or_else(|| panic!("the owner isn't a {}", std::any::type_name::<M>()))
    }

    /// `$this->getPageClass()`: the kind of page that this is on.
    pub fn page_kind(&self) -> Option<crate::page::PageKind> {
        self.host.kind()
    }

    pub(crate) fn screen_record(&self) -> Option<Record> {
        lock(&self.shared.record).clone()
    }

    /// Back to a page without a record: "Create & create another".
    pub(crate) fn forget_record(&self) {
        *lock(&self.shared.record) = None;
    }

    pub(crate) fn params(&self) -> &Value {
        &self.shared.params
    }

    /// The screen's own record, from now on.
    pub fn set_record(&self, record: Record) {
        *lock(&self.shared.record) = Some(record);
    }

    /// `create`, `edit` or `view`, or the name of the open action.
    pub fn operation(&self) -> &'static str {
        self.operation
    }

    pub fn screen_operation(&self) -> &'static str {
        self.shared.operation
    }

    /// The action's form data: `$data`.
    pub fn data(&self) -> &Value {
        &self.data
    }

    /// `$arguments` of an action.
    pub fn arguments(&self) -> &Value {
        &self.arguments
    }

    /// A route parameter or query value: `request()->query('customer')`.
    pub fn param(&self, name: &str) -> &Value {
        self.shared.params.at(name)
    }

    /// Remembers a value until the request ends, without sending it to the browser: a protected
    /// property of a PHP page, such as `$this->originalValues`.
    pub fn keep(&self, name: &'static str, value: impl Into<Value>) {
        lock(&self.shared.kept).insert(name, value.into());
    }

    pub fn kept(&self, name: &str) -> Value {
        lock(&self.shared.kept).get(name).cloned().unwrap_or_default()
    }

    // Effects.

    pub fn effects(&self) -> MutexGuard<'_, Effects> {
        lock(&self.shared.effects)
    }

    /// `$this->redirect($url)`. It stays in the app when `navigate` is on.
    pub fn redirect(&self, url: impl Into<String>, navigate: bool) {
        let mut effects = self.effects();
        effects.redirect = Some(url.into());
        effects.navigate = navigate;
    }

    pub fn download(&self, url: impl Into<String>) {
        self.effects().download = Some(url.into());
    }

    /// `$this->dispatch($event, ..$params)`.
    pub fn dispatch(&self, event: &str, params: Value) {
        self.effects()
            .dispatches
            .push(json!({ "name": event, "params": params }));
    }

    /// `$this->js($script)`.
    pub fn js(&self, script: impl Into<String>) {
        self.effects().scripts.push(script.into());
    }

    /// `throw new Halt` and `$action->halt()`: use it as `return Err(cx.halt())`.
    pub fn halt(&self) -> laravel::Error {
        Halt.into()
    }

    /// `$action->cancel()`: use it as `return Err(cx.cancel())`.
    pub fn cancel(&self) -> laravel::Error {
        Cancel.into()
    }

    /// `$action->failure()`: the action ran, but didn't do its work.
    pub fn failure(&self) {
        *lock(&self.shared.status) = Some(Status::Failure);
    }

    /// How the last action ended. An action that doesn't say so did its work.
    pub(crate) fn take_status(&self) -> Status {
        lock(&self.shared.status).take().unwrap_or(Status::Success)
    }

    // Errors.

    /// `$this->addError($path, $message)`.
    pub fn add_error(&self, path: impl Into<String>, message: impl Into<String>) {
        lock(&self.shared.errors)
            .entry(path.into())
            .or_default()
            .push(message.into());
    }

    /// Keeps the messages of an exception that a service threw.
    pub fn add_errors(&self, invalid: &InvalidInput) {
        for (path, messages) in invalid.errors() {
            for message in messages {
                self.add_error(path.clone(), message.clone());
            }
        }
    }

    /// What a `#[Renderless]` page method returns: the browser gets it, and the screen isn't drawn
    /// again.
    pub fn answer(&self, value: impl Into<Value>) {
        *lock(&self.shared.answer) = Some(value.into());
    }

    pub(crate) fn take_answer(&self) -> Option<Value> {
        lock(&self.shared.answer).take()
    }

    pub fn errors(&self) -> BTreeMap<String, Vec<String>> {
        lock(&self.shared.errors).clone()
    }

    /// `$this->resetErrorBag($path)`.
    pub fn clear_errors(&self, path: Option<&str>) {
        let mut errors = lock(&self.shared.errors);
        match path {
            Some(path) => errors.retain(|name, _| name != path && !name.starts_with(&format!("{path}."))),
            None => errors.clear(),
        }
    }

    // Deriving a handle for a component, a row or an action.

    #[must_use]
    pub(crate) fn within(&self, container: &str) -> Self {
        Self {
            container: container.into(),
            path: container.into(),
            state: None,
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn component(&self, name: Option<&str>) -> Self {
        Self {
            path: join(&self.container, name.unwrap_or_default()).into(),
            state: None,
            ..self.clone()
        }
    }

    #[must_use]
    pub fn with_state(&self, state: Value) -> Self {
        Self {
            state: Some(state),
            ..self.clone()
        }
    }

    #[must_use]
    pub fn with_record(&self, record: Record) -> Self {
        Self {
            record: Some(Some(record)),
            ..self.clone()
        }
    }

    /// Without a record: a row that isn't in the database yet.
    #[must_use]
    pub(crate) fn without_record(&self) -> Self {
        Self {
            record: Some(None),
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn with_records(&self, records: Vec<Record>) -> Self {
        Self {
            records: Arc::new(records),
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn with_row_number(&self, number: u64) -> Self {
        Self {
            row_number: Some(number),
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn with_action(&self, data: Value, arguments: Value) -> Self {
        Self {
            data: Arc::new(data),
            arguments: Arc::new(arguments),
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn with_operation(&self, operation: &'static str) -> Self {
        Self {
            operation,
            ..self.clone()
        }
    }

    #[must_use]
    pub(crate) fn hosted(self, host: Host) -> Self {
        Self {
            host: Arc::new(host),
            ..self
        }
    }

    pub(crate) fn host(&self) -> &Host {
        &self.host
    }

    pub(crate) fn snapshot(&self) -> Value {
        lock(&self.shared.state).clone()
    }

    // What the forms remember during a request.

    pub(crate) fn casts(&self) -> MutexGuard<'_, Casts> {
        lock(&self.shared.casts)
    }

    pub(crate) fn default_rows(&self) -> MutexGuard<'_, BTreeMap<String, Value>> {
        lock(&self.shared.default_rows)
    }

    pub(crate) fn rows(&self) -> MutexGuard<'_, BTreeMap<String, Arc<Rows>>> {
        lock(&self.shared.rows)
    }

    /// Whether `call` is new in this request, which it isn't the next time.
    pub(crate) fn runs_first(&self, call: String) -> bool {
        lock(&self.shared.ran).insert(call)
    }
}
