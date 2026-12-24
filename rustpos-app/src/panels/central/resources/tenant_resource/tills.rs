//! `TillsRelationManager`: a business's tills.

use admin::prelude::*;
use laravel::db::{col, values};

use super::relations::{active_branches, audit, branch_name, owner_id, tenant_of};
use crate::models::User;
use crate::models::central::Tenant;
use crate::models::lookups::Status;
use crate::models::sales::{PosSession, Till};
use crate::services::document_number_service;
use crate::support::{shared, text};
use crate::tenancy::context;
use crate::tenancy::scope::Without;

const OPEN_SESSION: &str = "Close this till session before deleting the till.";

pub struct TillsRelationManager;

#[async_trait]
impl RelationManager for TillsRelationManager {
    fn relationship(&self) -> &'static str {
        "tills"
    }

    fn title(&self) -> &'static str {
        "Tills"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            TextInput::make("identifier")
                .label("Identifier")
                .disabled()
                .placeholder("Generated automatically")
                .helper_text("Assigned automatically when the till is created."),
            TextInput::make("name").required().max_length(100),
            Select::make("branch_id")
                .label("Branch")
                .options(|cx: Cx| async move { active_branches(owner_id(&cx)).await })
                .helper_text("Only active branches are listed.")
                .searchable(),
            Toggle::make("is_active").default(true),
        ])
        .columns(2))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("identifier").searchable().sortable(),
                TextColumn::make("name").searchable(),
                TextColumn::make("branch.name").label("Branch").placeholder("—"),
                IconColumn::make("is_active").boolean(),
            ])
            .filters([
                SelectFilter::make("branch_id")
                    .label("Branch")
                    .relationship("branch", "name")
                    .searchable()
                    .preload(),
                TernaryFilter::make("is_active").label("Active"),
            ])
            .default_sort("name")
            .header_actions([CreateAction::make()
                .mutate_data_using(|cx| async move {
                    let number = document_number_service::next("till");
                    let identifier = context::current().run_for_tenant(cx.record::<Tenant>(), number).await?;
                    let mut data = cx.data().clone();
                    data["identifier"] = identifier.into();

                    Ok(data)
                })
                .after(|cx| async move {
                    let till = cx.record::<Till>();
                    record(&till, "till.created").await?;

                    assign_to_branch_users(&till).await
                })])
            .record_actions([
                EditAction::make().after(|cx| async move { record(&cx.record::<Till>(), "till.updated").await }),
                DeleteAction::make()
                    .disabled_when(|cx: Cx| async move { has_open_session(&cx.record::<Till>()).await })
                    .tooltip(|cx: Cx| async move {
                        Ok(has_open_session(&cx.record::<Till>()).await?.then_some(OPEN_SESSION))
                    })
                    .before(|cx| async move {
                        if !has_open_session(&cx.record::<Till>()).await? {
                            return Ok(());
                        }
                        Notification::make()
                            .title("This till has an open session.")
                            .body("Close the till session before deleting the till.".to_owned())
                            .danger()
                            .send(&cx);

                        Err(cx.halt())
                    })
                    .after(|cx| async move { record(&cx.record::<Till>(), "till.deleted").await }),
            ]))
    }
}

async fn record(till: &Till, action: &str) -> laravel::Result<()> {
    let details = json!({
        "name": till.name,
        "identifier": till.identifier,
        "branch": branch_name(till.branch_id).await?,
    });

    audit(till.tenant_id, action, till, details).await
}

/// A till with an open session stays, and so does one whose business is gone.
async fn has_open_session(till: &Till) -> laravel::Result<bool> {
    let Some(tenant) = tenant_of(till.tenant_id).await? else {
        return Ok(true);
    };
    context::current()
        .run_for_tenant(tenant, async {
            let open = Status::scoped()
                .await?
                .filter(Status::in_context(Status::CTX_POS_SESSION))
                .filter(text::eq("statuses.code", Status::SESSION_OPEN)?)
                .pluck(Status::id)
                .await?;
            let any_branch = Without {
                branch: true,
                ..Without::default()
            };

            PosSession::scoped_without(any_branch)
                .await?
                .filter(PosSession::till_id.eq(till.id))
                .filter(PosSession::status_id.is_in(open))
                .exists()
                .await
        })
        .await
}

/// Gives the new till to the active users who can already work in its branch, so that it shows in
/// their till list and POS at once. A user who is restricted to other branches' tills is left alone.
async fn assign_to_branch_users(till: &Till) -> laravel::Result<()> {
    let (Some(tenant), Some(branch_id)) = (tenant_of(till.tenant_id).await?, till.branch_id) else {
        return Ok(());
    };
    context::current()
        .run_for_tenant(tenant, async {
            let users = User::scoped()
                .await?
                .filter(User::tenant_id.eq(till.tenant_id))
                .filter(User::status.eq(User::STATUS_ACTIVE))
                .get()
                .await?;
            for user in users {
                let tills = shared::table("user_till_access").filter(col("user_id").eq(user.id));
                if !user.is_full_admin().await? && !user.has_all_branch_access().await? {
                    let in_branch = shared::table("user_warehouse_access")
                        .filter(col("user_id").eq(user.id))
                        .filter(col("warehouse_id").eq(branch_id))
                        .exists()
                        .await?;
                    if !in_branch && tills.clone().exists().await? {
                        continue;
                    }
                }
                if !tills.filter(col("till_id").eq(till.id)).exists().await? {
                    shared::table("user_till_access")
                        .insert(values! { user_id: user.id, till_id: till.id })
                        .await?;
                }
            }

            Ok(())
        })
        .await
}
