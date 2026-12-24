//! `ListTenants`.

use admin::prelude::*;

use super::{TenantResource, actions, format_bytes};
use crate::services::storage::storage_config;
use crate::services::tenants::administration;
use crate::support::php;

pub struct ListTenants;

#[async_trait]
impl Page for ListTenants {
    fn kind(&self) -> PageKind {
        PageKind::ListRecords
    }

    fn resource(&self) -> Option<&'static dyn Resource> {
        Some(&TenantResource)
    }

    /// The storage that all businesses use, against the platform's quota.
    async fn subheading(&self, _cx: &Cx) -> laravel::Result<Option<String>> {
        let used = administration::storage_used().await?;
        let total = format_bytes(i64::try_from(used)?);

        Ok(Some(match storage_config::quota_bytes().await? {
            None => format!("{total} of file storage used across all tenants (no platform quota set)."),
            Some(quota) => {
                let share = if quota > 0 {
                    used as f64 / quota as f64 * 100.0
                } else {
                    0.0
                };

                format!(
                    "{total} of {} platform storage used ({}%).",
                    format_bytes(i64::try_from(quota)?),
                    php::number_format(share, 1),
                )
            }
        }))
    }

    async fn header_actions(&self, _cx: &Cx) -> laravel::Result<Vec<Action>> {
        Ok(vec![CreateAction::make(), actions::recalculate_storage()])
    }
}
