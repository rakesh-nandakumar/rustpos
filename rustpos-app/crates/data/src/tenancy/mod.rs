//! Who is acting, for which tenant and branch, and the scopes that follow from it.

pub mod context;
pub mod scope;
pub mod soft_deletes;
pub mod stamps;

pub use context::{CurrentContext, Principal};
pub use scope::{BranchRule, Scoped, Scopes};
