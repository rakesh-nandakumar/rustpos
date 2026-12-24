//! Deleting a business's data, its backup, and putting it back. The scenarios are in
//! `W9/data-purge`.

use app::models::central::{CentralAdmin, Tenant, TenantDataPurge};
use app::services::tenants::data_purge::data_purge_service::{self, Request};
use app::services::tenants::data_purge::purge_catalog::{self, Selection};
use app::services::tenants::data_purge::purge_graph::PurgeGraph;
use app::services::tenants::data_purge::purge_plan::PurgePlan;
use app::services::tenants::data_purge::{
    backup_pruning, data_restore_service, purge_backup, purge_planner, purge_token, tenant_state_reconciler,
};
use app::services::tenants::table_topology;
use app::support::shared;
use laravel::db;
use serde_json::{Map, Value, json};

use super::json;
use crate::args::{self, Args, scalar};

/// `App\Services\Tenancy\DataPurge\{class}`.
pub async fn call(class: &str, method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    match (class, method) {
        ("PurgeCatalog", "describe") => json(purge_catalog::describe(args.to(0, "tenantId")).await),
        ("PurgeCatalog", "normalize") => {
            json(purge_catalog::normalize(args.get(0, "input"), args.to(1, "tenantId")).await)
        }
        ("PurgePlanner", "plan") => Some(planned(args.to(0, "tenantId"), args.to(1, "selections")).await),
        ("TenantStateReconciler", "preview") => json(preview(args.get(0, "plan")).await),
        ("PurgeToken", "issue") => json(purge_token::issue(&args.text(0, "kind"), args.to(1, "claims"))),
        ("PurgeToken", "read") => json(purge_token::read(&args.text(0, "token"), &args.text(1, "kind"))),
        ("PurgeBackup", "read") => json(records(&args.text(0, "relativePath"))),
        ("PurgeBackup", "exists") => json(purge_backup::exists(&args.text(0, "relativePath")).await),
        ("PurgeBackup", "delete") => json(purge_backup::delete(&args.text(0, "relativePath")).await),
        ("PurgeBackup", "open") => {
            let mut backup = purge_backup::PurgeBackup::default();

            json(backup.open(&args.text(0, "relativePath")).await)
        }
        ("DataPurgeService", "execute") => Some(execute(args).await),
        ("DataRestoreService", "check") => Some(restore(args, false).await),
        ("DataRestoreService", "restore") => Some(restore(args, true).await),
        _ => None,
    }
}

async fn plan(tenant_id: u64, selections: Vec<Selection>) -> laravel::Result<(PurgeGraph, PurgePlan)> {
    let graph = PurgeGraph::load().await?;
    let plan = purge_planner::plan(&graph, tenant_id, &selections).await?;

    Ok((graph, plan))
}

/// The plan as PHP's object has it.
async fn planned(tenant_id: u64, selections: Vec<Selection>) -> laravel::Result<Value> {
    let (_, plan) = plan(tenant_id, selections).await?;

    let categories: Map<String, Value> = plan
        .categories
        .iter()
        .map(|planned| {
            let roots: Map<String, Value> = planned
                .roots
                .iter()
                .map(|(table, count)| ((*table).to_owned(), json!(count)))
                .collect();
            let category = json!({
                "label": planned.category.label,
                "module": planned.category.module,
                "master": planned.category.master,
                "roots": roots,
                "total": planned.total,
            });

            (planned.category.key.to_owned(), category)
        })
        .collect();
    let reasons: Map<String, Value> = plan
        .reasons
        .iter()
        .map(|(table, reasons)| {
            let reasons = reasons
                .iter()
                .map(|reason| json!({ "kind": reason.kind.name(), "table": reason.table, "count": reason.count }));

            (table.clone(), reasons.collect())
        })
        .collect();
    let nullify: Vec<Value> = plan
        .nullify
        .iter()
        .map(|entry| {
            let rows: Map<String, Value> = entry
                .rows
                .iter()
                .map(|(id, old)| (id.to_string(), json!(old)))
                .collect();

            json!({ "table": entry.table, "column": entry.column, "loose": false, "rows": rows })
        })
        .collect();
    let zero_stock = plan.zero_stock.as_ref().map(|stock| {
        json!({
            "branches": stock.branches,
            "rows": stock.rows,
            "targets": { "stock_batches": stock.targets.stock_batches, "branch_stock": stock.targets.branch_stock },
        })
    });

    Ok(json!({
        "tenantId": plan.tenant_id,
        "selections": plan.selections,
        "categories": categories,
        "ids": plan.ids,
        "seeded": plan.seeded,
        "reasons": reasons,
        "nullify": nullify,
        "warnings": plan.warnings,
        "zeroStock": zero_stock,
        "fingerprint": plan.fingerprint,
    }))
}

/// The plan of an earlier step, worked out again.
async fn earlier(planned: &Value) -> laravel::Result<(PurgeGraph, PurgePlan)> {
    let tenant_id = planned["tenantId"].as_u64().expect("the argument is a plan");

    plan(tenant_id, serde_json::from_value(planned["selections"].clone())?).await
}

