//! Opening, submitting and closing actions: `InteractsWithActions`.

use data::support::exceptions;
use serde_json::{Map, Value};

use crate::action::{Action, ActionKind};
use crate::cx::{Cx, Status};
use crate::export;
use crate::notification::Notification;
use crate::page::PageKind;
use crate::record::Record;
use crate::registry::{self, RelationKind};
use crate::schema::Schema;
use crate::value::State;

use super::live::{Live, Open, Stop, entry};
use super::url;

impl Live<'_> {
    /// `mountAction($name, $arguments, $context)`.
    pub async fn mount_action(&self, name: &str, arguments: &Value, context: &Value) -> laravel::Result<()> {
        let mut mounted = self.mounted();
        mounted.push(entry(name, arguments, context));
        let depth = mounted.len();
        self.cx.set_property("mountedActions", mounted);

        let Some(open) = self.open_actions().await?.pop() else {
            self.close(depth - 1);
            return Ok(());
        };
        if open.action.is_disabled(&open.cx).await? {
            self.close(depth - 1);
            return Ok(());
        }
        match self.fill(&open).await.map_err(Stop::from) {
            Ok(()) => {}
            Err(Stop::Halt | Stop::Cancel) => {
                self.close(depth - 1);
                return Ok(());
            }
            Err(Stop::Invalid(error)) => {
                self.close(depth - 1);
                return Err(error);
            }
            Err(Stop::Failed(error)) => return Err(error),
        }
        if !open.opens_modal().await? {
            return self.call_mounted_action(&Value::Null).await;
        }
        self.cx.clear_errors(None);

        Ok(())
    }

    /// `callMountedAction($arguments)`: submits the innermost one.
    pub async fn call_mounted_action(&self, arguments: &Value) -> laravel::Result<()> {
        let mounted = self.names();
        let Some(mut open) = self.open_actions().await?.pop() else {
            return Ok(());
        };
        open.cx = open.cx.with_action(Value::Null, merged(open.cx.arguments(), arguments));
        if open.action.is_disabled(&open.cx).await? {
            return Ok(());
        }

        match self.run(&open).await.map_err(Stop::from) {
            Ok(()) | Err(Stop::Cancel) => {}
            Err(Stop::Halt) => return Ok(()),
            Err(Stop::Invalid(error)) => {
                if !open.opens_modal().await? {
                    self.unmount_action(None);
                }
                return Err(error);
            }
            Err(Stop::Failed(error)) => return Err(error),
        }
        // An action that opened another one in its place leaves that one open.
        if self.cx.effects().redirect.is_some() || mounted == self.names() {
            self.unmount_action(None);
        }

        Ok(())
    }

    /// `unmountAction($cancelParentActions)`: closes the innermost modal, or all of them.
    pub fn unmount_action(&self, all: Option<bool>) {
        let depth = self.mounted().len();
        self.close(if all == Some(true) { 0 } else { depth.saturating_sub(1) });
        if depth > 1 && all != Some(true) {
            self.cx.clear_errors(None);
        }
    }

    fn mounted(&self) -> Vec<Value> {
        self.cx
            .property("mountedActions")
            .as_array()
            .cloned()
            .unwrap_or_default()
    }

    /// The open actions without their data, to see whether one was replaced.
    fn names(&self) -> Vec<(Value, Value)> {
        let names = |entry: Value| (entry.at("name").clone(), entry.at("context").clone());

        self.mounted().into_iter().map(names).collect()
    }

    fn close(&self, depth: usize) {
        let mut mounted = self.mounted();
        mounted.truncate(depth);
        self.cx.set_property("mountedActions", mounted);
    }

    /// `$action->mount()`: fills the form, then lets the action change it.
    async fn fill(&self, open: &Open) -> laravel::Result<()> {
        let cx = open.form_cx(&self.cx);
        if let Some(form) = &open.form {
            form.fill(&cx, open.data(&open.cx).await?).await?;
        }
        if let Some(mount) = &open.action.hooks.mount {
            mount(cx).await?;
        }

        Ok(())
    }

    /// Validates, runs the action with its hooks, and tells the user.
    async fn run(&self, open: &Open) -> laravel::Result<()> {
        let action = &open.action;
        let form_cx = open.form_cx(&self.cx);
        let mut data = Value::Object(Map::new());
        if let Some(form) = &open.form {
            validate(form, &form_cx).await?;
            data = form.dehydrate(&form_cx).await?;
        }
        if let Some(mutate) = &action.hooks.mutate_data {
            data = mutate(open.cx.with_action(data, open.cx.arguments().clone())).await?;
        }
        let cx = open.cx.with_action(data, open.cx.arguments().clone());
        self.cx.take_status();
        for before in &action.hooks.before {
            before(cx.clone()).await?;
        }
        if let Some(form) = open.form.as_ref().filter(|form| form.record.is_some()) {
            form.save_relationships(&form_cx).await?;
        }

        let finished = self.perform(open, &cx).await;
        if action.kind.is_bulk() && self.deselects(action, &cx).await? {
            self.cx.set_property("selectedTableRecords", Vec::<Value>::new());
        }
        let cx = finished?;
        for after in &action.hooks.after {
            after(cx.clone()).await?;
        }
        if open.creates_another(&cx) {
            self.notify(action, &cx, Status::Success).await?;
            self.start_another(open, &form_cx).await?;
            return Err(cx.halt());
        }

        let status = self.cx.take_status();
        self.notify(action, &cx, status).await?;
        match status {
            Status::Success => self.redirect(action, &cx).await,
            Status::Failure => Ok(()),
        }
    }

    async fn deselects(&self, action: &Action, cx: &Cx) -> laravel::Result<bool> {
        let default = !matches!(action.kind, ActionKind::Bulk | ActionKind::ExportBulk);

        action
            .props
            .flag_or("deselectRecordsAfterCompletion", default, cx)
            .await
    }

    /// What the action does. The handle that it returns has the record as it's now.
    async fn perform(&self, open: &Open, cx: &Cx) -> laravel::Result<Cx> {
        let hooks = &open.action.hooks;
        if let Some(action) = &hooks.action {
            action(cx.clone()).await?;
            return Ok(cx.clone());
        }
        let record = match (&hooks.using, open.action.kind) {
            (Some(using), kind) if !kind.is_bulk() => {
                let record = using(cx.clone()).await?;
                if record.is_none() && matches!(kind, ActionKind::Delete | ActionKind::ForceDelete) {
                    cx.failure();
                }
                record
            }
            (_, ActionKind::Create) => Some(create(cx).await?),
            (_, ActionKind::Edit) => Some(update(cx).await?),
            (_, ActionKind::Replicate) => return data::support::exceptions::not_ported("ReplicateAction"),
            (_, ActionKind::Delete | ActionKind::ForceDelete | ActionKind::Restore) => {
                if let Some(record) = cx.any_record() {
                    change(open.action.kind, record).await?;
                }
                None
            }
            (_, ActionKind::DeleteBulk | ActionKind::ForceDeleteBulk | ActionKind::RestoreBulk) => {
                change_all(open.action.kind, cx).await;
                None
            }
            (_, ActionKind::Export | ActionKind::ExportBulk) => {
                let exporter = open
                    .action
                    .exporter
                    .ok_or_else(|| exceptions::logic("an export needs an exporter"))?;
                let table = self
                    .table()
                    .await?
                    .ok_or_else(|| exceptions::logic("an export needs a table"))?;
                export::start(exporter, open.action.kind, table, cx).await?;
                None
            }
            _ => None,
        };
        let Some(record) = record else { return Ok(cx.clone()) };
        if let Some(form) = open.form.clone().filter(|_| open.action.kind == ActionKind::Create) {
            let form = Schema {
                record: Some(record.clone()),
                ..form
            };
            form.save_relationships(&open.form_cx(&self.cx).with_record(record.clone()))
                .await?;
        }
        if open.edits_the_page() {
            self.cx.set_record(record.clone());
        }

        Ok(cx.with_record(record))
    }

    /// Empties the form for the next row: "Create & create another".
    async fn start_another(&self, open: &Open, form_cx: &Cx) -> laravel::Result<()> {
        match &open.form {
            Some(form) => form.fill(form_cx, open.data(&open.cx).await?).await,
            None => Ok(()),
        }
    }

    async fn notify(&self, action: &Action, cx: &Cx, status: Status) -> laravel::Result<()> {
        let notification = match status {
            Status::Success => {
                let title = match action.props.has("successNotificationTitle") {
                    true => action.props.text("successNotificationTitle", cx).await?,
                    false => action.kind.defaults().success.map(str::to_owned),
                };
                title.map(|title| Notification::make().success().title(title))
            }
            Status::Failure => match action.props.text("failureNotificationTitle", cx).await? {
                Some(title) => Some(Notification::make().danger().title(title).persistent()),
                None => failure_of(action.kind, cx),
            },
        };
        if let Some(notification) = notification {
            notification.send(cx);
        }

        Ok(())
    }

    /// `dispatchSuccessRedirect()`: a page whose record was deleted goes back to the list.
    async fn redirect(&self, action: &Action, cx: &Cx) -> laravel::Result<()> {
        let url = match (action.props.text("successRedirectUrl", cx).await?, action.kind) {
            (Some(url), _) => Some(url),
            (None, ActionKind::Delete | ActionKind::ForceDelete) => index_of_page(cx).await?,
            _ => None,
        };
        if let Some(url) = url {
            let stays = url::is_in_app(&url);
            cx.redirect(url, stays);
        }

        Ok(())
    }
}

