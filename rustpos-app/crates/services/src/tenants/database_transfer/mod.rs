//! point-filament's `app/Services/Tenancy/DatabaseTransfer`: a business's data as one SQL file, out
//! of one installation and into another, with the settings of `config/tenant-database.php`.
//!
//! Also ports `App\Services\Tenancy\DatabaseTransfer\TransferException`,
//! `App\Services\Tenancy\DatabaseTransfer\ExportCancelled` and
//! `App\Services\Tenancy\DatabaseTransfer\TransferCapacity`, which guards PHP's `memory_limit`:
//! this process has none, so only the size and row limits hold.
//!
//! The files are the ones PHP writes and reads. Both apps need the same schema for that, which
//! [`transfer_schema`] checks by its fingerprint.

pub mod export_job;
pub mod morphs;
pub mod rows;
pub mod sql_archive;
pub mod streaming_tenant_exporter;
pub mod tenant_database_export_service;
pub mod tenant_database_service;
pub mod test_server_migration_service;
pub mod transfer_files;
pub mod transfer_schema;

use laravel::storage::Disk;

use crate::config::TenantDatabase;
use crate::support::exceptions;
use crate::tenants::data_purge::purge_backup;

/// `TransferException`: its text is safe to show.
pub const TRANSFER: &str = "App\\Services\\Tenancy\\DatabaseTransfer\\TransferException";
pub const CANCELLED: &str = "App\\Services\\Tenancy\\DatabaseTransfer\\ExportCancelled";

/// How many rows a streaming export reads at a time.
pub const CHUNK_ROWS: usize = 1000;
/// The folder of the files, on the private disk.
pub const FOLDER: &str = "business-databases";

/// The platform's own history, which stays when a business's data is replaced.
pub const EXCLUDED: [&str; 3] = [
    "tenant_data_purges",
    "tenant_database_backups",
    "tenant_database_exports",
];
/// Catalogs that every business shares.
pub const REFERENCES: [&str; 10] = [
    "permissions",
    "menu_items",
    "cities",
    "districts",
    "provinces",
    "currencies",
    "locales",
    "tracking_modes",
    "grn_statuses",
    "return_grn_statuses",
];
/// The catalogs whose ids the application's code names.
pub const FIXED_STATUSES: [&str; 2] = ["grn_statuses", "return_grn_statuses"];
/// Columns that hold a JSON list of ids: table, column, the ids' table.
pub const JSON_IDS: [(&str, &str, &str); 1] = [("stock_transfers", "serial_ids", "product_serials")];
/// Links that the database has no foreign key for, besides the purge's.
pub const IMPLICIT_FOREIGN_KEYS: [(&str, &str); 3] = [
    ("delivery_addresses.city_id", "cities"),
    ("loyalty_earn_rules.created_by", "users"),
    ("loyalty_earn_rules.updated_by", "users"),
];
/// Links named by a type column: table, the type's column, the id's column.
pub const POLYMORPHIC: [(&str, &str, &str); 3] = [
    ("audit_logs", "subject_type", "subject_id"),
    ("loyalty_point_transactions", "reference_type", "reference_id"),
    ("loyalty_earn_rules", "scope_type", "scope_id"),
];
/// Columns that hold the path of an uploaded file.
pub const FILE_COLUMNS: [&str; 7] = [
    "image_url",
    "profile_image",
    "branding_logo_url",
    "invoice_business_logo",
    "pos_customer_display_media_url",
    "file_path",
    "attachment_path",
];

/// A refusal whose text the operator may see.
pub fn refused(message: impl Into<String>) -> laravel::Error {
    exceptions::exception(TRANSFER, message)
}

/// Where the files are: point-filament's private files while both apps run.
pub fn disk() -> laravel::Result<Disk> {
    purge_backup::disk()
}

/// The largest file, in bytes.
pub fn max_bytes() -> u64 {
    laravel::config().section::<TenantDatabase>().max_mb * 1024 * 1024
}

pub fn max_rows() -> u64 {
    laravel::config().section::<TenantDatabase>().max_rows
}
