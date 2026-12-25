//! `App\Filament\Resources\AuditLogResource` and its pages. The trail is only read here, and what
//! full administrators do isn't in it: an owner sees the staff's actions, not a wall of their own.

use admin::export::csv_line;
use admin::prelude::*;
use laravel::db;

use crate::models::{AuditLog, Role, User};
use crate::panels::app::concerns::{
    standard_export_actions, standard_export_bulk_actions, standard_record_url, standard_table_defaults, table_info_box,
};
use crate::panels::app::exports::AuditLogExporter;
use crate::panels::app::support::filters::whole_days;
use crate::services::audit_log;
use crate::support::{clock, shared};

pub struct AuditLogResource;

#[async_trait]
impl Resource for AuditLogResource {
    fn config(&self) -> Config {
        Config {
            model: AuditLog::PHP_CLASS,
            slug: "audit-logs",
            label: "audit log",
            plural_label: "audit logs",
            module: "audit_logs",
            record_title: None,
            navigation: Some(Navigation {
                label: "Audit Logs",
                icon: "heroicon-o-clipboard-document-check",
                group: Some("Administration"),
                sort: 20,
                ..Navigation::default()
            }),
            exporter: Some(&AuditLogExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListAuditLogs),
            route("view", "/{record}", &ViewAuditLog),
        ]
    }

    async fn can_create(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn query(&self) -> laravel::Result<Query> {
        let query = AuditLog::scoped().await?;

        Ok(query
            .filter(AuditLog::actor_id.is_not_in(full_admin_ids().await?))
            .into())
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components(Vec::<Component>::new()))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&AuditLogResource, &cx).await })
            .empty_state_heading("No audit events recorded")
            .empty_state_description("Actions taken across the system will appear here.")
            .description(table_info_box("A read-only record of the actions taken across the system — who did what, when, and from where. Entries are written automatically and cannot be edited or deleted. Search and filter by action, person, date range, subject or description, export the filtered view, and click a row for full detail. Activity performed by full admins is not shown here.")?)
            .columns([
                TextColumn::make("created_at").label("When").date_time().sortable(),
                TextColumn::make("actor.name").label("Actor").placeholder("System").searchable(),
                TextColumn::make("actor.email").label("Email").placeholder("—").toggleable(),
                TextColumn::make("action").badge().searchable().sortable(),
                TextColumn::make("description").label("Description").state(sentence).wrap(),
                TextColumn::make("ip").label("IP").placeholder("—").toggleable(),
                TextColumn::make("subject_type").label("Subject").placeholder("—").toggled_hidden_by_default(),
            ])
            .default_sort_desc("created_at")
            .default_pagination_page_option(50)
            .filters([
                SelectFilter::make("action")
                    .multiple()
                    .options(|_: Cx| async { distinct(AuditLog::scoped().await?, "action").await }),
                SelectFilter::make("actor_id").label("Actor").options(staff),
                Filter::make("created_at")
                    .schema([DatePicker::make("from"), DatePicker::make("to")])
                    .query(|cx: Cx, query: Builder<AuditLog>| async move { whole_days(&cx, query, "created_at") }),
                Filter::make("email")
                    .schema([TextInput::make("value").label("Email")])
                    .query(|cx: Cx, query: Builder<AuditLog>| containing(cx, query, "actor.email")),
                Filter::make("description")
                    .schema([TextInput::make("value").label("Description")])
                    .query(|cx: Cx, query: Builder<AuditLog>| containing(cx, query, "description")),
                Filter::make("ip")
                    .schema([TextInput::make("value").label("IP")])
                    .query(|cx: Cx, query: Builder<AuditLog>| containing(cx, query, "ip")),
                SelectFilter::make("subject_type").label("Subject").options(|_: Cx| async {
                    let logs = AuditLog::scoped().await?;
                    distinct(logs.filter(AuditLog::subject_type.is_not_null()), "subject_type").await
                }),
            ])
            .header_actions(standard_export_actions(&AuditLogResource))
            .toolbar_actions(standard_export_bulk_actions(&AuditLogResource))
            .record_actions([Action::make("view")
                .url(|cx: Cx| async move { AuditLogResource.url("view", cx.any_record().as_ref()).await })
                .visible_when(|cx: Cx| async move {
                    match cx.any_record() {
                        Some(record) => AuditLogResource.can_view(&record).await,
                        None => Ok(false),
                    }
                })]))
    }
}

