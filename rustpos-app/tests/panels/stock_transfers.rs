//! Saving and deleting stock transfers. PHP can't save one (see `stock_transfer_service`), so
//! there's nothing to compare with: the tests hold what each kind does to the stock, and that
//! deleting it puts everything back.

use laravel::db;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use app::support::shared;

use crate::browser::{Page, admin, in_row, on_demo_data};

/// A product without batches, serials or expiry, with a lot at Colombo (1) and none moved yet.
const PRODUCT: u64 = 4;
const LOT: u64 = 4;
const FROM: u64 = 1;
const TO: u64 = 2;

async fn number(sql: String) -> laravel::Result<f64> {
    let value: Option<f64> = shared::connection()?.query(db::AssertSqlSafe(sql)).scalar().await?;

    Ok(value.unwrap_or(0.0))
}

async fn run(sql: String) -> laravel::Result<()> {
    shared::connection()?.query(db::AssertSqlSafe(sql)).update().await?;

    Ok(())
}

/// These tests change the same rows, in transactions that are never committed, so they take turns.
/// The connection's end frees the lock.
async fn take_turns() -> laravel::Result<()> {
    let locked: Option<i64> = shared::connection()?
        .query("SELECT GET_LOCK('panels.stock', 120)")
        .scalar()
        .await?;
    assert_eq!(locked, Some(1), "another test keeps the stock");

    Ok(())
}

/// The branch's stock of the product, what its lots hold, and how many of its serials are there.
async fn holds(product: u64, branch: u64) -> laravel::Result<(f64, f64, f64)> {
    let of = format!("product_id = {product} AND branch_id = {branch}");

    Ok((
        number(format!(
            "SELECT CAST(SUM(quantity) AS DOUBLE) FROM branch_stock WHERE {of}"
        ))
        .await?,
        number(format!(
            "SELECT CAST(SUM(available_quantity) AS DOUBLE) FROM stock_batches WHERE {of}"
        ))
        .await?,
        number(format!(
            "SELECT CAST(COUNT(*) AS DOUBLE) FROM product_serials WHERE {of}"
        ))
        .await?,
    ))
}

async fn newest_transfer() -> laravel::Result<u64> {
    Ok(number("SELECT CAST(MAX(id) AS DOUBLE) FROM stock_transfers".into()).await? as u64)
}

async fn movements(transfer: u64) -> laravel::Result<f64> {
    number(format!(
        "SELECT CAST(COUNT(*) AS DOUBLE) FROM stock_movements \
         WHERE reference_type = 'App\\\\Models\\\\Inventory\\\\StockTransfer' AND reference_id = {transfer}"
    ))
    .await
}

/// Fills in the form and saves it. `steps` are the changes of the direction and type, each a
/// request of its own as in the browser.
async fn save(app: &Application, steps: &[Value], fields: Value) -> laravel::Result<Value> {
    let user = admin().await?;
    let mut page = Page::open(app, &user, "/vellix/app/stock-transfers/create").await;
    for step in steps {
        page.send(step.clone(), json!([])).await;
    }
    page.send(fields, json!([{ "method": "create", "arguments": [] }]))
        .await;

    Ok(page.screen.clone())
}

async fn delete(app: &Application, transfer: u64) -> laravel::Result<()> {
    let user = admin().await?;
    let mut page = Page::open(app, &user, "/vellix/app/stock-transfers").await;
    page.confirm(in_row("delete", transfer)).await;
    assert_eq!(page.notification()["status"], "success", "{}", page.screen["effects"]);

    Ok(())
}

fn line(product: u64, lot: Value, quantity: f64) -> Value {
    json!({ "a": { "product_id": product, "stock_batch_id": lot, "serial_ids": [], "quantity": quantity } })
}

fn head(items: Value) -> Value {
    json!({
        "data.from_branch_id": FROM.to_string(),
        "data.to_branch_id": TO.to_string(),
        "data.reason_id": "2",
        "data.items": items,
    })
}

fn saved(screen: &Value) {
    assert_eq!(screen["errors"], json!({}), "{}", screen["errors"]);
}

#[laravel::test]
async fn stock_sent_to_a_branch_moves_and_comes_back() -> laravel::Result<()> {
    on_demo_data(async |app| {
        take_turns().await?;
        for batch_tracked in [0, 1] {
            run(format!(
                "UPDATE products SET is_batch_tracked = {batch_tracked} WHERE id = {PRODUCT}"
            ))
            .await?;
            let (from, to) = (holds(PRODUCT, FROM).await?, holds(PRODUCT, TO).await?);

            saved(&save(app, &[], head(line(PRODUCT, json!(LOT), 2.0))).await?);

            assert_eq!(holds(PRODUCT, FROM).await?, (from.0 - 2.0, from.1 - 2.0, from.2));
            assert_eq!(holds(PRODUCT, TO).await?, (to.0 + 2.0, to.1 + 2.0, to.2));
            let transfer = newest_transfer().await?;
            assert_eq!(movements(transfer).await?, 2.0);
            let audited = number(
                "SELECT CAST(COUNT(*) AS DOUBLE) FROM audit_logs WHERE action = 'stock_transfer.created'".into(),
            )
            .await?;
            assert!(audited > 0.0);

            delete(app, transfer).await?;

            assert_eq!(holds(PRODUCT, FROM).await?, from, "batch tracked: {batch_tracked}");
            assert_eq!(holds(PRODUCT, TO).await?, to, "batch tracked: {batch_tracked}");
        }

        Ok(())
    })
    .await
}

