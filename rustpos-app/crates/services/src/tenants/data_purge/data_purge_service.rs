//! `App\Services\Tenancy\DataPurge\DataPurgeService`: carries out a purge that an operator previewed, all of it or nothing.
//!
//! It plans again (the plan must be the one of the preview), writes the backup, unlinks the rows
//! that stay, deletes children before parents, puts right what the deleted rows left behind,
//! settles the document numbers and records the purge. All of that is one transaction. When any of
//! it fails, the database is as it was, and the unfinished backup is deleted.

use laravel::db::{DatabaseError, Values, col};
use laravel::model::create;
use laravel::str;
use laravel::time::ToSpan;
use serde_json::{Map, Value, json};

use super::purge_backup::{self, PurgeBackup};
use super::purge_catalog::Selection;
use super::purge_graph::PurgeGraph;
use super::purge_plan::PurgePlan;
use super::{
    aborted, conflict, data_purge_audit, exclusively, purge_caches, purge_numbering, purge_planner,
    tenant_state_reconciler as reconciler,
};
use crate::config::TenancyPurge;
use crate::models::central::{CentralAdmin, Tenant, TenantDataPurge};
use crate::support::json::PhpJson;
use crate::support::{clock, php, shared};

const CHUNK: usize = 500;

/// What an operator confirmed.
#[derive(Clone, Debug)]
pub struct Request<'a> {
    /// From [`purge_catalog::normalize`](super::purge_catalog::normalize).
    pub selections: &'a [Selection],
    /// The fingerprint of the plan that they saw.
    pub expected_fingerprint: &'a str,
    /// `None` when the platform itself runs the purge.
    pub admin: Option<&'a CentralAdmin>,
    /// Go on numbering after the deleted documents, instead of starting again.
    pub continue_numbering: bool,
    pub note: Option<&'a str>,
}

/// From a request, run it in `laravel::task::background`: see [`data_purge`](super).
pub async fn execute(tenant: &Tenant, request: &Request<'_>) -> laravel::Result<TenantDataPurge> {
    let purge = exclusively(tenant.id, async || {
        let mut backup = PurgeBackup::default();
        let result = shared::transaction(async |_| run(tenant, request, &mut backup).await).await;
        if result.is_err() {
            backup.abort().await;
        }

        result.map_err(|error| {
            let Some(cause) = error.downcast_ref::<DatabaseError>() else {
                return error;
            };
            tracing::error!(tenant_id = tenant.id, error = %cause, "Tenant data purge rolled back");
            let code = cause.as_server_error().and_then(|server| server.code.as_deref());
            if code.is_some_and(|code| code.starts_with("23")) {
                return conflict(
                    "The tenant's data changed while the purge was running, so it was rolled back. Nothing was \
                     deleted — preview and try again.",
                );
            }

            error
        })
    })
    .await?;

    purge_caches::flush(tenant.id).await?;

    let who = request.admin.map_or_else(
        || "A system data migration".to_owned(),
        |admin| format!("Central admin {}", admin.email),
    );
    let expires = purge.expires_at.map(|at| at.date().to_string()).unwrap_or_default();
    let keys: Vec<_> = request.selections.iter().map(|selection| &selection.key).collect();
    let mut details = Map::new();
    details.insert("purge".into(), json!(purge.uuid));
    details.insert("categories".into(), json!(keys));
    details.insert("total_rows".into(), json!(purge.total_rows));
    details.insert("continue_numbering".into(), json!(request.continue_numbering));
    data_purge_audit::record(
        tenant,
        request.admin,
        "tenant.data_purged",
        &format!(
            "{who} purged {} record(s) ({}) from this tenant. A backup is kept until {expires}.",
            php::number_format(purge.total_rows as f64, 0),
            purge.category_labels(),
        ),
        details,
    )
    .await?;

    Ok(purge)
}

