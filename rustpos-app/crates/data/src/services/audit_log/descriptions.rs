//! The sentence that an audit entry shows, for every action the platform records:
//! `AuditLog::describeForAction()`.

use std::cell::RefCell;

use laravel::config::Section;
use serde_json::Value;

use crate::support::mixed::{self, numeric};
use crate::support::{exceptions, php};

/// `config/tenancy-purge.php`, as far as a description reads it.
#[derive(Clone, Copy, Debug, Section)]
pub struct PurgeBackups {
    /// The days that a purged tenant's backup is kept.
    #[env("TENANT_PURGE_RETENTION_DAYS", default = 90)]
    pub retention_days: i64,
}

/// `describeForAction(..)`: used both when recording an entry and when showing an old one that
/// has no description. `subject` is the row the entry is about, such as `Invoice#12`.
///
/// It fails where PHP does: on a list in the place of a text, and on a missing key that the
/// sentence needs.
pub(super) fn describe(action: &str, actor: &str, subject: Option<&str>, context: &Value) -> laravel::Result<String> {
    let ctx = Context {
        values: context,
        subject,
        warning: RefCell::default(),
    };
    let changes = ctx.list_part(" Changed: ", "changed", ".");

    // Every module's `{module}.restored` reads the same.
    if action.ends_with(".restored") {
        return ctx.checked(format!(
            "{actor} restored {}{}. It is available for use again.",
            ctx.subject_or("a record"),
            ctx.part(" \"", "name", "\"")
        ));
    }

    let retention_days = laravel::config().section::<PurgeBackups>().retention_days;
    let description = match action {
        // ── Auth ──────────────────────────────────────────────────────────
        "user.login" => format!("{actor} signed in successfully."),
        "user.pin_login" => format!("{actor} signed in using a quick PIN on a trusted device."),
        "user.logout" => format!("{actor} signed out."),
        "user.login_failed" => format!(
            "Failed login attempt for email \"{}\". {}Attempt {} of {}.",
            ctx.get("email", "unknown"),
            ctx.part("Reason: ", "reason", ". "),
            ctx.get("attempts", "?"),
            ctx.get("max_attempts", "?")
        ),
        "user.locked" => format!(
            "Account for \"{}\" has been locked after {} consecutive failed login attempts.",
            ctx.named("email", "unknown"),
            ctx.get("attempts", "?")
        ),
        "user.unlocked" => format!(
            "{actor} manually unlocked the account for {}.",
            ctx.named("target", "unknown")
        ),
        "user.two_factor_challenged" => format!(
            "A second factor was requested at login for {}{}.",
            ctx.subject_or("unknown"),
            ctx.words_part(" via ", "method", "")
        ),
        "user.login_otp_sent" => format!(
            "A login verification code was emailed to {}.",
            ctx.subject_or("unknown")
        ),
        "user.login_otp_failed" => format!(
            "A login verification code failed for {}{}.",
            ctx.subject_or("unknown"),
            ctx.words_part(" (via ", "via", ")")
        ),
        "user.two_factor_failed" => format!("A two-factor challenge failed for {}.", ctx.subject_or("unknown")),
        "user.two_factor_enabled" => format!("{actor} started enabling two-factor authentication."),
        "user.two_factor_confirmed" => {
            format!("{actor} confirmed two-factor authentication with an authenticator app.")
        }
        "user.two_factor_disabled" => format!("{actor} disabled authenticator-app two-factor authentication."),
        "user.two_factor_email_enabled" => format!("{actor} enabled email verification codes at login."),
        "user.two_factor_email_disabled" => format!("{actor} disabled email verification codes at login."),
        "user.recovery_code_used" => format!(
            "A recovery code was used to complete a login for {}.",
            ctx.subject_or("unknown")
        ),
        "user.recovery_codes_regenerated" => format!("{actor} generated a new set of recovery codes."),
        "user.password_reset_requested" => {
            format!("A password reset code was requested for {}.", ctx.subject_or("unknown"))
        }
        "user.password_reset_completed" => format!(
            "The password for {} was reset via emailed code.",
            ctx.subject_or("unknown")
        ),
        "user.password_reset_by_admin" => format!(
            "{actor} set a new password for {} — the user must change it at next login.",
            ctx.subject_or("unknown")
        ),
        "user.pin_set" => format!("{actor} set a quick PIN for {}.", ctx.subject_or("unknown")),
        "user.pin_cleared" => format!("{actor} cleared the quick PIN for {}.", ctx.subject_or("unknown")),
        // ── Users ─────────────────────────────────────────────────────────
        "user.created" => format!(
            "{actor} created a new user account: {}{}{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (", "email", ")"),
            ctx.part(", assigned role \"", "role", "\"")
        ),
        "user.updated" => format!(
            "{actor} updated user {}{}.{changes}",
            ctx.named("name", "unknown"),
            ctx.part(" (", "email", ")")
        ),
        "user.deleted" => format!(
            "{actor} permanently deleted user account for {}{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (", "email", ")")
        ),
        "user.password_reset" => format!("{actor} reset the password for {}.", ctx.named("target", "unknown")),
        "user.suspended" => format!(
            "{actor} suspended {}{}. The user can no longer sign in.",
            ctx.named("target", "unknown"),
            ctx.part(". Reason: ", "reason", "")
        ),
        "user.reactivated" => format!(
            "{actor} reactivated {}. The account is now active.",
            ctx.named("target", "unknown")
        ),
        "user.deactivated" => format!(
            "{actor} deactivated {}. The account has been marked inactive.",
            ctx.named("target", "unknown")
        ),
        // ── Roles ─────────────────────────────────────────────────────────
        "role.created" => format!(
            "{actor} created a new role: \"{}\\\"{}. ",
            ctx.named("name", "unknown"),
            ctx.part(" with ", "permissions_count", " permission(s)")
        ),
        "role.updated" => {
            let parts: Vec<String> = [
                ctx.list_part("added: ", "added", ""),
                ctx.list_part("removed: ", "removed", ""),
            ]
            .into_iter()
            .filter(|part| !part.is_empty())
            .collect();
            let detail = if parts.is_empty() {
                String::new()
            } else {
                format!(" Permissions changed — {}.", parts.join("; "))
            };

            format!("{actor} updated role \"{}\".{detail}", ctx.named("name", "unknown"))
        }
        "role.deleted" => format!(
            "{actor} deleted role \"{}\\\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" which had ", "users_affected", " assigned user(s)")
        ),
        "role.resynced" => format!(
            "{actor} re-synced role \"{}\\\" — permissions propagated to {} user(s).",
            ctx.named("name", "unknown"),
            ctx.get("user_count", "?")
        ),
        "role.duplicated" => format!(
            "{actor} duplicated role \"{}\\\" into new role \"{}\".",
            ctx.named("source", "unknown"),
            ctx.get("name", "unknown")
        ),
        "role.toggle_active" | "role.toggled_active" => format!(
            "{actor} {} role \"{}\".",
            if truthy(ctx.needed("is_active")) {
                "activated"
            } else {
                "deactivated"
            },
            ctx.named("name", "unknown")
        ),
        "role.assigned" => format!(
            "{actor} assigned role \"{}\\\" to {}.",
            ctx.get("role", "unknown"),
            ctx.named("target", "unknown")
        ),
        "role.revoked" => format!(
            "{actor} revoked role \"{}\\\" from {}.",
            ctx.get("role", "unknown"),
            ctx.named("target", "unknown")
        ),
        // ── Security ──────────────────────────────────────────────────────
        "escalation.blocked" => {
            let permissions = if ctx.has("permissions") {
                ctx.list("permissions")
            } else {
                ctx.part("", "attempted_permission", "")
            };

            if php::empty(Some(&permissions)) {
                format!("{actor} attempted to grant permissions they do not hold. The operation was blocked.")
            } else {
                format!(
                    "{actor} attempted to grant permissions they do not hold. Blocked permission(s): {permissions}."
                )
            }
        }
        "permission.direct_grant" => format!(
            "{actor} directly granted permissions to {}{}.",
            ctx.named("target", "unknown"),
            ctx.list_part(": ", "permissions", "")
        ),
        "permission.direct_revoke" => format!(
            "{actor} revoked direct permissions from {}{}.",
            ctx.named("target", "unknown"),
            ctx.list_part(": ", "permissions", "")
        ),
        // ── Products ──────────────────────────────────────────────────────
        "product.created" => format!(
            "{actor} created product \"{}\\\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (SKU: ", "code", ")")
        ),
        "product.updated" => {
            if ctx.has("description") {
                ctx.text("description")
            } else {
                format!("{actor} updated product \"{}\".{changes}", ctx.named("name", "unknown"))
            }
        }
        "product.deleted" => format!(
            "{actor} deleted product \"{}\\\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (SKU: ", "code", ")")
        ),
        "product.supplier_prices_updated" => {
            let suppliers: Vec<String> = items(ctx.value("suppliers"))
                .filter_map(|row| row.get("supplier"))
                .map(|supplier| ctx.read(supplier))
                .collect();
            let detail = if ctx.has("suppliers") {
                format!(" ({})", suppliers.join(", "))
            } else {
                String::new()
            };

            format!(
                "{actor} updated the supplier prices of product \"{}\"{detail}.",
                ctx.named("name", "unknown")
            )
        }
        // ── Discount authorization codes ──────────────────────────────────
        "discount_code.generated" => format!(
            "{actor} generated a discount authorization code ending {}{}.",
            ctx.get("code_hint", "?"),
            ctx.part(" for: ", "reason", "")
        ),
        "discount_code.revealed" => format!(
            "{actor} viewed the discount authorization code ending {}.",
            ctx.get("code_hint", "?")
        ),
        "discount_code.revoked" => format!(
            "{actor} cancelled the discount authorization code ending {}{}.",
            ctx.get("code_hint", "?"),
            ctx.part(". Reason: ", "reason", "")
        ),
        "discount_code.rejected" => format!(
            "{actor} entered a discount authorization code that was refused: {}",
            ctx.get("problem", "not valid.")
        ),
        "discount_code.used" => format!(
            "{actor} used the discount authorization code ending {} on invoice {} to give {} more than the cashier limit.",
            ctx.get("code_hint", "?"),
            ctx.get("invoice", "?"),
            ctx.money("below_limit_total")
        ),
        // ── Approval passwords ────────────────────────────────────────────
        "approval_password.created" => format!(
            "{actor} created a {} approval password for {}.",
            ctx.get("category", "?"),
            ctx.get("holder", "?")
        ),
        "approval_password.changed" => format!(
            "{actor} changed the {} approval password of {}.",
            ctx.get("category", "?"),
            ctx.get("holder", "?")
        ),
        "approval_password.tills_changed" => {
            let tills = if ctx.has("tills") {
                ctx.list_part(": ", "tills", "")
            } else {
                " (none assigned)".to_owned()
            };

            format!(
                "{actor} changed the active till assignments for the {} password of {}{tills}.",
                ctx.get("category", "?"),
                ctx.get("holder", "?")
            )
        }
        "approval_password.removed" => format!(
            "{actor} removed the {} approval password of {}.",
            ctx.get("category", "?"),
            ctx.get("holder", "?")
        ),
        "approval_password.used" => {
            let below_limit = if ctx.is_set("below_limit_total") {
                format!(
                    " to give {} more than the cashier limit",
                    ctx.money("below_limit_total")
                )
            } else {
                String::new()
            };

            format!(
                "{} approved with their {} password: {} (entered by {actor}){}{}{below_limit}.",
                ctx.get("holder", "?"),
                ctx.get("category", "?"),
                ctx.get("purpose", "?"),
                ctx.set_part(" on till #", "till_id", ""),
                ctx.set_part(" on invoice ", "invoice", "")
            )
        }
        // Manual price corrections on a unified pool or selected batch.
        // Worth their own audit entry because a GRN can overwrite them.
        "product.price_updated" => {
            let lots = if ctx.is_set("lots_repriced") && ctx.float("lots_repriced") > 1.0 {
                ctx.set_part(" across ", "lots_repriced", " lots")
            } else {
                String::new()
            };

            format!(
                "{actor} set the selling price of \"{}\" to {}{}{}{lots}.",
                ctx.named("name", "unknown"),
                ctx.get("to", "?"),
                ctx.part(" for batch #", "batch_id", ""),
                ctx.set_part(" (was ", "from", ")")
            )
        }
        // ── Invoices ──────────────────────────────────────────────────────
        "invoice.created" => format!(
            "{actor} created invoice {}{}{}.",
            ctx.named("reference", "?"),
            ctx.part(" for \"", "customer", "\""),
            ctx.part(" — total: ", "total", "")
        ),
        "invoice.payment_added" => format!(
            "{actor} recorded a payment of {}{} on invoice {}.",
            ctx.get("amount", "?"),
            ctx.part(" via ", "method", ""),
            ctx.named("reference", "?")
        ),
        "invoice.note_updated" => format!("{actor} updated the note on invoice {}.", ctx.named("reference", "?")),
        // ── Sales ─────────────────────────────────────────────────────────
        "sale.created" => format!(
            "{actor} created sale #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" for customer \"", "customer", "\""),
            ctx.part(" - total: ", "total", "")
        ),
        "sale.updated" => format!("{actor} updated sale #{}.{changes}", ctx.get("reference", "?")),
        "sale.deleted" => format!(
            "{actor} deleted sale #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" (customer: ", "customer", ")")
        ),
        "sale_return.created" => format!(
            "{actor} created sale return #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" against sale #", "sale_reference", ""),
            ctx.part(" - total: ", "total", "")
        ),
        // ── Purchases ─────────────────────────────────────────────────────
        "purchase.created" => format!(
            "{actor} created purchase #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" from supplier \"", "supplier", "\""),
            ctx.part(" - total: ", "total", "")
        ),
        "purchase.updated" => format!("{actor} updated purchase #{}.{changes}", ctx.get("reference", "?")),
        "purchase.deleted" => format!(
            "{actor} deleted purchase #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" (supplier: ", "supplier", ")")
        ),
        "purchase_return.created" => format!(
            "{actor} created purchase return #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" against purchase #", "purchase_reference", "")
        ),
        // ── People ────────────────────────────────────────────────────────
        "customer.created" => format!(
            "{actor} created customer \"{}\\\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (", "email", ")")
        ),
        "customer.updated" => format!(
            "{actor} updated customer \"{}\".{changes}",
            ctx.named("name", "unknown")
        ),
        "customer.deleted" => format!("{actor} deleted customer \"{}\".", ctx.named("name", "unknown")),
        "supplier.created" => format!("{actor} created supplier \"{}\".", ctx.named("name", "unknown")),
        "supplier.updated" => format!(
            "{actor} updated supplier \"{}\".{changes}",
            ctx.named("name", "unknown")
        ),
        "supplier.deleted" => format!("{actor} deleted supplier \"{}\".", ctx.named("name", "unknown")),
        "supplier.handling_updated" => format!(
            "{actor} changed the departments and categories supplier \"{}\" handles ({} added, {} removed).",
            ctx.named("name", "unknown"),
            ctx.get("added", "0"),
            ctx.get("removed", "0")
        ),
        "supplier.products_handled_added" => format!(
            "{actor} added {} product(s) to what supplier \"{}\" handles{}.",
            ctx.get("count", "?"),
            ctx.named("name", "unknown"),
            ctx.list_part(": ", "products", "")
        ),
        "supplier.products_handled_removed" => format!(
            "{actor} removed {} product(s) from what supplier \"{}\" handles{}.",
            ctx.get("count", "?"),
            ctx.named("name", "unknown"),
            ctx.list_part(": ", "products", "")
        ),
        // ── Inventory – GRN ───────────────────────────────────────────────
        "grn.created" => format!(
            "{actor} created GRN {}{} as a draft with {} item(s).{}",
            ctx.named("grn_number", "?"),
            ctx.part(" at branch \"", "branch", "\""),
            ctx.get("items_count", "?"),
            ctx.part(" Reference: ", "reference", ".")
        ),
        "grn.confirmed" => {
            let base = format!(
                "{actor} confirmed GRN {}{}. Stock updated for {} item(s).",
                ctx.named("grn_number", "?"),
                ctx.part(" at branch \"", "branch", "\""),
                ctx.get("items_count", "?")
            );
            let changes: Vec<String> = items(ctx.value("items"))
                .filter_map(|item| Some((item, set(item, "old_price")?, set(item, "new_price")?)))
                .map(|(item, old, new)| {
                    format!(
                        "\"{}\" price {} → {}",
                        item.get("product").map(|product| ctx.read(product)).unwrap_or_default(),
                        ctx.read(old),
                        ctx.read(new)
                    )
                })
                .collect();

            match changes.len() {
                0 => base,
                count => {
                    let more = if count > 3 {
                        format!(" and {} more.", count - 3)
                    } else {
                        ".".to_owned()
                    };
                    let shown = changes[..count.min(3)].join(", ");

                    format!("{base} Selling prices updated: {shown}{more}")
                }
            }
        }
        "grn.deleted" => format!(
            "{actor} permanently deleted GRN {}{}. Previous status: {}, {} item(s).{}",
            ctx.named("grn_number", "?"),
            ctx.part(" (branch: \"", "branch", "\")"),
            ctx.get("previous_status", "?"),
            ctx.get("items_count", "?"),
            if ctx.has("stock_reversed") {
                " All stock quantities from this GRN have been reversed."
            } else {
                " No stock changes were made (GRN was draft)."
            }
        ),
        // ── Inventory – Adjustments / Damage / Transfer ───────────────────
        "adjustment.created" => format!(
            "{actor} created stock adjustment #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" in warehouse \"", "warehouse", "\""),
            ctx.part(" affecting ", "items", " item(s)")
        ),
        "damage.created" | "damage.recorded" => format!(
            "{actor} recorded stock damage #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" with ", "items", " item(s)"),
            ctx.part(" — estimated cost: ", "cost", "")
        ),
        "damage.from_return" => format!(
            "{actor} recorded a damage write-off from a customer return{}.",
            ctx.part(" — estimated cost: ", "cost", "")
        ),
        "transfer.created" => {
            let route = if ctx.has("from") {
                format!(" from \"{}\" to \"{}\"", ctx.text("from"), ctx.text("to"))
            } else {
                String::new()
            };

            format!(
                "{actor} created stock transfer #{}{route}{}.",
                ctx.get("reference", "?"),
                ctx.part(" - ", "items", " item(s)")
            )
        }
        // ── Inventory – Stock Movements ───────────────────────────────────
        "stock.movement" => {
            let kind = ctx
                .first(&["movement_type", "movement_code"])
                .map_or_else(|| "unknown".to_owned(), |kind| ctx.read(kind));
            let change = ctx.first(&["quantity_change"]);
            let number = change.and_then(numeric);
            let direction = if number.is_some_and(|change| change >= 0.0) {
                "in"
            } else {
                "out"
            };
            let size = match (number, change) {
                (Some(number), _) => php::float_to_string(number.abs()),
                (None, change) => change.map_or_else(|| "?".to_owned(), |change| ctx.read(change)),
            };

            format!(
                "{actor} recorded stock {direction} for \"{}\" at \"{}\" via {kind}: qty {} → {} ({size} unit(s) {direction}).{}",
                ctx.get("product", "unknown product"),
                ctx.get("branch", "unknown branch"),
                ctx.get("quantity_before", "?"),
                ctx.get("quantity_after", "?"),
                ctx.part(" Reference: ", "reference_number", ".")
            )
        }
        // ── Finance ───────────────────────────────────────────────────────
        "expense.created" => format!(
            "{actor} recorded an expense under category \"{}\\\" - amount: {}.",
            ctx.get("category", "unknown"),
            ctx.get("amount", "?")
        ),
        "expense.updated" => format!("{actor} updated expense \"{}\".{changes}", ctx.named("name", "?")),
        "expense.deleted" => format!("{actor} deleted expense \"{}\".", ctx.named("name", "?")),
        "account.created" => format!("{actor} created account \"{}\".", ctx.named("name", "unknown")),
        "account.updated" => format!("{actor} updated account \"{}\".{changes}", ctx.named("name", "unknown")),
        "account.deleted" => format!("{actor} deleted account \"{}\".", ctx.named("name", "unknown")),
        "deposit.created" => format!(
            "{actor} recorded a deposit under category \"{}\\\" - amount: {}.",
            ctx.get("category", "unknown"),
            ctx.get("amount", "?")
        ),
        // ── Credit Notes ──────────────────────────────────────────────────
        "credit_note.issued_overpayment" => format!(
            "{actor} issued a credit note of {} due to overpayment{}.",
            ctx.get("amount", "?"),
            ctx.part(" (transaction #", "transaction_id", ")")
        ),
        "credit_note.issued" => {
            let detail = if ctx.has("return") {
                format!(" of {} against return #{}", ctx.get("amount", "?"), ctx.text("return"))
            } else {
                String::new()
            };

            format!("{actor} issued credit note {}{detail}.", ctx.subject_or("?"))
        }
        "credit_note.remainder_issued" => format!(
            "{actor} issued a remainder credit note of {} on {}.",
            ctx.get("amount", "?"),
            ctx.subject_or("?")
        ),
        "credit_note.draft_created" => format!("{actor} created a draft credit note of {}.", ctx.get("amount", "?")),
        "credit_note.claimed" => format!(
            "{actor} applied credit note {}{}.",
            ctx.subject_or("?"),
            ctx.part(" to invoice #", "invoice", "")
        ),
        "credit_note.voided" => format!(
            "{actor} voided credit note {}{}.",
            ctx.subject_or("?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        // ── Transactions / Payments ───────────────────────────────────────
        "transaction.created" => {
            let method = if ctx.has("method") {
                format!(" via {}", ctx.text("method").to_ascii_uppercase())
            } else {
                String::new()
            };

            format!(
                "{actor} recorded a payment transaction of {}{method}{}.",
                ctx.get("amount", "?"),
                ctx.part(" (status: ", "status", ")")
            )
        }
        "transaction.allocated" => format!(
            "{actor} allocated {} from a transaction of {}{}.",
            ctx.get("allocated", "?"),
            ctx.get("amount", "?"),
            ctx.positive_part(". Remaining credit: ", "leftover_credit", "")
        ),
        "transaction.approved" => format!("{actor} approved transaction {}.", ctx.subject_or("?")),
        "transaction.rejected" => format!(
            "{actor} rejected transaction {}{}.",
            ctx.subject_or("?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        // ── Returns ───────────────────────────────────────────────────────
        "return.created" => format!(
            "{actor} created customer return #{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" — credit note ", "cn", " issued"),
            ctx.part(" for ", "total", "")
        ),
        "return_item.silent_writeoff" => format!(
            "{actor} wrote off a returned item as damaged {}.",
            ctx.part("(qty: ", "quantity", ")")
        ),
        // ── POS Sessions ──────────────────────────────────────────────────
        "pos_session.opened" => format!(
            "{actor} opened a POS session{}.",
            ctx.part(" with opening balance ", "opening_balance", "")
        ),
        "pos_session.closed" => {
            let variance = if ctx.float("variance") == 0.0 {
                String::new()
            } else {
                ctx.part(" (variance: ", "variance", ")")
            };

            format!(
                "{actor} closed a POS session{}{variance}.",
                ctx.part(" with closing balance ", "closing_balance", "")
            )
        }
        // ── Held sales ────────────────────────────────────────────────────
        "held_sale.created" => format!(
            "{actor} held sale #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" (", "items", " item(s))")
        ),
        "held_sale.resumed" => format!("{actor} resumed held sale #{}.", ctx.get("reference", "?")),
        "held_sale.discarded" => format!("{actor} discarded held sale #{}.", ctx.get("reference", "?")),
        // ── Till cash movements ───────────────────────────────────────────
        "cash_movement.withdrawn" => format!(
            "{actor} withdrew {} from the till{}.",
            ctx.get("amount", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "cash_movement.cash_in" => format!("{actor} added {} cash to the till.", ctx.get("amount", "?")),
        // ── Till access ───────────────────────────────────────────────────
        "till_access.updated" => format!("{actor} updated till access for {}.", ctx.subject_or("a user")),
        // ── Impersonation ─────────────────────────────────────────────────
        "user.impersonated" => format!(
            "{actor} was impersonated by central admin {}.",
            ctx.get("central_admin", "?")
        ),
        "tenant.impersonation_started" => format!(
            "Central admin {} generated an impersonation session for tenant user {} (single-use link, valid 2 minutes).",
            ctx.get("central_admin", "?"),
            ctx.subject_or("?")
        ),
        // ── Branches / Tills (landlord-managed) ───────────────────────────
        "branch.created" => format!(
            "{actor} created branch \"{}\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" in ", "city", "")
        ),
        "branch.updated" => format!("{actor} updated branch \"{}\".{changes}", ctx.named("name", "unknown")),
        "branch.deleted" => format!(
            "{actor} deleted branch \"{}\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" in ", "city", "")
        ),
        "till.created" => format!(
            "{actor} created till \"{}\"{}{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (", "identifier", ")"),
            ctx.part(" at branch \"", "branch", "\"")
        ),
        "till.updated" => format!("{actor} updated till \"{}\".{changes}", ctx.named("name", "unknown")),
        "till.deleted" => format!(
            "{actor} deleted till \"{}\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" (", "identifier", ")")
        ),
        // ── Inventory – Adjustments / Transfers / Damage ──────────────────
        "stock_adjustment.created" => {
            let levels = if ctx.is_set("before_stock") && ctx.is_set("new_stock") {
                format!(": stock {} → {}", ctx.text("before_stock"), ctx.text("new_stock"))
            } else {
                String::new()
            };

            format!(
                "{actor} created stock adjustment{}{}{}{levels}.",
                ctx.part(" for \"", "product", "\""),
                ctx.part(" at \"", "branch", "\""),
                ctx.part(" (reason: ", "reason", ")")
            )
        }
        "stock_adjustment.deleted" => format!(
            "{actor} deleted stock adjustment{}{}.",
            ctx.part(" for \"", "product", "\""),
            ctx.part(" at \"", "branch", "\"")
        ),
        "stock_transfer.created" => format!(
            "{actor} created stock transfer of {} unit(s) of \"{}\" from \"{}\" to \"{}\".",
            ctx.get("quantity", "?"),
            ctx.get("product", "?"),
            ctx.get("from", "?"),
            ctx.get("to", "?")
        ),
        "stock_transfer.deleted" => format!(
            "{actor} deleted stock transfer of {} unit(s) of \"{}\" from \"{}\" to \"{}\".",
            ctx.get("quantity", "?"),
            ctx.get("product", "?"),
            ctx.get("from", "?"),
            ctx.get("to", "?")
        ),
        "damage.deleted" => format!("{actor} deleted damage record #{}.", ctx.get("reference", "?")),
        // ── Invoices / Sales Orders ───────────────────────────────────────
        "invoice.deleted" => format!(
            "{actor} deleted invoice {}{}.",
            ctx.named("reference", "?"),
            ctx.part(" (total: ", "total", ")")
        ),
        "invoice.legacy_created" => format!(
            "{actor} created a legacy invoice record #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" — total: ", "total", "")
        ),
        "invoice.credit_applied" => format!(
            "{actor} applied a credit-note payment of {} to invoice {}{}.",
            ctx.get("amount", "?"),
            ctx.named("reference", "?"),
            ctx.part(" — remaining balance: ", "balance", "")
        ),
        "sales_order.created" => format!(
            "{actor} created sales order {}{}{}{}{}{}{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" for \"", "customer", "\""),
            ctx.part(" at \"", "branch", "\""),
            ctx.part(" with ", "items", " line(s)"),
            ctx.part(" (", "custom_items", " custom)"),
            ctx.part(" due ", "deadline", ""),
            ctx.positive_part(" (credit applied: ", "credit_applied", ")"),
            ctx.part(" — total: ", "total", "")
        ),
        "sales_order.updated" => format!(
            "{actor} updated sales order {}{}{}.",
            ctx.named("reference", "?"),
            ctx.part(" — now ", "items", " line(s)"),
            ctx.part(", total: ", "total", "")
        ),
        "sales_order.status_changed" => format!(
            "{actor} moved sales order {} to \"{}\"{}.",
            ctx.named("reference", "?"),
            ctx.get("to", "?"),
            ctx.part(" from \"", "from", "\"")
        ),
        "sales_order.cancelled" => format!(
            "{actor} cancelled sales order {}{}.",
            ctx.named("reference", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "sales_order.invoiced" => format!(
            "{actor} invoiced sales order {} as {}{}{}.",
            ctx.named("reference", "?"),
            ctx.get("invoice", "?"),
            ctx.part(" — total: ", "total", ""),
            ctx.part(" (repriced from ", "repriced_from", ")")
        ),
        // ── Purchase Orders ───────────────────────────────────────────────
        "purchase_order.created" => format!(
            "{actor} created purchase order {}{}{}.",
            ctx.named("po_number", "?"),
            ctx.part(" from \"", "supplier", "\""),
            ctx.part(" — total: ", "total", "")
        ),
        "purchase_order.sent" => format!("{actor} sent purchase order {}.", ctx.named("po_number", "?")),
        "purchase_order.cancelled" => format!(
            "{actor} cancelled purchase order {}{}.",
            ctx.named("po_number", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "purchase_order.receipt_applied" => format!(
            "{actor} applied a receipt to purchase order {}{}.",
            ctx.get("po_number", "?"),
            ctx.words_part(" — status: ", "status", "")
        ),
        // ── Returns / Suppliers ───────────────────────────────────────────
        "return.deleted" => format!(
            "{actor} deleted customer return #{}{}.",
            ctx.get("reference", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "supplier.blacklisted" => format!(
            "{actor} blacklisted supplier \"{}\"{}.",
            ctx.named("name", "unknown"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "supplier.unblacklisted" => format!(
            "{actor} removed supplier \"{}\" from the blacklist.",
            ctx.named("name", "unknown")
        ),
        // ── Transactions ──────────────────────────────────────────────────
        "transaction.reverted_to_pending" => format!(
            "{actor} reverted transaction {} to pending status.",
            ctx.subject_or("?")
        ),
        // ── Vouchers / Loyalty ────────────────────────────────────────────
        "voucher.generated" => format!(
            "{actor} generated voucher {}{}.",
            ctx.get("code", "?"),
            ctx.part(" (value: ", "value", ")")
        ),
        "voucher.redeemed" => format!(
            "{actor} redeemed voucher {}{}.",
            ctx.get("code", "?"),
            ctx.part(" (value: ", "value", ")")
        ),
        "voucher.redemption_reversed" => format!(
            "{actor} reversed the redemption of voucher {}{}.",
            ctx.get("code", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "voucher.voided" => format!(
            "{actor} voided voucher {}{}.",
            ctx.get("code", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "loyalty.earned" => format!(
            "{actor} earned {} loyalty point(s) {}.",
            ctx.get("points", "?"),
            ctx.part(" on invoice ", "invoice", "")
        ),
        "loyalty.redeemed" => format!(
            "{actor} redeemed {} loyalty point(s) {}.",
            ctx.get("points", "?"),
            ctx.part(" for ", "value", "")
        ),
        "loyalty.tier_changed" => format!("{actor} moved to loyalty tier \"{}\".", ctx.get("tier", "?")),
        "loyalty.adjusted" => format!(
            "{actor} adjusted loyalty points by {}{}.",
            ctx.get("points", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        // ── Loyalty programs / Categories / Bundles ──────────────────────
        "loyalty_program.created" => format!("{actor} created loyalty program \"{}\".", ctx.named("name", "unknown")),
        "loyalty_program.updated" => format!("{actor} updated loyalty program \"{}\".", ctx.named("name", "unknown")),
        "main_category.created" => format!("{actor} created main category \"{}\".", ctx.named("name", "unknown")),
        "main_category.updated" => format!("{actor} updated main category \"{}\".", ctx.named("name", "unknown")),
        "main_category.deleted" => format!("{actor} deleted main category \"{}\".", ctx.named("name", "unknown")),
        "sub_category.created" => format!("{actor} created sub-category \"{}\".", ctx.named("name", "unknown")),
        "sub_category.updated" => format!("{actor} updated sub-category \"{}\".", ctx.named("name", "unknown")),
        "sub_category.deleted" => format!("{actor} deleted sub-category \"{}\".", ctx.named("name", "unknown")),
        "product_bundle.created" => format!("{actor} created product bundle \"{}\".", ctx.named("name", "unknown")),
        "product_bundle.updated" => format!("{actor} updated product bundle \"{}\".", ctx.named("name", "unknown")),
        "product_bundle.deleted" => format!("{actor} deleted product bundle \"{}\".", ctx.named("name", "unknown")),
        // ── Serials / Batches ─────────────────────────────────────────────
        "serial.lost" => format!(
            "{actor} marked serial {} as lost{}.",
            ctx.get("serial_number", "?"),
            ctx.part(" — notes: ", "notes", "")
        ),
        "serial.damaged" => format!(
            "{actor} marked serial {} as damaged{}.",
            ctx.get("serial_number", "?"),
            ctx.part(" — notes: ", "notes", "")
        ),
        "serial.written_off" => format!(
            "{actor} wrote off serial {}{}.",
            ctx.get("serial_number", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "serial.repair_started" => format!(
            "{actor} started a repair on serial {}{}.",
            ctx.get("serial_number", "?"),
            ctx.part(" — ", "description", "")
        ),
        "serial.repair_completed" => format!(
            "{actor} completed a repair on serial {}{}.",
            ctx.get("serial_number", "?"),
            ctx.part(" — outcome: ", "outcome", "")
        ),
        "batch.recalled" => format!(
            "{actor} recalled batch {}{}.",
            ctx.first(&["internal_batch_number", "batch_number"])
                .map_or_else(|| ctx.subject_or("?").to_owned(), |number| ctx.read(number)),
            ctx.part(" — reason: ", "reason", "")
        ),
        "batch.deactivated" => format!(
            "{actor} deactivated batch {}{} — it no longer appears anywhere lots are offered.",
            ctx.named("internal_batch_number", "?"),
            ctx.part(" — reason: ", "reason", "")
        ),
        "batch.reactivated" => format!(
            "{actor} reactivated batch {}{}.",
            ctx.named("internal_batch_number", "?"),
            ctx.part(" as ", "status", "")
        ),
        "batches.flagged_expired" => format!(
            "System flagged {} batch(es) as expired during a scheduled sweep.",
            ctx.get("count", "?")
        ),
        // ── Tenant (master control) ───────────────────────────────────────
        "tenant.suspended" => format!(
            "Tenant {} was suspended{}{}.",
            ctx.subject_or("\"?\""),
            ctx.part(" — reason: ", "reason", ""),
            ctx.part(" by central admin ", "central_admin", "")
        ),
        "tenant.resumed" => format!(
            "Tenant {} was resumed{}.",
            ctx.subject_or("\"?\""),
            ctx.part(" by central admin ", "central_admin", "")
        ),
        "tenant.entitlements_updated" => {
            let count = if ctx.has("count") {
                ctx.part(" ", "count", " permission(s) granted.")
            } else {
                " No permissions granted.".to_owned()
            };

            format!("Entitlements updated for tenant {}.{count}", ctx.subject_or("\"?\""))
        }
        "tenant.admin_password_reset" => format!(
            "Password reset for tenant admin {}{}.",
            ctx.get("admin_email", "?"),
            ctx.part(" by central admin ", "central_admin", "")
        ),
        "tenant.data_purged" => format!(
            "Data purged from tenant {}{}: {} record(s) ({}). A backup is kept for {retention_days} days.",
            ctx.subject_or("\"?\""),
            ctx.part(" by central admin ", "central_admin", ""),
            ctx.count("total_rows"),
            if ctx.has("categories") {
                ctx.list("categories")
            } else {
                "none".to_owned()
            }
        ),
        "tenant.data_restored" => format!(
            "Backup of purge {} restored{}: {} record(s).",
            ctx.get("purge", "?"),
            ctx.part(" by central admin ", "central_admin", ""),
            ctx.count("restored")
        ),
        "tenant.data_backup_downloaded" => format!(
            "Backup of purge {} downloaded{}. Copied {} product(s), {} customer(s), {} invoice(s), {} branch(es), {} user(s) — {} rows in {}s.",
            ctx.get("purge", "?"),
            ctx.part(" by central admin ", "central_admin", ""),
            ctx.get("products", "?"),
            ctx.get("customers", "?"),
            ctx.get("invoices", "?"),
            ctx.get("branches", "?"),
            ctx.get("users", "?"),
            ctx.get("total_rows", "?"),
            ctx.get("seconds", "?")
        ),
        // ── Default ───────────────────────────────────────────────────────
        _ => {
            if ctx.has("description") {
                ctx.text("description")
            } else {
                let words = capitalize(&action.replace('.', " - ").replace('_', " "));

                format!(
                    "{words}{}.",
                    subject.map(|subject| format!(" on {subject}")).unwrap_or_default()
                )
            }
        }
    };

    ctx.checked(sentence(&description))
}

/// `rtrim(trim($text), '.').'.'`.
pub(super) fn sentence(text: &str) -> String {
    let text = text.trim_matches([' ', '\t', '\n', '\r', '\0', '\u{b}']);

    format!("{}.", text.trim_end_matches('.'))
}

/// `ucwords($text)`.
fn capitalize(text: &str) -> String {
    let mut start = true;

    text.chars()
        .map(|character| {
            let shown = if start {
                character.to_ascii_uppercase()
            } else {
                character
            };
            start = matches!(character, ' ' | '\t' | '\r' | '\n' | '\u{c}' | '\u{b}');
            shown
        })
        .collect()
}

/// What an entry recorded, read as PHP reads `$ctx`.
struct Context<'a> {
    values: &'a Value,
    subject: Option<&'a str>,
    /// PHP's first warning, which Laravel throws.
    warning: RefCell<Option<String>>,
}

impl<'a> Context<'a> {
    fn warn(&self, warning: String) {
        self.warning.borrow_mut().get_or_insert(warning);
    }

    /// The description, or the error that PHP throws instead.
    fn checked(&self, description: String) -> laravel::Result<String> {
        match self.warning.take() {
            Some(warning) => Err(exceptions::exception("ErrorException", warning)),
            None => Ok(description),
        }
    }

    /// `(string) $value`.
    fn read(&self, value: &Value) -> String {
        if value.is_array() || value.is_object() {
            self.warn("Array to string conversion".to_owned());
        }

        mixed::text(value)
    }

    fn value(&self, key: &str) -> &'a Value {
        self.values.get(key).unwrap_or(&Value::Null)
    }

    /// `isset($ctx[$key])`.
    fn is_set(&self, key: &str) -> bool {
        !self.value(key).is_null()
    }

    /// `! empty($ctx[$key])`.
    fn has(&self, key: &str) -> bool {
        truthy(self.value(key))
    }

    /// `$ctx[$key]`, which must be there.
    fn needed(&self, key: &str) -> &'a Value {
        if self.values.get(key).is_none() {
            self.warn(format!("Undefined array key \"{key}\""));
        }

        self.value(key)
    }

    /// `(string) $ctx[$key]`.
    fn text(&self, key: &str) -> String {
        self.read(self.needed(key))
    }

    /// The first of the keys that is set.
    fn first(&self, keys: &[&str]) -> Option<&'a Value> {
        keys.iter().map(|key| self.value(key)).find(|value| !value.is_null())
    }

    /// `$ctx[$key] ?? $default`.
    fn get(&self, key: &str, default: &str) -> String {
        self.first(&[key])
            .map_or_else(|| default.to_owned(), |value| self.read(value))
    }

    /// `$subject ?? $default`.
    fn subject_or(&self, default: &'a str) -> &'a str {
        self.subject.unwrap_or(default)
    }

    /// `$ctx[$key] ?? $subject ?? $default`.
    fn named(&self, key: &str, default: &str) -> String {
        self.get(key, self.subject.unwrap_or(default))
    }

    /// `! empty($ctx[$key]) ? $before.$ctx[$key].$after : ''`.
    fn part(&self, before: &str, key: &str, after: &str) -> String {
        if self.has(key) {
            format!("{before}{}{after}", self.text(key))
        } else {
            String::new()
        }
    }

    /// `isset($ctx[$key]) ? $before.$ctx[$key].$after : ''`.
    fn set_part(&self, before: &str, key: &str, after: &str) -> String {
        if self.is_set(key) {
            format!("{before}{}{after}", self.text(key))
        } else {
            String::new()
        }
    }

    /// [`part`](Self::part), for an amount that must be above zero.
    fn positive_part(&self, before: &str, key: &str, after: &str) -> String {
        if self.float(key) > 0.0 {
            self.part(before, key, after)
        } else {
            String::new()
        }
    }

    /// [`part`](Self::part), with a space for each `_`.
    fn words_part(&self, before: &str, key: &str, after: &str) -> String {
        if self.has(key) {
            format!("{before}{}{after}", self.text(key).replace('_', " "))
        } else {
            String::new()
        }
    }

    /// `implode(', ', (array) $ctx[$key])`.
    fn list(&self, key: &str) -> String {
        items(self.value(key))
            .map(|item| self.read(item))
            .collect::<Vec<_>>()
            .join(", ")
    }

    /// `! empty($ctx[$key]) ? $before.implode(', ', (array) $ctx[$key]).$after : ''`.
    fn list_part(&self, before: &str, key: &str, after: &str) -> String {
        if self.has(key) {
            format!("{before}{}{after}", self.list(key))
        } else {
            String::new()
        }
    }

    /// `(float) ($ctx[$key] ?? 0)`.
    fn float(&self, key: &str) -> f64 {
        match self.value(key) {
            Value::Number(number) => number.as_f64().unwrap_or_default(),
            Value::String(text) => php::float_from_str(text),
            Value::Bool(true) => 1.0,
            _ => 0.0,
        }
    }

    /// `number_format((float) ($ctx[$key] ?? 0), 2)`.
    fn money(&self, key: &str) -> String {
        php::number_format(self.float(key), 2)
    }

    /// `number_format((int) ($ctx[$key] ?? 0))`.
    fn count(&self, key: &str) -> String {
        php::number_format(self.float(key).trunc(), 0)
    }
}

/// `(bool) $value`.
fn truthy(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_f64() != Some(0.0),
        Value::String(text) => !php::empty(Some(text)),
        Value::Array(items) => !items.is_empty(),
        Value::Object(map) => !map.is_empty(),
    }
}

/// The items of `(array) $value`.
fn items(value: &Value) -> impl Iterator<Item = &Value> {
    let (list, map, scalar) = match value {
        Value::Array(items) => (Some(items), None, None),
        Value::Object(map) => (None, Some(map), None),
        Value::Null => (None, None, None),
        value => (None, None, Some(value)),
    };

    list.into_iter()
        .flatten()
        .chain(map.into_iter().flat_map(|map| map.values()))
        .chain(scalar)
}

/// `isset($item[$key]) ? $item[$key] : null`.
fn set<'a>(item: &'a Value, key: &str) -> Option<&'a Value> {
    item.get(key).filter(|value| !value.is_null())
}
