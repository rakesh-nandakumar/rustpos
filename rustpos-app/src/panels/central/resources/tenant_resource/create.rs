//! `CreateTenant`: a new business and its owner's account, in one step.

use admin::prelude::*;
use laravel::model::create;
use serde_json::Map;

use super::TenantResource;
use crate::models::central::Tenant;
use crate::services::tenants::administration::audit;
use crate::services::tenants::tenant_provisioner::{self, AdminAccount};
use crate::support::shared;

pub struct CreateTenant;

#[async_trait]
impl Page for CreateTenant {
    fn kind(&self) -> PageKind {
        PageKind::CreateRecord
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TenantResource)
    }

    async fn subheading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        Ok(Some("Name the business and choose its workspace address. Start with default data and a new owner, or import an existing Master Control SQL export with its users and settings.".to_owned()))
    }

    async fn form_actions(&self, _cx: &Cx, mut default: Vec<Action>) -> laravel::Result<Vec<Action>> {
        default[0] = default[0].clone().label("Create & Provision");

        Ok(default)
    }

    async fn handle_record_creation(&self, cx: &Cx, data: &Value) -> laravel::Result<Option<Record>> {
        let owner = AdminAccount {
            name: data.at("admin_name").text(),
            email: data.at("admin_email").text(),
            password: None,
        };
        let provisioned = shared::transaction(async |_| {
            let tenant = create!(Tenant {
                name: data.at("name").text(),
                slug: data.at("slug").text().to_lowercase(),
                status: Tenant::STATUS_ACTIVE,
                is_ta_enabled: data.at("is_ta_enabled").truthy(),
            })
            .await?;
            let provisioned = tenant_provisioner::provision(&tenant, &owner, None).await?;
            let details = Map::from_iter([("admin_email".to_owned(), owner.email.clone().into())]);
            audit(&tenant, "tenant.provisioned", details).await?;

            Ok(provisioned)
        })
        .await?;

        Notification::make()
            .title("Tenant provisioned")
            .body(format!(
                "Administrator {} ({}) — temporary password: {}",
                provisioned.owner.name, provisioned.owner.email, provisioned.password,
            ))
            .success()
            .persistent()
            .send(cx);

        Ok(Some(Record::new(provisioned.tenant)))
    }

    async fn redirect_url(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        TenantResource.url("index", None).await.map(Some)
    }
}
