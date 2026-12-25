//! The lists under a business's settings in Master Control: its roles, branches, tills, card
//! machines, payment methods and audit trail. `TenantResource`'s relation managers.

use laravel::db::{self, col};
use laravel::testing::prelude::*;
use serde_json::{Map, Value, json};

use app::models::central::{CentralAdmin, Tenant};
use app::models::sales::{CardMachine, Till};
use app::models::{AuditLog, Branch, Role};
use app::support::shared;
use app::tenancy::Scoped;

use crate::browser::{Page, in_row, on_demo_data, other_tenant};
use crate::central_login::operator;

async fn business(slug: &str) -> laravel::Result<Tenant> {
    Tenant::unscoped().filter(Tenant::slug.eq(slug)).first_or_fail().await
}

/// The list with that title, as the browser has it once it asked for it.
async fn list<'a>(app: &'a Application, operator: &'a CentralAdmin, tenant: &Tenant, title: &str) -> Page<'a> {
    let url = format!("/admin/tenants/{}/edit", tenant.id);
    let page = Page::open(app, operator, &url).await;
    let key = page.screen["view"]["relationManagers"]["items"]
        .as_array()
        .expect("the page has lists")
        .iter()
        .find(|item| item["label"] == title)
        .and_then(|item| item["key"].as_str())
        .unwrap_or_else(|| panic!("no list [{title}]"))
        .to_owned();
    let mut page = Page::open(app, operator, &format!("{url}?relation={key}")).await;
    page.screen = page.screen["view"]["relationManagers"]["content"][0]["screen"].clone();
    page.send(json!({}), json!([])).await;

    page
}

fn table<'a>(page: &'a Page<'_>) -> &'a Value {
    &page.screen["view"]["content"][0]["table"]
}

fn rows<'a>(page: &'a Page<'_>) -> &'a [Value] {
    table(page)["rows"].as_array().expect("the table has rows")
}

/// A column's text in each row.
fn texts(page: &Page<'_>, column: &str) -> Vec<String> {
    let index = table(page)["columns"]
        .as_array()
        .and_then(|columns| columns.iter().position(|known| known["name"] == column))
        .unwrap_or_else(|| panic!("no column [{column}]"));

    rows(page)
        .iter()
        .map(|row| {
            row["cells"][index]["items"][0]["text"]
                .as_str()
                .unwrap_or_default()
                .to_owned()
        })
        .collect()
}

/// The actions that a row shows, by name.
fn actions_of<'a>(page: &'a Page<'_>, key: u64) -> Vec<&'a Value> {
    let row = rows(page)
        .iter()
        .find(|row| row["key"].as_str() == Some(&key.to_string()))
        .unwrap_or_else(|| panic!("no row [{key}]"));

    row["actions"].as_array().expect("a row has actions").iter().collect()
}

fn names(actions: &[&Value]) -> Vec<String> {
    actions
        .iter()
        .map(|action| action["name"].as_str().unwrap_or_default().to_owned())
        .collect()
}

async fn open_create(page: &mut Page<'_>) {
    page.call("mountAction", json!(["create", {}, { "table": true }])).await;
}

/// Types into the open modal and submits it.
async fn submit(page: &mut Page<'_>, data: Value) {
    let updates: Map<String, Value> = data
        .as_object()
        .expect("the data is by field")
        .iter()
        .map(|(name, value)| (format!("mountedActions.0.data.{name}"), value.clone()))
        .collect();
    page.send(
        updates.into(),
        json!([{ "method": "callMountedAction", "arguments": [] }]),
    )
    .await;
}

fn titles<'a>(page: &'a Page<'_>) -> Vec<&'a str> {
    page.screen["effects"]["notifications"]
        .as_array()
        .map(|all| all.iter().filter_map(|one| one["title"].as_str()).collect())
        .unwrap_or_default()
}

/// The newest entry of that action: what it recorded, its sentence, and who did it.
async fn audit(tenant: &Tenant, action: &str) -> laravel::Result<(Value, String, Option<u64>)> {
    let entry = AuditLog::unscoped()
        .filter(AuditLog::tenant_id.eq(tenant.id))
        .filter(AuditLog::action.eq(action))
        .order_by(AuditLog::id.desc())
        .first_or_fail()
        .await?;

    Ok((
        json!(entry.context),
        entry.description.clone().unwrap_or_default(),
        entry.actor_id,
    ))
}

