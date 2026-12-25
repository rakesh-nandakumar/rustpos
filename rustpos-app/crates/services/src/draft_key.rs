//! `App\Support\DraftKey`: the names of the drafts that a screen keeps in the browser's
//! `localStorage`.
//!
//! Every workspace shares one origin there, and a shared till PC must never show one cashier's cart
//! to the next, so the name has the tenant and the user. A draft with prices and stock also has the
//! branch.

use crate::support::php;
use crate::tenancy::context;

/// The name of `surface`'s draft, such as `sales-order.cart`.
pub fn name(surface: &str, branch_id: Option<u64>) -> String {
    let context = context::current();
    let mut parts = vec!["vellix.draft".to_owned()];
    if !php::empty(Some(surface)) {
        parts.push(surface.to_owned());
    }
    parts.push(format!("t{}", context.tenant_id().unwrap_or(0)));
    parts.push(format!("u{}", context.user_id().unwrap_or(0)));
    if let Some(branch_id) = branch_id {
        parts.push(format!("b{branch_id}"));
    }

    parts.join(".")
}

/// Whose sales are waiting on this device to reach the server. Nobody else may send, see or print
/// them.
pub fn outbox() -> String {
    name("pos.outbox", None)
}
