//! The addresses outside the panels: the pages that print, the pictures of barcodes and what a
//! browser reads to install the app.

use laravel::db;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;

use app::models::User;
use app::support::shared;

use crate::browser::{admin, on_demo_data, user};

async fn run(sql: &str) -> laravel::Result<()> {
    shared::connection()?
        .query(db::AssertSqlSafe(sql.to_owned()))
        .update()
        .await?;

    Ok(())
}

async fn id(sql: &str) -> laravel::Result<u64> {
    let found: Option<i64> = shared::connection()?
        .query(db::AssertSqlSafe(sql.to_owned()))
        .scalar()
        .await?;

    Ok(found.unwrap_or_default() as u64)
}

/// A user of the first branch with no role.
async fn nobody() -> laravel::Result<User> {
    run("INSERT INTO users (tenant_id, name, email, status, password) \
         VALUES (1, 'No One', 'nobody@vellix.test', 'active', 'x')")
    .await?;

    let user = user("nobody@vellix.test").await?;
    run(&format!(
        "INSERT INTO user_warehouse_access (user_id, warehouse_id) VALUES ({}, 1)",
        user.id
    ))
    .await?;

    Ok(user)
}

fn shows(response: TestResponse, texts: &[&str]) {
    response.assert_ok();
    let body = response.text();
    for text in texts {
        assert!(body.contains(text), "the page doesn't show {text:?}: {body}");
    }
}

#[laravel::test]
async fn stored_documents_print_for_who_may_see_them() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let (admin, nobody) = (admin().await?, nobody().await?);
        for (path, text) in [
            ("/vellix/invoices/1/print", "I2612000001"),
            ("/vellix/invoices/1/print/thermal80", "80mm receipt"),
            ("/vellix/returns/1/print", "Return Receipt"),
            ("/vellix/returns/1/print/thermal80", "Return Receipt"),
            ("/vellix/grns/1/print", "GRN number"),
            ("/vellix/grns/1/print/thermal80", "Supplier"),
            ("/vellix/till-sessions/1/print", "Till report"),
            ("/vellix/till-sessions/1/print/thermal80", "Download PDF"),
        ] {
            shows(app.get(path).acting_as(&admin).await, &[text]);
            app.get(path).acting_as(&nobody).await.assert_status(403);
        }
        app.get("/vellix/invoices/1/print/a3")
            .acting_as(&admin)
            .await
            .assert_status(404);
        app.get("/vellix/invoices/999999/print")
            .acting_as(&admin)
            .await
            .assert_status(404);
        app.get("/vellix/grns/999999/print")
            .acting_as(&admin)
            .await
            .assert_status(404);
        app.get("/vellix/invoices/1/print")
            .await
            .assert_status(302)
            .assert_header("location", "/vellix/app/login");

        let pdf = app.get("/vellix/till-sessions/1/pdf").acting_as(&admin).await;
        pdf.assert_ok();
        assert!(pdf.bytes().starts_with(b"%PDF"));

        Ok(())
    })
    .await
}

#[laravel::test]
async fn repair_notes_quotations_and_cheques_print() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let (admin, nobody) = (admin().await?, nobody().await?);
        run(
            "INSERT INTO repairs (tenant_id, repair_number, invoice_number, product_name, status_id, received_at, \
             branch_id, created_by) VALUES (1, 'REP-TEST-1', 'I2612000001', 'A test radio', \
             (SELECT id FROM statuses WHERE code = 'under_repair' LIMIT 1), NOW(), 1, 1)",
        )
        .await?;
        let repair = id("SELECT id FROM repairs WHERE repair_number = 'REP-TEST-1'").await?;
        run(
            "INSERT INTO quotations (tenant_id, quotation_number, branch_id, status, expires_at, subtotal, \
             net_total, created_by, created_at) VALUES (1, 'QT-TEST-1', 1, 'draft', NOW() - INTERVAL 1 DAY, \
             200, 200, 1, NOW())",
        )
        .await?;
        let quote = id("SELECT id FROM quotations WHERE quotation_number = 'QT-TEST-1'").await?;
        run(&format!(
            "INSERT INTO quotation_items (tenant_id, quotation_id, product_name, quantity, reference_price, \
             unit_price, line_total) VALUES (1, {quote}, 'A quoted thing', 2, 100, 100, 200)"
        ))
        .await?;
        run(
            "INSERT INTO cheque_accounts (tenant_id, bank_key, bank_name, account_number) \
             VALUES (1, 'boc', 'Bank of Ceylon', '000111222')",
        )
        .await?;
        let account = id("SELECT id FROM cheque_accounts WHERE account_number = '000111222'").await?;
        run(&format!(
            "INSERT INTO cheques (tenant_id, cheque_account_id, bank_key, bank_name, account_number, \
             cheque_number, cheque_date, payee, amount, amount_in_words) VALUES (1, {account}, 'boc', \
             'Bank of Ceylon', '000111222', '000456', CURDATE(), 'A Payee Ltd', 1500, 'One thousand')"
        ))
        .await?;
        let cheque = id("SELECT id FROM cheques WHERE cheque_number = '000456'").await?;

        for (path, texts) in [
            (
                format!("/vellix/repairs/{repair}/print"),
                vec!["REP-TEST-1", "A test radio"],
            ),
            (
                format!("/vellix/quotations/{quote}/print"),
                vec!["QT-TEST-1", "A quoted thing", "data:image/svg+xml;base64,"],
            ),
            (
                format!("/vellix/quotations/{quote}/print/thermal80"),
                vec!["A quoted thing"],
            ),
            (
                format!("/vellix/cheque-accounts/{account}/test-print"),
                vec!["Sample Payee - not a cheque"],
            ),
            (format!("/vellix/cheques/{cheque}/print"), vec!["A Payee Ltd", "000456"]),
        ] {
            app.get(&path).acting_as(&nobody).await.assert_status(403);
            shows(app.get(&path).acting_as(&admin).await, &texts);
        }
        let printed = id(&format!(
            "SELECT COUNT(*) FROM cheques WHERE id = {cheque} AND last_printed_at IS NOT NULL AND print_count = 1"
        ))
        .await?;
        assert_eq!(printed, 1, "printing a cheque notes that it was printed");

        Ok(())
    })
    .await
}