impl Open {
    /// `shouldOpenModal()`.
    pub async fn opens_modal(&self) -> laravel::Result<bool> {
        let (props, defaults) = (&self.action.props, self.action.kind.defaults());

        Ok(self.form.is_some()
            || defaults.heading.is_some()
            || defaults.confirms
            || props.flag("requiresConfirmation", &self.cx).await?
            || props.text("modalHeading", &self.cx).await?.is_some()
            || props.text("modalDescription", &self.cx).await?.is_some()
            || props.text("modalContent", &self.cx).await?.is_some())
    }

    /// What the form starts with; nothing means the components' defaults.
    async fn data(&self, cx: &Cx) -> laravel::Result<Option<Value>> {
        if let Some(fill) = &self.action.hooks.fill_form {
            return fill(cx.clone()).await.map(Some);
        }

        Ok(match self.action.kind {
            ActionKind::Edit | ActionKind::View | ActionKind::Replicate => {
                cx.any_record().map(|record| record.attributes())
            }
            _ => None,
        })
    }

    fn creates_another(&self, cx: &Cx) -> bool {
        self.action.kind == ActionKind::Create && cx.arguments().at("another").truthy()
    }

    /// Whether the record is the page's own, not a row of its table.
    fn edits_the_page(&self) -> bool {
        let host = self.cx.host();

        host.relation.is_none()
            && self.action.kind == ActionKind::Edit
            && matches!(host.kind(), Some(PageKind::EditRecord | PageKind::ViewRecord))
    }
}

