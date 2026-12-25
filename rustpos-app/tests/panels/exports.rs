//! What the lists' exports hold. `exports/<Exporter>.csv` holds PHP's text for the demo data;
//! `migration/tools/kit/exports.php` writes it.

use std::fs;
use std::path::Path;
use std::sync::Arc;

use admin::cx::Cx;
use admin::export::{self, Exporter};
use laravel::db::{self, col};
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use app::panels::app::exports::*;
use app::support::shared;
use app::tenancy::context::CurrentContext;
use app::tenancy::scope::Without;

use crate::browser::{Page, admin, on_demo_data};
use crate::screens::seeds;

const EXPORTERS: [&dyn Exporter; 21] = [
    &AuditLogExporter,
    &BarcodeLabelExporter,
    &BranchExporter,
    &CardMachineExporter,
    &ChequeExporter,
    &CreditNoteExporter,
    &CustomOrderExporter,
    &CustomerExporter,
    &CustomerLoyaltyBalanceExporter,
    &DamageExporter,
    &GrnExporter,
    &InvoiceExporter,
    &LoyaltyPointTransactionExporter,
    &ProductExporter,
    &ReturnGrnExporter,
    &SalesOrderExporter,
    &StockMovementExporter,
    &SupplierPaymentExporter,
    &TillExporter,
    &TillSessionExporter,
    &VoucherExporter,
];

#[laravel::test]
async fn every_export_holds_what_phps_does() -> laravel::Result<()> {
    on_demo_data(async |_| {
        for sql in seeds() {
            shared::connection()?.query(db::AssertSqlSafe(sql)).update().await?;
        }
        let user = admin().await?;
        let context = CurrentContext::web();
        context.set_tenant_id(user.tenant_id);
        context.set_user(Arc::new(user));
        context.set_all_branches();

        context.scope(compare()).await
    })
    .await
}

async fn compare() -> laravel::Result<()> {
    let mut wrong = Vec::new();
    for exporter in EXPORTERS {
        let name = exporter.class().rsplit('\\').next().unwrap_or_default();
        let expected = fs::read_to_string(folder().join(format!("{name}.csv")))?;
        let actual = csv(exporter).await?;
        let lines = expected.lines().zip(actual.lines());
        let first = lines.enumerate().find(|(_, (expected, actual))| expected != actual);
        if expected != actual {
            wrong.push(name);
            println!(
                "{name}: {} and {} lines",
                expected.lines().count(),
                actual.lines().count()
            );
            if let Some((line, (expected, actual))) = first {
                println!("  line {line}\n  - {expected}\n  + {actual}");
            }
        }
    }
    assert!(wrong.is_empty(), "these differ: {wrong:?}");

    Ok(())
}

fn folder() -> std::path::PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/panels/exports")
}

async fn csv(exporter: &dyn Exporter) -> laravel::Result<String> {
    let model = admin::registry::model(exporter.model())?;
    let order = col(format!("{}.{}", model.table, model.key)).asc();
    let query = (model.query)(Without::default()).await?.unordered().order_by(order);
    let columns = exporter.columns().await?;
    let headings = columns.iter().map(export::ExportColumn::heading).collect();
    let cx = Cx::new(Value::Null, Value::Null, "");
    let rows = export::cells(exporter, &columns, query.rows(0, Some(150)).await?, &cx).await?;

    Ok(std::iter::once(&headings)
        .chain(&rows)
        .map(|row| export::csv_line(row))
        .collect())
}

/// A click on "Export CSV" and "Export PDF", and the file that the browser is sent to.
#[laravel::test]
async fn a_list_is_downloaded_as_it_is_shown() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let user = admin().await?;
        shared::table("audit_logs")
            .filter(col("action").eq("grn.created"))
            .update(laravel::db::values! { actor_id: 3 })
            .await?;
        let mut page = Page::open(app, &user, "/vellix/app/audit-logs").await;
        page.send(json!({ "tableSearch": "grn.created" }), json!([])).await;
        let rows = shared::table("audit_logs").filter(col("action").eq("grn.created"));
        let expected = usize::try_from(rows.count().await?).expect("a count") + 1;

        let action = json!(["exportCsv", {}, { "table": true }]);
        let screen = page.call("mountAction", action).await;
        let url = screen["effects"]["download"].as_str().expect("a file").to_owned();
        let response = app.get(&url).acting_as(&user).await;
        response.assert_ok();
        response.assert_header("content-type", "text/csv");
        let csv = response.text();
        assert!(csv.starts_with("When,Actor,"), "{csv}");
        assert_eq!(csv.lines().count(), expected);

        let action = json!(["exportPdf", {}, { "table": true }]);
        let screen = page.call("mountAction", action).await;
        let url = screen["effects"]["download"].as_str().expect("a file").to_owned();
        let response = app.get(&url).acting_as(&user).await;
        response.assert_ok();
        response.assert_header("content-type", "application/pdf");

        Ok(())
    })
    .await
}
