//! `App\Filament\Resources\TillResource` and its pages. Tills are created from the master account,
//! so there is no create page here.

use admin::prelude::*;
use laravel::db::col;

use crate::models::Branch;
use crate::models::lookups::Status;
use crate::models::sales::{PosSession, Till};
use crate::panels::app::concerns::{changes, standard_record_url, standard_table_defaults, table_info_box};
use crate::panels::app::exports::TillExporter;
use crate::panels::app::support::selects;
use crate::services::audit_log;
use crate::support::{exceptions, php};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

pub struct TillResource;

#[async_trait]
impl Resource for TillResource {
    fn config(&self) -> Config {
        Config {
            model: Till::PHP_CLASS,
            slug: "tills",
            label: "till",
            plural_label: "tills",
            module: "pos",
            record_title: None,
            navigation: Some(Navigation {
                label: "Tills",
                icon: "heroicon-o-calculator",
                group: Some("Point of Sale"),
                sort: 10,
                ..Navigation::default()
            }),
            exporter: Some(&TillExporter),
        }
    }

    fn pages(&self) -> Vec<Route> {
        vec![
            route("index", "/", &ListTills),
            route("edit", "/{record}/edit", &EditTill),
        ]
    }

    // The `pos` module has no create, edit, delete or export of its own: `pos.access` does it all.

    async fn can_create(&self) -> laravel::Result<bool> {
        Ok(false)
    }

    async fn can_edit(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("access").await
    }

    async fn can_delete(&self, _record: &Record) -> laravel::Result<bool> {
        self.module_allows("access").await
    }

    async fn can_delete_any(&self) -> laravel::Result<bool> {
        self.module_allows("access").await
    }

    async fn can_export(&self) -> laravel::Result<bool> {
        self.module_allows("access").await
    }

    async fn query(&self) -> laravel::Result<Query> {
        accessible(Till::scoped().await?).await
    }

    async fn query_with_trashed(&self) -> laravel::Result<Query> {
        accessible(Till::with_trashed().await?).await
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([Section::make("Till")
            .description("A till is the registered cash register a cashier signs in to at the counter. Every sale, return and cash movement made there is recorded against it, so the day's takings can be balanced.")
            .schema([
                TextInput::make("identifier")
                    .label("Identifier")
                    .disabled()
                    .dehydrated_when(false)
                    .placeholder("Generated automatically")
                    .helper_text("A short code that identifies this till on receipts and in reports. Assigned automatically when the till is created."),
                TextInput::make("name").required().max_length(100),
                selects::relation_select("branch_id", "branch", "name")
                    .relationship_query::<Branch, _>(|_: Cx, query: Builder<Branch>| {
                        query.filter(Branch::is_active.eq(true))
                    })
                    .label("Branch")
                    .dehydrated()
                    .helper_text("The branch this till sits in. It defines which branch's stock and sales the till works with."),
                Toggle::make("is_active")
                    .default(true)
                    .helper_text("ON: cashiers can log in to this till. OFF: the till is closed — nobody can sign in to it until it is switched back on."),
            ])]))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(standard_table_defaults(Table::new())
            .record_url(|cx: Cx| async move { standard_record_url(&TillResource, &cx).await })
            .empty_state_heading("No tills yet")
            .empty_state_description("A till is where the cashier works.")
            .description(table_info_box("The cash registers at your branches. Search by identifier or name, filter by branch or active status, and click a row to edit or delete it. New tills are created from the master account — this screen shows the ones assigned to you and lets you rename, move or close them. Export the list if you need it elsewhere.")?)
            .columns([
                TextColumn::make("identifier").searchable().sortable(),
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("branch.name").placeholder("—"),
                IconColumn::make("is_active").boolean(),
            ])
            .default_sort_desc("is_active")
            .filters([
                Filter::make("identifier")
                    .schema([TextInput::make("value").label("Identifier")])
                    .query(|cx: Cx, query: Builder<Till>| async move {
                        let value = cx.data().at("value").filled_text();

                        Ok(match value.filter(|value| !php::empty(Some(value))) {
                            Some(value) => query.filter(col("identifier").like(format!("%{value}%"))),
                            None => query,
                        })
                    }),
                SelectFilter::make("branch_id").label("Branch").relationship("branch", "name"),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .record_actions([EditAction::make(), delete_action()]))
    }
}

/// A user with tills of their own sees those; one without any sees every till of their branches.
async fn accessible(query: Builder<Till>) -> laravel::Result<Query> {
    Ok(match context::current().accessible_till_ids().await? {
        Some(ids) if !ids.is_empty() => query.filter(Till::id.is_in(ids)).into(),
        _ => query.into(),
    })
}

async fn has_open_session(till_id: u64) -> laravel::Result<bool> {
    PosSession::scoped_without(Without {
        branch: true,
        ..Without::default()
    })
    .await?
    .filter(PosSession::till_id.eq(till_id))
    .filter(PosSession::in_status(Status::SESSION_OPEN, false).await?)
    .exists()
    .await
}

fn delete_action() -> Action {
    DeleteAction::make()
        .disabled_when(|cx: Cx| async move { has_open_session(cx.record::<Till>().id).await })
        .tooltip(|cx: Cx| async move {
            Ok(match has_open_session(cx.record::<Till>().id).await? {
                true => Value::from("Close this till session before deleting the till."),
                false => Value::Null,
            })
        })
        // PHP's `before` types its second argument with a class that the file doesn't import, so
        // calling it throws, and no till is ever deleted or audited.
        .before(|_: Cx| async {
            Err(exceptions::exception(
                "TypeError",
                "App\\Filament\\Resources\\TillResource::App\\Filament\\Resources\\{closure}(): Argument #2 ($action) must be of type App\\Filament\\Resources\\Action, Filament\\Actions\\DeleteAction given",
            ))
        })
}

struct ListTills;

#[async_trait]
impl Page for ListTills {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TillResource)
    }
}

struct EditTill;

#[async_trait]
impl Page for EditTill {
    fn kind(&self) -> PageKind {
        PageKind::EditRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TillResource)
    }

    async fn mutate_form_data_before_save(&self, cx: &Cx, data: Value) -> laravel::Result<Value> {
        if let Some(branch) = data["branch_id"].id() {
            laravel::abort_unless(context::current().can_access_branch(branch).await?, 403)?;
        }
        cx.keep("originalAttributes", only(&cx.record::<Till>()));

        Ok(data)
    }

    async fn after_save(&self, cx: &Cx) -> laravel::Result<()> {
        let till = cx.record::<Till>();
        let fields = ["identifier", "name", "branch_id", "is_active"];
        let (changed, changes) = changes(&cx.kept("originalAttributes"), &only(&till), &fields);
        let list = if changed.is_empty() {
            String::new()
        } else {
            format!(" — changed: {}", changed.join(", "))
        };
        let context = json!({
            "name": till.name,
            "changed": changed,
            "changes": changes,
            "description": format!("Updated till \"{}\"{list}.", till.name),
        });
        audit_log::record("till.updated", &*till, context).await?;

        Ok(())
    }
}

/// `$till->only(['identifier', 'name', 'branch_id', 'is_active'])`.
fn only(till: &Till) -> Value {
    json!({
        "identifier": till.identifier,
        "name": till.name,
        "branch_id": till.branch_id,
        "is_active": till.is_active,
    })
}