/// `$schema->validate()`: a form that's valid has no errors left.
pub(crate) async fn validate(schema: &Schema, cx: &Cx) -> laravel::Result<()> {
    schema.validate(cx).await?;
    cx.clear_errors(None);

    Ok(())
}

fn merged(arguments: &Value, more: &Value) -> Value {
    let mut arguments = arguments.as_object().cloned().unwrap_or_default();
    arguments.extend(more.as_object().cloned().unwrap_or_default());

    arguments.into()
}

async fn index_of_page(cx: &Cx) -> laravel::Result<Option<String>> {
    let host = cx.host();
    let on_record = matches!(host.kind(), Some(PageKind::EditRecord | PageKind::ViewRecord));
    match host.resource.filter(|_| on_record && host.relation.is_none()) {
        Some(resource) => resource.url("index", None).await.map(Some),
        None => Ok(None),
    }
}

// What the built-in actions do.

/// `$record = new $model($data)`, saved through the relationship on a relation manager.
async fn create(cx: &Cx) -> laravel::Result<Record> {
    let (host, data) = (cx.host(), cx.data().clone());
    let model = registry::model(host.model)?;
    if let (Some(relation), Some(owner)) = (host.relation, cx.screen_record()) {
        let relation = registry::model(owner.class())?.relation(relation.relationship())?;
        let RelationKind::HasMany { foreign_key, local_key } = relation.kind else {
            return data::support::exceptions::not_ported("CreateAction on this kind of relationship");
        };
        let mut own = Map::new();
        own.insert(foreign_key.to_owned(), owner.get(local_key));

        // `$relationship->save()`: the relation's own key goes in whether it's fillable or not.
        return model.create_with(data, own.into()).await;
    }

    (model.create)(data).await
}

async fn update(cx: &Cx) -> laravel::Result<Record> {
    let record = cx.any_record().ok_or_else(|| laravel::abort(404))?;

    (registry::model(record.class())?.update)(record, cx.data().clone()).await
}

async fn change(kind: ActionKind, record: Record) -> laravel::Result<()> {
    let model = registry::model(record.class())?;
    match kind {
        ActionKind::Restore | ActionKind::RestoreBulk => (model.restore)(record).await,
        ActionKind::ForceDelete | ActionKind::ForceDeleteBulk => (model.force_delete)(record).await,
        _ => (model.delete)(record).await,
    }
}

/// Changes the rows one by one. The others go on when one fails; only the first error is logged.
async fn change_all(kind: ActionKind, cx: &Cx) {
    let mut failures = 0;
    for record in cx.any_records() {
        if let Err(error) = change(kind, record.clone()).await {
            if failures == 0 {
                laravel::report(error);
            }
            failures += 1;
        }
    }
    if failures > 0 {
        cx.keep("bulkFailures", failures);
        cx.failure();
    }
}

/// "Deleted 2 of 3", or "Failed to delete".
fn failure_of(kind: ActionKind, cx: &Cx) -> Option<Notification> {
    let (done, verb) = match kind {
        ActionKind::DeleteBulk | ActionKind::ForceDeleteBulk => ("Deleted", "delete"),
        ActionKind::RestoreBulk => ("Restored", "restore"),
        _ => return None,
    };
    let (total, failures) = (cx.any_records().len() as i64, cx.kept("bulkFailures").int());
    let format = |number: i64| data::support::php::number_format(number as f64, 0);
    let body = format!("<p>{} could not be {}.</p>", format(failures), done.to_lowercase());
    let notification = match total - failures {
        0 => Notification::make().danger().title(format!("Failed to {verb}")),
        successes => {
            let title = format!("{done} {} of {}", format(successes), format(total));
            Notification::make().warning().title(title)
        }
    };

    Some(notification.body(body).persistent())
}
