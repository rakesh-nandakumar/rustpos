//! Setting up a business, and the workspace-owned rows it starts with: point-filament's
//! `app/Services/Tenancy` and the seeders that it runs.

pub mod invoice_reversal_reason_seeder;
pub mod lookup_seeder;
mod pivot;
pub mod stock_seeder_service;
pub mod system_category_seeder;
pub mod system_roles;
pub mod tenant_provisioner;