/// Users with an active full-administrator role.
async fn full_admin_ids() -> laravel::Result<Vec<u64>> {
    let roles = Role::scoped()
        .await?
        .filter(Role::is_full_admin.eq(true) & Role::is_active.eq(true))
        .select_column(Role::id);
    let holders = shared::table("user_roles")
        .filter(db::col("role_id").is_in(roles))
        .select([db::col("user_id")]);

    User::scoped()
        .await?
        .filter(User::id.is_in(holders))
        .pluck(User::id)
        .await
}

async fn sentence(cx: Cx) -> laravel::Result<String> {
    let log = cx.record::<AuditLog>();
    match log.description.as_deref() {
        Some(description) if !description.is_empty() && description != "0" => Ok(description.to_owned()),
        _ => audit_log::describe(&log).await,
    }
}

async fn distinct(logs: Builder<AuditLog>, column: &str) -> laravel::Result<Value> {
    let column = db::col(column);
    let values: Vec<String> = logs
        .select_column(column.clone())
        .distinct()
        .order_by(column.clone().asc())
        .pluck(column)
        .await?;

    Ok(pairs(values.into_iter().map(|value| (value.clone(), value))))
}

async fn staff(_cx: Cx) -> laravel::Result<Value> {
    let staff = User::scoped()
        .await?
        .filter(User::id.is_not_in(full_admin_ids().await?))
        .order_by(User::name.asc())
        .limit(100)
        .get()
        .await?;

    Ok(pairs(staff.into_iter().map(|user| (user.id, user.name))))
}

async fn containing(cx: Cx, query: Builder<AuditLog>, column: &'static str) -> laravel::Result<Builder<AuditLog>> {
    let value = cx.data().at("value");
    match value.truthy() {
        true => admin::table::containing(query, &value.text(), column).await,
        false => Ok(query),
    }
}

pub struct ListAuditLogs;

#[async_trait]
impl Page for ListAuditLogs {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&AuditLogResource)
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![
            Action::make("export")
                .label("Export CSV")
                .color("gray")
                .visible_when(|_: Cx| allows("audit_logs.export"))
                .action(export_csv),
        ])
    }
}

/// The newest thousand of what the list shows.
async fn export_csv(cx: Cx) -> laravel::Result<()> {
    if !allows("audit_logs.export").await? {
        return Err(laravel::abort(403));
    }
    let logs = admin::runtime::filtered_table_query(&cx)
        .await?
        .typed::<AuditLog>()
        .order_by(AuditLog::created_at.desc())
        .limit(1000)
        .with(AuditLog::actor)
        .get()
        .await?;

    let headings = [
        "When",
        "Actor",
        "Email",
        "Action",
        "Description",
        "IP",
        "Subject Type",
        "Subject ID",
    ];
    let mut csv = csv_line(&headings.map(str::to_owned));
    for log in &logs {
        let actor = log.actor.as_ref();
        let description = match log.description.as_deref() {
            Some(description) if !description.is_empty() && description != "0" => description.to_owned(),
            _ => audit_log::describe(log).await?,
        };
        csv.push_str(&csv_line(&[
            clock::format(log.created_at),
            actor.map_or_else(|| "System".to_owned(), |actor| actor.name.clone()),
            actor.map(|actor| actor.email.clone()).unwrap_or_default(),
            log.action.clone(),
            description,
            log.ip.clone().unwrap_or_default(),
            log.subject_type.clone().unwrap_or_default(),
            log.subject_id.map(|id| id.to_string()).unwrap_or_default(),
        ]));
    }

    cx.download_file("audit-logs.csv", "text/csv; charset=UTF-8", csv.into_bytes())
        .await
}

pub struct ViewAuditLog;

#[async_trait]
impl Page for ViewAuditLog {
    fn kind(&self) -> PageKind {
        PageKind::ViewRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&AuditLogResource)
    }

    async fn infolist(&self, _cx: &Cx) -> laravel::Result<Option<Schema>> {
        Ok(Some(Schema::components([
            Section::make(())
                .schema([
                    TextEntry::make("created_at").label("When").date_time(),
                    TextEntry::make("action").badge(),
                    TextEntry::make("actor.name").label("Actor").placeholder("System"),
                    TextEntry::make("actor.email").label("Email").placeholder("—"),
                    TextEntry::make("ip").label("IP").placeholder("—"),
                    TextEntry::make("subject_type").label("Subject type").placeholder("—"),
                    TextEntry::make("subject_id").label("Subject ID").placeholder("—"),
                    TextEntry::make("description").state(sentence).column_span_full(),
                ])
                .columns(3),
            Section::make("Context")
                .visible_when(|cx: Cx| cx.any_record().is_some_and(|log| log.get("context").filled()))
                .schema([KeyValueEntry::make("context").label("").column_span_full()]),
        ])))
    }
}
