//! `AuditLogsRelationManager`: a business's whole audit trail, to read. Unlike the business's own
//! screen it includes what its full admins did, which is often what an operator is looking for.

use admin::prelude::*;
use laravel::db::col;
use laravel::time::civil::Date;

use super::relations::owner_id;
use crate::models::{AuditLog, User};
use crate::services::audit_log;
use crate::support::php;

pub struct AuditLogsRelationManager;

#[async_trait]
impl RelationManager for AuditLogsRelationManager {
    fn relationship(&self) -> &'static str {
        "auditLogs"
    }

    fn title(&self) -> &'static str {
        "Audit Logs"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("action")
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("created_at").label("When").date_time().sortable(),
                TextColumn::make("actor.name")
                    .label("Actor")
                    .placeholder("System")
                    .searchable(),
                TextColumn::make("actor.email")
                    .label("Email")
                    .placeholder("—")
                    .toggleable(),
                TextColumn::make("action").badge().searchable().sortable(),
                TextColumn::make("description")
                    .label("Description")
                    .state(description)
                    .wrap(),
                TextColumn::make("ip").label("IP").placeholder("—").toggleable(),
                TextColumn::make("subject_type")
                    .label("Subject")
                    .placeholder("—")
                    .toggled_hidden_by_default(),
            ])
            .default_sort_desc("created_at")
            .default_pagination_page_option(50)
            .filters([
                SelectFilter::make("action").multiple().options(actions),
                SelectFilter::make("actor_id").label("Actor").options(actors),
                Filter::make("created_at")
                    .schema([DatePicker::make("from"), DatePicker::make("to")])
                    .query(between),
            ])
            .record_actions([ViewAction::make().schema([
                Section::make(())
                    .schema([
                        TextEntry::make("created_at").label("When").date_time(),
                        TextEntry::make("action").badge(),
                        TextEntry::make("actor.name").label("Actor").placeholder("System"),
                        TextEntry::make("actor.email").label("Email").placeholder("—"),
                        TextEntry::make("ip").label("IP").placeholder("—"),
                        TextEntry::make("subject_type").label("Subject type").placeholder("—"),
                        TextEntry::make("subject_id").label("Subject ID").placeholder("—"),
                        TextEntry::make("description").state(description).column_span_full(),
                    ])
                    .columns(3),
                Section::make("Context")
                    .visible_when(|cx: Cx| cx.any_record().is_some_and(|log| log.get("context").filled()))
                    .schema([KeyValueEntry::make("context").label("").column_span_full()]),
            ])]))
    }
}

/// The entry's own sentence, or one worded from what it recorded.
async fn description(cx: Cx) -> laravel::Result<String> {
    let log = cx.record::<AuditLog>();
    match log.description.as_deref().filter(|text| !php::empty(Some(text))) {
        Some(text) => Ok(text.to_owned()),
        None => audit_log::describe(&log).await,
    }
}

/// The actions that this business's trail has.
async fn actions(cx: Cx) -> laravel::Result<Value> {
    let actions: Vec<String> = AuditLog::scoped()
        .await?
        .filter(AuditLog::tenant_id.eq(owner_id(&cx)))
        .distinct()
        .order_by(AuditLog::action.asc())
        .pluck(AuditLog::action)
        .await?;

    Ok(pairs(actions.iter().map(|action| (action.as_str(), action.as_str()))))
}

/// The business's first hundred users by name.
async fn actors(cx: Cx) -> laravel::Result<Value> {
    let users = User::scoped()
        .await?
        .filter(User::tenant_id.eq(owner_id(&cx)))
        .order_by(User::name.asc())
        .limit(100)
        .get()
        .await?;

    Ok(pairs(users.iter().map(|user| (user.id, user.name.as_str()))))
}

/// The entries from one day to another, both included.
fn between(cx: Cx, mut query: Builder<AuditLog>) -> Builder<AuditLog> {
    let day = |name: &str| -> Option<Date> { cx.data().at(name).filled_text()?.get(..10)?.parse().ok() };
    let on = col("audit_logs.created_at").date();
    if let Some(from) = day("from") {
        query = query.filter(on.clone().ge(from));
    }
    if let Some(to) = day("to") {
        query = query.filter(on.le(to));
    }

    query
}
