//! VISVAM TRADERS' own data loads, for tenants 13 and 14: the first catalogue, and the fresh
//! start on the item sheet of 2026-12-15. Each business is loaded all or nothing.

pub mod catalogue_refresh;
pub mod catalogue_source;
pub mod inventory_import;
pub mod items_source;
pub mod source;

mod loading;

pub use loading::{TENANTS, is_visvams};

/// What a load did with one tenant.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Outcome {
    Imported,
    AlreadyImported,
    KeptTradingRecords,
    TenantMissing,
    NotVisvams,
}

impl Outcome {
    pub const fn code(self) -> &'static str {
        match self {
            Self::Imported => "imported",
            Self::AlreadyImported => "already_imported",
            Self::KeptTradingRecords => "kept_trading_records",
            Self::TenantMissing => "tenant_missing",
            Self::NotVisvams => "not_visvams",
        }
    }
}