async fn insert(table: &str, values: db::Values) -> laravel::Result<u64> {
    let id = shared::table(table).insert_get_id(values, "id").await?;

    Ok(u64::try_from(id).expect("an id"))
}

async fn id_of(table: &str, column: &str, value: &str) -> laravel::Result<u64> {
    let id: Option<u64> = shared::table(table).filter(col(column).eq(value)).value("id").await?;

    Ok(id.unwrap_or_else(|| panic!("no {table} row [{value}]")))
}

#[laravel::test]
async fn every_list_keeps_to_its_business() -> laravel::Result<()> {
    on_demo_data(async |app| {
        other_tenant().await?;
        let operator = operator().await?;
        let (vellix, other) = (business("vellix").await?, business("other").await?);
        let theirs = insert("warehouses", db::values! { tenant_id: other.id, name: "Their Branch" }).await?;
        let closed = insert(
            "warehouses",
            db::values! { tenant_id: other.id, name: "Their Closed Branch", deleted_at: "2026-01-01 00:00:00" },
        )
        .await?;
        insert(
            "users",
            db::values! { tenant_id: other.id, name: "Their Cashier", email: "cashier@theirs.test", password: "x" },
        )
        .await?;
        insert("roles", db::values! { tenant_id: other.id, name: "Their Role" }).await?;
        insert(
            "tills",
            db::values! { tenant_id: other.id, identifier: "THEIRS-1", name: "Their Till" },
        )
        .await?;
        insert(
            "card_machines",
            db::values! { tenant_id: other.id, identifier: "THEIRS-2", name: "Their Machine" },
        )
        .await?;
        let method = insert(
            "payment_methods",
            db::values! { tenant_id: other.id, code: "theirs", name: "Their Method" },
        )
        .await?;
        insert(
            "audit_logs",
            db::values! { tenant_id: other.id, action: "their.action", context: "[]" },
        )
        .await?;

        let page = Page::open(app, &operator, &format!("/admin/tenants/{}/edit", vellix.id)).await;
        let labels: Vec<&Value> = page.screen["view"]["relationManagers"]["items"]
            .as_array()
            .expect("the page has lists")
            .iter()
            .map(|item| &item["label"])
            .collect();
        let expected = [
            "Users",
            "Roles",
            "Branches",
            "Tills",
            "Card Machines",
            "Payment Methods",
            "Audit Logs",
        ];
        assert_eq!(labels, expected.map(|label| json!(label)).iter().collect::<Vec<_>>());

        for title in expected {
            let page = list(app, &operator, &vellix, title).await;
            let shown = table(&page)["rows"].to_string();
            assert!(!shown.contains("Their") && !shown.contains("their"), "{title}: {shown}");
        }

        // With deleted rows asked for, the other business's stay out of reach too.
        let mut branches = list(app, &operator, &vellix, "Branches").await;
        branches
            .send(json!({ "tableFilters.trashed.value": true }), json!([]))
            .await;
        assert!(!table(&branches)["rows"].to_string().contains("Their"));
        assert_eq!(rows(&branches).len(), 3);
        branches.confirm(in_row("restore", closed)).await;
        branches.confirm(in_row("delete", theirs)).await;
        branches.call("mountAction", in_row("edit", theirs)).await;
        assert_eq!(branches.state()["mountedActions"], json!([]));
        let deleted: Vec<String> = shared::table("warehouses")
            .filter(col("tenant_id").eq(other.id))
            .filter(col("deleted_at").is_not_null())
            .pluck("name")
            .await?;
        assert_eq!(deleted, ["Their Closed Branch"]);

        let mut methods = list(app, &operator, &vellix, "Payment Methods").await;
        methods
            .call(
                "updateTableColumnState",
                json!(["is_active", method.to_string(), false]),
            )
            .await;
        let active: Option<bool> = shared::table("payment_methods")
            .filter(col("id").eq(method))
            .value("is_active")
            .await?;
        assert_eq!(active, Some(true));

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_new_branch_comes_with_its_main_till() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let mut page = list(app, &operator, &vellix, "Branches").await;
        assert_eq!(
            texts(&page, "name"),
            ["Colombo City Store", "Galle Branch", "Kandy Branch"]
        );
        assert_eq!(texts(&page, "tills_count"), ["2", "2", "2"]);

        // The first branch has the business's own id, which the check for a new row must not skip.
        let first = id_of("warehouses", "name", "Colombo City Store").await?;
        assert_eq!(first, vellix.id);
        open_create(&mut page).await;
        submit(
            &mut page,
            json!({ "name": "Colombo City Store", "address": "1 Main Street" }),
        )
        .await;
        assert_eq!(
            page.screen["errors"]["mountedActions.0.data.name"],
            json!(["The name has already been taken."])
        );

        submit(&mut page, json!({ "name": "Probe Branch", "city": "Matara" })).await;
        assert_eq!(page.screen["errors"], json!({}));
        assert_eq!(titles(&page), ["Created"]);

        let branch = Branch::unscoped()
            .filter(Branch::name.eq("Probe Branch"))
            .first_or_fail()
            .await?;
        assert_eq!(
            (branch.tenant_id, branch.is_active, branch.created_by),
            (vellix.id, true, None)
        );
        let till = Till::unscoped()
            .filter(Till::branch_id.eq(branch.id))
            .first_or_fail()
            .await?;
        assert_eq!(
            (till.name.as_str(), till.tenant_id),
            ("Probe Branch Main Till", vellix.id)
        );
        assert!(till.identifier.starts_with("TILL-"), "{}", till.identifier);
        // Only a till made on the Tills list is handed to users.
        let holders = shared::table("user_till_access")
            .filter(col("till_id").eq(till.id))
            .count()
            .await?;
        assert_eq!(holders, 0);
        let (details, sentence, actor) = audit(&vellix, "branch.created").await?;
        assert_eq!(
            details,
            json!({ "name": "Probe Branch", "phone": null, "city": "Matara", "central_admin": "admin@vellix.com" })
        );
        assert_eq!(actor, None);
        assert!(!sentence.is_empty());
        let (details, ..) = audit(&vellix, "till.created").await?;
        assert_eq!(details["branch"], "Probe Branch");
        assert_eq!(details["identifier"], till.identifier);

        page.call("mountAction", in_row("edit", branch.id)).await;
        assert!(
            !page.screen["view"]["modals"][0]["form"]
                .to_string()
                .contains("create_main_till")
        );
        submit(&mut page, json!({ "city": "Galle", "address": "2 Main Street" })).await;
        assert_eq!(titles(&page), ["Saved"]);
        assert_eq!(audit(&vellix, "branch.updated").await?.0["city"], "Galle");

        page.confirm(in_row("delete", branch.id)).await;
        assert_eq!(titles(&page), ["Deleted"]);
        assert_eq!(audit(&vellix, "branch.deleted").await?.0["name"], "Probe Branch");
        assert!(!texts(&page, "name").contains(&"Probe Branch".to_owned()));

        page.send(json!({ "tableFilters.trashed.value": false }), json!([]))
            .await;
        assert_eq!(texts(&page, "name"), ["Probe Branch"]);
        assert_eq!(names(&actions_of(&page, branch.id)), ["edit", "restore"]);
        page.confirm(in_row("restore", branch.id)).await;
        assert_eq!(titles(&page), ["Restored"]);
        audit(&vellix, "branch.restored").await?;
        let restored = Branch::unscoped()
            .filter(Branch::id.eq(branch.id))
            .first_or_fail()
            .await?;
        assert_eq!(restored.deleted_at, None);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_new_till_goes_to_the_branch_users_and_an_open_one_stays() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let branch = id_of("warehouses", "name", "Kandy Branch").await?;
        // Restricted to another branch's till, so a new till here isn't theirs.
        let elsewhere = id_of("users", "email", "nimal.perera@vellix.lk").await?;
        let galle = id_of("tills", "identifier", "GAL-TILL-01").await?;
        shared::table("user_till_access")
            .insert(db::values! { user_id: elsewhere, till_id: galle })
            .await?;

        let mut page = list(app, &operator, &vellix, "Tills").await;
        open_create(&mut page).await;
        submit(&mut page, json!({ "name": "Back Counter", "branch_id": branch })).await;
        assert_eq!(page.screen["errors"], json!({}));
        let till = Till::unscoped()
            .filter(Till::name.eq("Back Counter"))
            .first_or_fail()
            .await?;
        assert_eq!((till.tenant_id, till.branch_id), (vellix.id, Some(branch)));
        assert!(till.identifier.starts_with("TILL-"), "{}", till.identifier);
        let holders: Vec<u64> = shared::table("user_till_access")
            .filter(col("till_id").eq(till.id))
            .pluck("user_id")
            .await?;
        let manager = id_of("users", "email", "kandy.branch.manager@vellix.lk").await?;
        assert!(
            holders.contains(&manager) && !holders.contains(&elsewhere),
            "{holders:?}"
        );
        assert_eq!(audit(&vellix, "till.created").await?.0["branch"], "Kandy Branch");

        let open: Option<u64> = shared::table("statuses")
            .filter(col("tenant_id").eq(vellix.id))
            .filter(col("context").eq("pos_session"))
            .filter(col("code").eq("open"))
            .value("id")
            .await?;
        insert(
            "pos_sessions",
            db::values! {
                tenant_id: vellix.id, branch_id: branch, till_id: till.id,
                status_id: open.expect("the status"), opened_at: "2026-01-01 08:00:00"
            },
        )
        .await?;
        let mut page = list(app, &operator, &vellix, "Tills").await;
        page.send(json!({ "tableSearch": "Back Counter" }), json!([])).await;
        let actions = actions_of(&page, till.id);
        let delete = actions
            .iter()
            .find(|action| action["name"] == "delete")
            .expect("the action shows");
        assert_eq!(delete["disabled"], true);
        assert_eq!(delete["tooltip"], "Close this till session before deleting the till.");
        page.confirm(in_row("delete", till.id)).await;
        let kept = Till::unscoped().filter(Till::id.eq(till.id)).first_or_fail().await?;
        assert_eq!(kept.deleted_at, None);

        shared::table("pos_sessions")
            .filter(col("till_id").eq(till.id))
            .delete()
            .await?;
        page.confirm(in_row("delete", till.id)).await;
        assert_eq!(titles(&page), ["Deleted"]);
        assert_eq!(audit(&vellix, "till.deleted").await?.0["identifier"], till.identifier);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_card_machine_with_money_on_it_stays() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let branch = id_of("warehouses", "name", "Kandy Branch").await?;
        let mut page = list(app, &operator, &vellix, "Card Machines").await;
        open_create(&mut page).await;
        submit(&mut page, json!({ "name": "Front", "provider": "Sampath" })).await;
        assert_eq!(
            page.screen["errors"]["mountedActions.0.data.branch_id"],
            json!(["The branch field is required."])
        );
        submit(&mut page, json!({ "branch_id": branch })).await;
        assert_eq!(page.screen["errors"], json!({}));
        let machine = CardMachine::unscoped()
            .filter(CardMachine::name.eq("Front"))
            .first_or_fail()
            .await?;
        assert_eq!((machine.tenant_id, machine.branch_id), (Some(vellix.id), Some(branch)));
        assert!(machine.identifier.starts_with("CM-"), "{}", machine.identifier);
        assert_eq!(
            audit(&vellix, "card_machine.created").await?.0["description"],
            "Created card machine \"Front\"."
        );
        assert_eq!(texts(&page, "last_settled_at"), [""]);

        for (kind, source, amount) in [("in", "sale", "150.00"), ("out", "refund", "50.00")] {
            insert(
                "card_machine_movements",
                db::values! {
                    tenant_id: vellix.id, card_machine_id: machine.id, r#type: kind, source: source,
                    amount: amount, created_at: "2026-01-01 08:00:00"
                },
            )
            .await?;
        }
        page.call("sortTable", json!(["expected_balance"])).await;
        page.call("sortTable", json!(["last_settled_at"])).await;
        assert_eq!(texts(&page, "expected_balance"), ["LKR\u{a0}100.00"]);
        page.confirm(in_row("delete", machine.id)).await;
        assert_eq!(titles(&page), ["This card machine still has an expected balance."]);

        shared::table("card_machine_movements")
            .filter(col("card_machine_id").eq(machine.id))
            .delete()
            .await?;
        page.call("unmountAction", json!([true])).await;
        page.confirm(in_row("delete", machine.id)).await;
        assert_eq!(titles(&page), ["Deleted"]);
        audit(&vellix, "card_machine.deleted").await?;
        assert!(rows(&page).is_empty());

        Ok(())
    })
    .await
}

