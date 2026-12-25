//! The parts of the returns pages that a scenario can't press: what the list's filters leave, and
//! the "New customer" dialog inside the page. The expected texts and rows are PHP's.

use laravel::db;
use serde_json::{Value, json};

use app::support::shared;

use crate::browser::{Page, admin, on_demo_data};

const LIST: &str = "/vellix/app/returns";
const CREATE: &str = "/vellix/app/returns/create";

async fn text(sql: &str) -> laravel::Result<Option<String>> {
    Ok(shared::connection()?
        .query(db::AssertSqlSafe(sql.to_owned()))
        .scalar()
        .await?)
}

/// How many returns the list has, and the first page of them.
fn listed(page: &Page<'_>) -> (u64, Vec<u64>) {
    let table = &page.screen["view"]["content"][0]["table"];
    let rows = table["rows"].as_array().expect("the table has rows");
    let keys = rows
        .iter()
        .map(|row| row["key"].as_str().and_then(|key| key.parse().ok()).expect("a key"));
    let shown: Vec<u64> = keys.collect();

    (
        table["pagination"]["total"].as_u64().unwrap_or(shown.len() as u64),
        shown,
    )
}

#[laravel::test]
async fn the_filters_leave_the_returns_that_php_leaves() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let user = admin().await?;
        let newest = [55, 56, 44, 52, 30, 28, 6, 53, 21, 46];
        let cases: Vec<(Value, u64, Vec<u64>)> = vec![
            (json!({ "status.value": "credited" }), 41, newest.to_vec()),
            (json!({ "status.value": "draft" }), 0, vec![]),
            (json!({ "rep.value": "1" }), 41, newest.to_vec()),
            (json!({ "rep.value": "2" }), 0, vec![]),
            (json!({ "till_id.value": "1" }), 2, vec![1, 33]),
            (json!({ "till_id.value": "3" }), 0, vec![]),
            (json!({ "customer_id.value": "23" }), 4, vec![46, 33, 20, 47]),
            (
                json!({ "branch_id.value": "1" }),
                16,
                vec![56, 44, 52, 21, 46, 42, 8, 1, 37, 17],
            ),
            (json!({ "refund_method_id.value": "1" }), 1, vec![56]),
            (json!({ "created_at.from": "2026-12-01" }), 10, newest.to_vec()),
            (
                json!({ "created_at.to": "2026-11-30" }),
                31,
                vec![19, 24, 42, 39, 50, 45, 13, 8, 2, 43],
            ),
            (
                json!({ "created_at.from": "2026-12-19", "created_at.to": "2026-12-19" }),
                2,
                vec![52, 30],
            ),
        ];
        for (filters, total, rows) in cases {
            let updates: serde_json::Map<_, _> = filters
                .as_object()
                .expect("the filters by path")
                .iter()
                .map(|(path, value)| (format!("tableFilters.{path}"), value.clone()))
                .collect();
            let mut page = Page::open(app, &user, LIST).await;
            page.send(updates.into(), json!([])).await;

            assert_eq!(listed(&page), (total, rows), "{filters}");
        }

        let mut page = Page::open(app, &user, LIST).await;
        page.send(json!({ "tableSearch": "e" }), json!([])).await;
        assert_eq!(listed(&page), (29, vec![44, 52, 30, 28, 6, 53, 21, 46, 24, 50]));

        let mut page = Page::open(app, &user, LIST).await;
        page.call("sortTable", json!(["total"])).await;
        assert_eq!(listed(&page).1, [33, 27, 44, 42, 35, 53, 46, 13, 25, 34]);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_customer_is_made_without_leaving_the_return() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let user = admin().await?;
        let mut dialog = Page::open(app, &user, CREATE)
            .await
            .into_embedded("quick-customer-create")
            .await;

        dialog.call("createCustomer", json!([])).await;
        assert_eq!(
            dialog.screen["errors"],
            json!({
                "business_name": ["The business name field is required."],
                "phone": ["The phone field is required."],
            })
        );

        let wrong = json!({
            "business_name": "n".repeat(201),
            "phone": "0".repeat(60),
            "nic": "1".repeat(21),
            "email": "nope",
            "city_id": "999999",
            "credit_limit": "-1",
        });
        let create = json!([{ "method": "createCustomer", "arguments": [] }]);
        dialog.send(wrong, create.clone()).await;
        assert_eq!(
            dialog.screen["errors"],
            json!({
                "business_name": ["The business name field must not be greater than 200 characters."],
                "phone": ["The phone field must not be greater than 40 characters."],
                "nic": ["The nic field must not be greater than 20 characters."],
                "email": ["The email field must be a valid email address."],
                "city_id": ["The selected city id is invalid."],
                "credit_limit": ["The credit limit field must be at least 0."],
            })
        );

        dialog.send(json!({ "citySearch": " gal" }), json!([])).await;
        let html = dialog.screen["view"]["html"].as_str().expect("the dialog's view");
        let mut from = 0;
        for city in ["Galewela", "Galle", "Kegalle", "Kurunegala", "Monaragala", "Tangalle"] {
            let at = html[from..].find(&format!(">{city}<")).expect("the cities by name");
            from += at;
        }

        let right = json!({
            "business_name": "  Quick Customer ",
            "phone": " 0770001112 ",
            "nic": "",
            "email": "quick@example.test",
            "city_id": "42",
            "credit_limit": "1500.555",
        });
        dialog.send(right, create.clone()).await;
        assert_eq!(dialog.screen["errors"], json!({}));
        assert_eq!(dialog.notification()["title"], "Customer created successfully");
        let saved = text(
            "SELECT CONCAT_WS('|', business_name, phone, COALESCE(nic, '-'), email, city_id, is_active, allow_credit, \
             credit_limit, created_by) FROM customers WHERE phone = '0770001112'",
        );
        assert_eq!(
            saved.await?.as_deref(),
            Some("Quick Customer|0770001112|-|quick@example.test|42|1|1|1500.56|1")
        );
        let id: Option<u64> = shared::connection()?
            .query("SELECT id FROM customers WHERE phone = '0770001112'")
            .scalar()
            .await?;
        let customer = json!({ "id": id, "business_name": "Quick Customer", "phone": "0770001112", "nic": null });
        assert_eq!(
            dialog.screen["effects"]["dispatches"],
            json!([
                { "name": "return-customer-created", "params": { "customer": customer } },
                { "name": "quick-customer-saved", "params": {} },
            ])
        );
        assert_eq!(dialog.state()["phone"], "");
        assert_eq!(dialog.state()["allow_credit"], true);

        // Without credit, no limit is kept.
        let cash_only = json!({
            "business_name": "Cash Only", "phone": "0770001113", "allow_credit": false, "credit_limit": "900",
        });
        dialog.send(cash_only, create).await;
        let saved = text("SELECT CONCAT_WS('|', allow_credit, credit_limit) FROM customers WHERE phone = '0770001113'");
        assert_eq!(saved.await?.as_deref(), Some("0|0.00"));

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_dialog_is_gone_where_only_walk_ins_buy() -> laravel::Result<()> {
    on_demo_data(async |app| {
        shared::connection()?
            .query("UPDATE tenant_settings SET pos_walkin_only = 1 WHERE tenant_id = 1")
            .update()
            .await?;
        let user = admin().await?;
        let page = Page::open(app, &user, CREATE).await;

        assert_eq!(page.screen["view"].get("embedded"), None);
        assert!(!page.screen["view"]["html"].to_string().contains("data-embedded"));

        Ok(())
    })
    .await
}