async fn preview(planned: &Value) -> laravel::Result<Vec<tenant_state_reconciler::Repair>> {
    tenant_state_reconciler::preview(&earlier(planned).await?.1).await
}

async fn execute(args: &Args) -> laravel::Result<Value> {
    let tenant: Tenant = args.model(0, "tenant").await?;
    let selections: Vec<Selection> = args.to(1, "selections");
    let fingerprint = args.text(2, "expectedFingerprint");
    let admin: Option<CentralAdmin> = args.optional_model(3, "admin").await?;
    let note: Option<String> = args.to(5, "note");
    let request = Request {
        selections: &selections,
        expected_fingerprint: &fingerprint,
        admin: admin.as_ref(),
        continue_numbering: args.to(4, "continueNumbering"),
        note: note.as_deref(),
    };

    Ok(args::model(&data_purge_service::execute(&tenant, &request).await?))
}

async fn restore(args: &Args, for_real: bool) -> laravel::Result<Value> {
    let mut purge: TenantDataPurge = args.model(0, "purge").await?;
    let report = if for_real {
        let admin: CentralAdmin = args.model(1, "admin").await?;
        data_restore_service::restore(&mut purge, &admin).await?
    } else {
        data_restore_service::check(&purge).await?
    };

    Ok(serde_json::to_value(report)?)
}

fn records(path: &str) -> laravel::Result<Vec<Value>> {
    purge_backup::read(path)?.collect()
}

/// `App\Services\Tenancy\TableTopology::order()`.
pub fn topology(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if method != "order" {
        return None;
    }
    let dependencies = args
        .get(0, "dependencies")
        .as_object()
        .expect("a table's parents by table");
    let dependencies: Vec<(&str, Vec<&str>)> = dependencies
        .iter()
        .map(|(table, parents)| {
            let parents = parents.as_array().into_iter().flatten().filter_map(Value::as_str);

            (table.as_str(), parents.collect())
        })
        .collect();

    json(Ok(table_topology::order(&dependencies)))
}

/// `App\Models\Central\TenantDataPurge`'s own methods.
pub async fn model(key: &Value, method: &str) -> laravel::Result<Value> {
    let id = key.as_u64().expect("a purge has a number for a key");
    let purge = TenantDataPurge::query().find_or_fail(id).await?;

    Ok(match method {
        "isRestorable" => purge.is_restorable().into(),
        "categoryLabels" => purge.category_labels().into(),
        method => panic!("TenantDataPurge has no {method}"),
    })
}

/// `Artisan::call('tenant-data:prune-backups')`, which answers with its exit code.
pub async fn command(args: &Args) -> Option<laravel::Result<Value>> {
    if args.get(0, "command") != "tenant-data:prune-backups" {
        return None;
    }

    json(
        async {
            backup_pruning::prune_expired().await?;
            backup_pruning::prune_orphans().await?;

            Ok(0)
        }
        .await,
    )
}

/// `Storage::put($path, $contents)`.
pub async fn put_file(args: &Args) -> Option<laravel::Result<Value>> {
    let stored = async {
        purge_backup::disk()?
            .put(&args.text(0, "path"), args.text(1, "contents"))
            .await?;

        Ok(true)
    };

    json(stored.await)
}

/// `DB::update($sql, $bindings)` and the like: what somebody else does between two steps.
pub async fn database(method: &str, args: &Args) -> Option<laravel::Result<Value>> {
    if !matches!(method, "insert" | "update" | "delete") {
        return None;
    }
    let run = async {
        let mut query = shared::connection()?.query(db::AssertSqlSafe(args.text(0, "query")));
        for binding in args.get(1, "bindings").as_array().into_iter().flatten() {
            query = query.bind(scalar(binding));
        }
        let changed = query.update().await?;

        Ok(if method == "insert" {
            json!(true)
        } else {
            json!(changed)
        })
    };

    Some(run.await)
}

/// `Js::encode($value, $flags)` for the flags that a backup is written with, and PHP's `HEX` ones.
pub fn encoded(value: &Value) -> laravel::Result<Value> {
    let text = serde_json::to_string(value)?;
    let mut encoded = String::with_capacity(text.len());
    let mut rest = text.chars();
    while let Some(character) = rest.next() {
        match character {
            '\\' => match rest.next() {
                Some('"') => encoded.push_str("\\u0022"),
                Some(escaped) => encoded.extend(['\\', escaped]),
                None => unreachable!("JSON doesn't end in a backslash"),
            },
            '<' => encoded.push_str("\\u003C"),
            '>' => encoded.push_str("\\u003E"),
            '&' => encoded.push_str("\\u0026"),
            '\'' => encoded.push_str("\\u0027"),
            '\u{2028}' => encoded.push_str("\\u2028"),
            '\u{2029}' => encoded.push_str("\\u2029"),
            character => encoded.push(character),
        }
    }

    Ok(encoded.into())
}