#[laravel::test]
async fn stock_sent_outside_leaves_its_lot_and_comes_back() -> laravel::Result<()> {
    on_demo_data(async |app| {
        take_turns().await?;
        let (from, to) = (holds(PRODUCT, FROM).await?, holds(PRODUCT, TO).await?);
        let mut fields = head(line(PRODUCT, json!(LOT), 3.0));
        fields["data.to_external_name"] = "Acme".into();
        fields["data.to_branch_id"] = Value::Null;

        saved(&save(app, &[json!({ "data.transfer_type": "external" })], fields).await?);

        assert_eq!(holds(PRODUCT, FROM).await?, (from.0 - 3.0, from.1 - 3.0, from.2));
        assert_eq!(holds(PRODUCT, TO).await?, to);
        let transfer = newest_transfer().await?;
        assert_eq!(movements(transfer).await?, 1.0);

        delete(app, transfer).await?;

        assert_eq!(holds(PRODUCT, FROM).await?, from);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn stock_received_from_a_branch_becomes_a_lot_and_goes_back() -> laravel::Result<()> {
    on_demo_data(async |app| {
        take_turns().await?;
        let (from, to) = (holds(PRODUCT, FROM).await?, holds(PRODUCT, TO).await?);
        let inward = json!({ "data.direction": "inward" });

        saved(&save(app, &[inward], head(line(PRODUCT, json!(LOT), 2.0))).await?);

        assert_eq!(holds(PRODUCT, FROM).await?, (from.0 - 2.0, from.1 - 2.0, from.2));
        assert_eq!(holds(PRODUCT, TO).await?, (to.0 + 2.0, to.1 + 2.0, to.2));
        let transfer = newest_transfer().await?;
        let lot = number(format!(
            "SELECT CAST(destination_stock_batch_id AS DOUBLE) FROM stock_transfers WHERE id = {transfer}"
        ))
        .await?;
        assert!(lot > 0.0);

        delete(app, transfer).await?;

        assert_eq!(holds(PRODUCT, FROM).await?, from);
        assert_eq!(holds(PRODUCT, TO).await?, to);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn serials_received_from_outside_are_new_and_leave_on_deletion() -> laravel::Result<()> {
    on_demo_data(async |app| {
        take_turns().await?;
        run(format!(
            "UPDATE products SET is_serial_tracked = 1 WHERE id = {PRODUCT}"
        ))
        .await?;
        let to = holds(PRODUCT, TO).await?;
        let steps = [
            json!({ "data.direction": "inward" }),
            json!({ "data.transfer_type": "external" }),
        ];
        let fields = json!({
            "data.from_external_name": "Acme",
            "data.to_branch_id": TO.to_string(),
            "data.reason_id": "2",
            "data.items": { "a": { "product_id": PRODUCT, "serial_numbers": "SN-1\nSN-2, SN-3", "quantity": 1 } },
        });

        saved(&save(app, &steps, fields.clone()).await?);

        assert_eq!(holds(PRODUCT, TO).await?, (to.0 + 3.0, to.1, to.2 + 3.0));
        let transfer = newest_transfer().await?;
        assert_eq!(movements(transfer).await?, 1.0);

        let again = save(app, &steps, fields).await?;
        assert_eq!(
            again["errors"]["data.items.0.serial_numbers"][0],
            "A serial number already exists for this product."
        );

        delete(app, transfer).await?;

        assert_eq!(holds(PRODUCT, TO).await?, to);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn more_than_the_lot_holds_is_refused() -> laravel::Result<()> {
    on_demo_data(async |app| {
        take_turns().await?;
        let from = holds(PRODUCT, FROM).await?;
        let transfers = newest_transfer().await?;

        let screen = save(app, &[], head(line(PRODUCT, json!(LOT), from.1 + 1.0))).await?;

        let message = screen["errors"]["data.items"][0].as_str().unwrap_or_default();
        assert!(
            message.contains("only") || message.starts_with("Cannot transfer"),
            "{}",
            screen["errors"]
        );
        assert_eq!(holds(PRODUCT, FROM).await?, from);
        assert_eq!(newest_transfer().await?, transfers);

        Ok(())
    })
    .await
}
