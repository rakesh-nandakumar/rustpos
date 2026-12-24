//! `BranchesRelationManager`: a business's branches. Deleting one is a soft delete, so what is
//! already stamped with it keeps showing it.

use admin::prelude::*;

use super::relations::{audit, owner_id, tenant_of};
use crate::models::Branch;
use crate::models::sales::Till;
use crate::services::tenants::administration::operator_email;
use crate::services::{audit_log, document_number_service};
use crate::tenancy::context;
use crate::tenancy::soft_deletes::SoftDeletes;

pub struct BranchesRelationManager;

#[async_trait]
impl RelationManager for BranchesRelationManager {
    fn relationship(&self) -> &'static str {
        "branches"
    }

    fn title(&self) -> &'static str {
        "Branches"
    }

    fn record_title(&self) -> Option<&'static str> {
        Some("name")
    }

    async fn form(&self, _cx: &Cx) -> laravel::Result<Schema> {
        Ok(Schema::components([
            TextInput::make("name")
                .required()
                .max_length(150)
                .unique(Unique::on::<Branch>().filter(|cx| async move { Ok(Branch::tenant_id.eq(owner_id(&cx))) })),
            TextInput::make("phone").max_length(30),
            TextInput::make("email").email().max_length(150),
            // The address is on the letterhead of what the branch prints.
            TextInput::make("address").required().max_length(300),
            TextInput::make("city").max_length(100),
            TextInput::make("country").max_length(100),
            Toggle::make("is_active").default(true),
            Toggle::make("create_main_till")
                .label("Automatically create the Main Till")
                .helper_text("Creates a till named \"<branch name> Main Till\" for this branch.")
                .default(true)
                .hidden_on(&["edit"]),
        ])
        .columns(2))
    }

    async fn table(&self, _cx: &Cx) -> laravel::Result<Table> {
        Ok(Table::new()
            .columns([
                TextColumn::make("name").searchable().sortable(),
                TextColumn::make("phone").placeholder("—"),
                TextColumn::make("email").placeholder("—"),
                TextColumn::make("city").placeholder("—"),
                TextColumn::make("tills_count").label("Tills").counts("tills"),
                TextColumn::make("card_machines_count")
                    .label("Card machines")
                    .counts("cardMachines"),
                IconColumn::make("is_active").boolean(),
                TextColumn::make("deleter.name")
                    .label("Deleted by")
                    .placeholder("—")
                    .toggled_hidden_by_default(),
                TextColumn::make("deleted_at")
                    .label("Deleted at")
                    .date_time()
                    .placeholder("—")
                    .toggled_hidden_by_default(),
            ])
            .filters([TernaryFilter::make("is_active").label("Active"), TrashedFilter::make()])
            .default_sort("name")
            .header_actions([CreateAction::make().after(|cx| async move {
                let branch = cx.record::<Branch>();
                record(&branch, "branch.created").await?;
                if cx.data().at("create_main_till").truthy() {
                    create_main_till(&branch).await?;
                }

                Ok(())
            })])
            .record_actions([
                EditAction::make().after(|cx| async move { record(&cx.record::<Branch>(), "branch.updated").await }),
                DeleteAction::make().action(|cx| async move {
                    let mut branch = (*cx.record::<Branch>()).clone();
                    branch.trash().await?;

                    record(&branch, "branch.deleted").await
                }),
                RestoreAction::make()
                    .after(|cx| async move { record(&cx.record::<Branch>(), "branch.restored").await }),
            ]))
    }
}

async fn record(branch: &Branch, action: &str) -> laravel::Result<()> {
    let details = json!({
        "name": branch.name,
        "phone": branch.phone,
        "city": branch.city,
    });

    audit(branch.tenant_id, action, branch, details).await
}

/// The till at the counter that every new branch starts with. Its number is the business's, and so
/// is the row.
async fn create_main_till(branch: &Branch) -> laravel::Result<()> {
    let Some(tenant) = tenant_of(branch.tenant_id).await? else {
        return Ok(());
    };
    context::current()
        .run_for_tenant(tenant, async {
            let till = laravel::model::create!(Till {
                identifier: document_number_service::next("till").await?,
                name: format!("{} Main Till", branch.name),
                branch_id: Some(branch.id),
                is_active: true,
            })
            .await?;
            let details = json!({
                "name": till.name,
                "identifier": till.identifier,
                "branch": branch.name,
                "central_admin": operator_email(),
            });
            audit_log::record("till.created", &till, details).await?;

            Ok(())
        })
        .await
}