#[laravel::test]
async fn label_sheets_and_barcode_pictures() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let (admin, nobody) = (admin().await?, nobody().await?);
        let item = id("SELECT MIN(id) FROM grn_items WHERE grn_id = 1").await?;
        let product = id(&format!("SELECT product_id FROM grn_items WHERE id = {item}")).await?;
        run(&format!("UPDATE products SET label_price = NULL WHERE id = {product}")).await?;
        run(&format!(
            "INSERT INTO barcode_labels (tenant_id, uuid, code, product_id, branch_id, base_quantity) \
             VALUES (1, 'TESTLABEL1', 'LBL-TEST-1', {product}, 1, 1)"
        ))
        .await?;
        let label = id("SELECT id FROM barcode_labels WHERE code = 'LBL-TEST-1'").await?;

        for path in [
            format!("/vellix/barcode-labels/print?size=38x25&ids={label}&copies=2"),
            format!("/vellix/products/barcodes/print?size=a4&ids={product}"),
            format!("/vellix/grns/1/barcode/print?size=zebra_gt800_3up&ids={item}&quantity_mode=one"),
        ] {
            shows(app.get(&path).acting_as(&admin).await, &["<svg"]);
            app.get(&path).acting_as(&nobody).await.assert_status(403);
        }
        for path in [
            format!("/vellix/barcode-labels/print?size=1x1&ids={label}"),
            "/vellix/barcode-labels/print?size=38x25&ids=".to_owned(),
            format!("/vellix/products/barcodes/print?size=38x25&ids={product}&counts=0"),
            format!("/vellix/grns/1/barcode/print?size=38x25&ids={item}&quantity_mode=all"),
        ] {
            app.get(&path).acting_as(&admin).await.assert_status(404);
        }
        // The price typed in the print window becomes the product's label price.
        let path = format!("/vellix/grns/1/barcode/print?size=38x25&ids={item}&quantity_mode=one&label_prices=12.5");
        app.get(&path).acting_as(&admin).await.assert_ok();
        let kept = id(&format!(
            "SELECT COUNT(*) FROM products WHERE id = {product} AND label_price = 12.50"
        ))
        .await?;
        assert_eq!(kept, 1);

        let picture = format!("/vellix/products/{product}/barcode.svg");
        let svg = app.get(&picture).acting_as(&admin).await;
        svg.assert_ok();
        assert!(svg.text().contains("<svg"));
        for path in [
            format!("/vellix/products/{product}/barcode.png"),
            format!("/vellix/products/{product}/barcode.png?download=1&show_price=1&manual_price=99"),
            format!("/vellix/barcode-labels/{label}/barcode.png?size=100x50"),
        ] {
            let png = app.get(&path).acting_as(&admin).await;
            png.assert_ok();
            assert!(png.bytes().starts_with(b"\x89PNG"), "{path}");
        }
        let unknown = format!("/vellix/products/{product}/barcode.gif");
        app.get(&unknown).acting_as(&admin).await.assert_status(404);
        shows(app.get("/vellix/barcode/generate?code=R-100").await, &["<svg"]);
        app.get("/vellix/barcode/generate").await.assert_status(400);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_app_can_be_installed() -> laravel::Result<()> {
    on_demo_data(async |app| {
        for path in ["/vellix/manifest.webmanifest", "/admin/manifest.webmanifest"] {
            shows(app.get(path).await, &["\"start_url\""]);
        }
        shows(app.get("/.well-known/assetlinks.json").await, &["[]"]);
        app.get("/vellix/app-icon/icon-7.png").await.assert_status(404);

        Ok(())
    })
    .await
}