async fn run(tenant: &Tenant, request: &Request<'_>, backup: &mut PurgeBackup) -> laravel::Result<TenantDataPurge> {
    let graph = PurgeGraph::load().await?;
    let plan = purge_planner::plan(&graph, tenant.id, request.selections).await?;
    if plan.fingerprint != request.expected_fingerprint {
        return Err(conflict(
            "The tenant's data changed since you previewed this purge. Preview again to see the current numbers. \
             Nothing was deleted.",
        ));
    }
    if plan.is_empty() {
        return Err(aborted("There is nothing to delete for this selection."));
    }

    let uuid = str::uuid().to_string();
    let path = purge_backup::relative_path_for(tenant.id, &uuid);
    let captured = reconciler::capture(&plan).await?;

    write_rows(&graph, &plan, backup, &path).await?;
    unlink(&graph, &plan, backup).await?;
    delete_rows(&graph, &plan).await?;

    let changes = reconciler::apply(&plan, &captured).await?;
    for chunk in changes.chunks(CHUNK) {
        backup.write(&json!({ "type": "reconcile", "changes": chunk }))?;
    }

    if !request.continue_numbering {
        purge_numbering::restart(tenant.id, &purge_numbering::kinds(&plan)).await?;
    }

    let counts = plan.ids.iter().map(|(table, ids)| (table.clone(), json!(ids.len())));
    backup.write(&json!({ "type": "footer", "counts": array(counts.collect()) }))?;
    let file = backup.finish().await?;

    let mut summary = plan.to_summary(&graph);
    summary.insert("reconciled".into(), changes.len().into());
    let numbering = if request.continue_numbering {
        "continue"
    } else {
        "restart"
    };
    summary.insert("numbering".into(), numbering.into());

    let retention_days = laravel::config().section::<TenancyPurge>().retention_days;
    create!(TenantDataPurge {
        uuid: uuid,
        tenant_id: tenant.id,
        central_admin_id: request.admin.map(|admin| admin.id),
        status: TenantDataPurge::STATUS_COMPLETED,
        selections: PhpJson(json!(plan.selections)),
        summary: PhpJson(Value::Object(summary)),
        fingerprint: &plan.fingerprint,
        note: request.note.map(str::to_owned),
        continue_numbering: request.continue_numbering,
        total_rows: plan.total_rows() as u64,
        backup_path: path,
        backup_bytes: file.bytes,
        backup_sha256: file.sha256,
        expires_at: clock::now() + retention_days.days(),
    })
    .await
}

/// PHP's `json_encode` of an array with names for keys: one without any is `[]`.
fn array(map: Map<String, Value>) -> Value {
    if map.is_empty() {
        return json!([]);
    }

    Value::Object(map)
}

/// The header and every row to delete, parents first.
async fn write_rows(graph: &PurgeGraph, plan: &PurgePlan, backup: &mut PurgeBackup, path: &str) -> laravel::Result<()> {
    let order: Vec<&str> = graph
        .insert_order()
        .into_iter()
        .filter(|table| !plan.of(table).is_empty())
        .collect();
    let columns = order.iter().map(|table| {
        let names: Vec<_> = graph.columns(table).iter().map(|column| &column.name).collect();

        ((*table).to_owned(), json!(names))
    });

    backup.open(path).await?;
    backup.write(&json!({
        "type": "header",
        "version": purge_backup::VERSION,
        "tenant_id": plan.tenant_id,
        "created_at": now_iso8601(),
        "order": order,
        "columns": array(columns.collect()),
    }))?;

    for table in order {
        for chunk in plan.of(table).chunks(CHUNK) {
            let id = format!("{table}.id");
            let query = graph
                .owned_by(table, plan.tenant_id)?
                .filter(col(id.clone()).is_in(chunk))
                .order_by(col(id));
            let rows = graph.rows(table, query).await?;
            if rows.len() != chunk.len() {
                return Err(conflict(format!(
                    "Some {} changed while the backup was being written. Nothing was deleted — preview and try again.",
                    graph.label(table)
                )));
            }
            backup.write_rows(table, rows)?;
        }
    }

    Ok(())
}

/// `now()->toIso8601String()`.
fn now_iso8601() -> String {
    let timezone = crate::tenancy::context::current().app_timezone();

    laravel::now()
        .with_time_zone(timezone)
        .strftime("%Y-%m-%dT%H:%M:%S%:z")
        .to_string()
}

async fn unlink(graph: &PurgeGraph, plan: &PurgePlan, backup: &mut PurgeBackup) -> laravel::Result<()> {
    for entry in &plan.nullify {
        let rows: Map<String, Value> = entry
            .rows
            .iter()
            .map(|(id, old)| (id.to_string(), json!(old)))
            .collect();
        backup.write(&json!({
            "type": "nullify",
            "table": entry.table,
            "column": entry.column,
            "loose": false,
            "rows": rows,
        }))?;

        let ids: Vec<u64> = entry.rows.iter().map(|(id, _)| *id).collect();
        for chunk in ids.chunks(CHUNK) {
            graph
                .owned_by(&entry.table, plan.tenant_id)?
                .filter(col("id").is_in(chunk))
                .update(Values::new().set(&entry.column, None::<u64>))
                .await?;
        }
    }

    Ok(())
}

async fn delete_rows(graph: &PurgeGraph, plan: &PurgePlan) -> laravel::Result<()> {
    for table in graph.deletion_order() {
        for chunk in plan.of(table).chunks(CHUNK) {
            let deleted = graph
                .owned_by(table, plan.tenant_id)?
                .filter(col(format!("{table}.id")).is_in(chunk))
                .delete()
                .await?;
            if deleted != chunk.len() as u64 {
                return Err(conflict(format!(
                    "Expected to delete {} {} but {deleted} were removed. The purge was rolled back and nothing was \
                     deleted.",
                    chunk.len(),
                    graph.label(table)
                )));
            }
        }
    }

    Ok(())
}