#[laravel::test]
async fn payment_methods_are_added_switched_and_removed() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let cash = id_of("payment_methods", "code", "cash").await?;
        let mut page = list(app, &operator, &vellix, "Payment Methods").await;
        let codes = texts(&page, "code");
        assert!(codes.contains(&"cash".to_owned()), "{codes:?}");
        assert!(!codes.iter().any(|code| code == "credit" || code == "other"), "{codes:?}");
        assert_eq!(names(&actions_of(&page, cash)), ["edit"]);

        open_create(&mut page).await;
        let field = page.state()["mountedActions"][0]["data"]["fields"]
            .as_object()
            .and_then(|rows| rows.keys().next().cloned())
            .expect("the form starts with an empty field");
        submit(&mut page, json!({ "name": "Cash again", "code": "cash" })).await;
        let errors = &page.screen["errors"];
        assert_eq!(
            errors["mountedActions.0.data.code"],
            json!([
                "The code has already been taken.",
                "That code is reserved for a built-in payment method."
            ])
        );
        submit(
            &mut page,
            json!({
                "name": "Voucher Pay", "code": "voucher_pay",
                format!("fields.{field}.key"): "ref",
                format!("fields.{field}.label"): "Reference",
            }),
        )
        .await;
        assert_eq!(page.screen["errors"], json!({}));
        let id = id_of("payment_methods", "code", "voucher_pay").await?;
        let (fields, active, auto): (Value, bool, bool) = {
            let row = shared::table("payment_methods").filter(col("id").eq(id));
            let fields: Option<String> = row.clone().value(db::raw!("CAST(fields AS CHAR)")).await?;
            let active: Option<bool> = row.clone().value("is_active").await?;
            let auto: Option<bool> = row.value("auto_approve").await?;
            (
                serde_json::from_str(&fields.expect("it has fields")).expect("JSON"),
                active.expect("a switch"),
                auto.expect("a switch"),
            )
        };
        assert_eq!(
            fields,
            json!([{ "key": "ref", "type": "text", "label": "Reference", "required": false }])
        );
        assert!(active && !auto);
        assert_eq!(audit(&vellix, "payment_method.created").await?.0["code"], "voucher_pay");

        page.call("updateTableColumnState", json!(["is_active", id.to_string(), false]))
            .await;
        let (details, ..) = audit(&vellix, "payment_method.toggled").await?;
        assert_eq!(
            details,
            json!({ "name": "Voucher Pay", "code": "voucher_pay", "is_active": "false", "central_admin": "admin@vellix.com" })
        );

        page.call("mountAction", in_row("edit", id)).await;
        submit(&mut page, json!({ "name": "Voucher" })).await;
        assert_eq!(page.screen["errors"], json!({}));
        assert_eq!(audit(&vellix, "payment_method.updated").await?.0["name"], "Voucher");

        let status: Option<u64> = shared::table("statuses")
            .filter(col("tenant_id").eq(vellix.id))
            .value("id")
            .await?;
        let sale = insert(
            "transactions",
            db::values! {
                tenant_id: vellix.id, transaction_number: "PROBE-1", payment_method_id: id,
                status_id: status.expect("a status"), amount: "1.00"
            },
        )
        .await?;
        page.confirm(in_row("delete", id)).await;
        assert_eq!(titles(&page), ["Cannot delete: this method has recorded transactions."]);

        shared::table("transactions").filter(col("id").eq(sale)).delete().await?;
        page.call("unmountAction", json!([true])).await;
        page.confirm(in_row("delete", id)).await;
        assert_eq!(titles(&page), ["Payment method deleted.", "Deleted"]);
        audit(&vellix, "payment_method.deleted").await?;
        let left = shared::table("payment_methods")
            .filter(col("id").eq(id))
            .count()
            .await?;
        assert_eq!(left, 0);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn roles_are_managed_for_the_business() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let mut page = list(app, &operator, &vellix, "Roles").await;
        let manager = id_of("roles", "name", "Manager").await?;
        let full = id_of("roles", "name", "Full Administrator").await?;
        assert_eq!(names(&actions_of(&page, manager)), ["edit", "toggleActive", "delete"]);
        assert_eq!(names(&actions_of(&page, full)), ["edit", "delete"]);

        open_create(&mut page).await;
        assert_eq!(
            page.screen["view"]["modals"][0]["heading"],
            format!("Create role for {}", vellix.name)
        );
        let picked = json!(["isms_invoices.view", "isms_invoices.create"]);
        submit(&mut page, json!({ "name": "Probe role", "permissions": picked })).await;
        assert_eq!(page.screen["errors"], json!({}));
        assert_eq!(titles(&page), ["Role created."]);
        let role = Role::unscoped()
            .filter(Role::name.eq("Probe role"))
            .first_or_fail()
            .await?;
        assert_eq!(
            (role.tenant_id, role.is_active, role.is_system),
            (vellix.id, true, false)
        );
        let (details, ..) = audit(&vellix, "role.created").await?;
        assert_eq!(details["permissions_count"], 2);
        assert_eq!(details["via"], "master_control");
        page.send(json!({ "tableSearch": "Probe role" }), json!([])).await;
        assert_eq!(texts(&page, "permissions_count"), ["2"]);

        // As in PHP, only the permissions are filled in: saving without retyping the rest turns
        // the role off.
        page.call("mountAction", in_row("edit", role.id)).await;
        let data = &page.state()["mountedActions"][0]["data"];
        assert_eq!((&data["name"], &data["is_active"]), (&Value::Null, &json!(false)));
        submit(
            &mut page,
            json!({ "name": "Probe role", "permissions": ["isms_invoices.view"] }),
        )
        .await;
        assert_eq!(titles(&page), ["Role updated."]);
        let (details, ..) = audit(&vellix, "role.updated").await?;
        assert_eq!(
            details,
            json!({ "added": [], "removed": ["isms_invoices.create"], "via": "master_control" })
        );
        let saved = Role::unscoped().filter(Role::id.eq(role.id)).first_or_fail().await?;
        assert!(!saved.is_active);

        page.confirm(in_row("toggleActive", role.id)).await;
        assert_eq!(titles(&page), ["Role activated."]);
        assert_eq!(audit(&vellix, "role.toggled_active").await?.0["is_active"], true);

        page.confirm(in_row("duplicate", role.id)).await;
        assert_eq!(titles(&page), ["Role duplicated as \"Copy of Probe role\"."]);
        page.confirm(in_row("duplicate", role.id)).await;
        assert_eq!(titles(&page), ["Role duplicated as \"Copy of Probe role (2)\"."]);
        let copy = id_of("roles", "name", "Copy of Probe role").await?;
        let granted = shared::table("role_permissions")
            .filter(col("role_id").eq(copy))
            .count()
            .await?;
        assert_eq!(granted, 1);
        assert_eq!(audit(&vellix, "role.duplicated").await?.0["source_role_id"], role.id);

        let member = id_of("users", "email", "nimal.perera@vellix.lk").await?;
        shared::table("user_roles")
            .insert(db::values! { user_id: member, role_id: role.id })
            .await?;
        page.confirm(in_row("delete", role.id)).await;
        assert_eq!(titles(&page), ["Cannot delete: role still has members assigned."]);
        shared::table("user_roles")
            .filter(col("role_id").eq(role.id))
            .delete()
            .await?;
        page.confirm(in_row("delete", role.id)).await;
        assert_eq!(titles(&page), ["Role deleted."]);
        audit(&vellix, "role.deleted").await?;
        let left = Role::unscoped().filter(Role::id.eq(role.id)).first_or_fail().await?;
        assert!(left.deleted_at.is_some());

        page.send(json!({ "tableSearch": "Manager" }), json!([])).await;
        page.confirm(in_row("delete", manager)).await;
        assert_eq!(titles(&page), ["A system role cannot be deleted."]);

        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_audit_trail_is_listed_and_read() -> laravel::Result<()> {
    on_demo_data(async |app| {
        let operator = operator().await?;
        let vellix = business("vellix").await?;
        let entry = insert(
            "audit_logs",
            db::values! {
                tenant_id: vellix.id, action: "probe.entry", description: "A probe entry.",
                context: "{\"note\":\"seen\"}", created_at: "2037-03-01 10:00:00"
            },
        )
        .await?;

        let mut page = list(app, &operator, &vellix, "Audit Logs").await;
        assert_eq!(table(&page)["pagination"]["perPage"], 50);
        assert_eq!(rows(&page)[0]["key"], entry.to_string());
        assert_eq!(texts(&page, "description")[0], "A probe entry.");
        assert_eq!(texts(&page, "actor.name")[0], "");

        page.send(
            json!({ "tableFilters.created_at.from": "2037-03-01", "tableFilters.created_at.to": "2037-03-01" }),
            json!([]),
        )
        .await;
        assert_eq!(rows(&page).len(), 1);
        page.call("mountAction", in_row("view", entry)).await;
        let modal = page.screen["view"]["modals"][0].to_string();
        assert!(
            modal.contains("Context") && modal.contains("note") && modal.contains("seen"),
            "{modal}"
        );
        page.call("unmountAction", json!([true])).await;
        page.send(
            json!({ "tableFilters.created_at.from": "2037-03-02", "tableFilters.created_at.to": null }),
            json!([]),
        )
        .await;
        assert!(rows(&page).is_empty());

        Ok(())
    })
    .await
}
