//! `App\Services\Pos\QueuedSaleAlert`: tells the people who can fix a refused sale that there is
//! one.
//!
//! Such a sale is money and stock that left the shop without an invoice, so everyone in the
//! workspace who may resolve it gets a message in the panel's bell.

use crate::bell_notifications::Message;
use crate::models::User;
use crate::models::sales::QueuedSale;
use crate::support::php;
use crate::tenancy::Scoped;

pub const RESOLVE_PERMISSION: &str = "pos_sync_issues.resolve";

/// Never fails: the sale is stored safely by now, and a message that can't be sent must not hide
/// why it was refused.
pub async fn raise(sale: &QueuedSale) {
    if let Err(error) = send(sale).await {
        laravel::report(error);
    }
}

async fn send(sale: &QueuedSale) -> laravel::Result<()> {
    let recipients = recipients().await?;
    if recipients.is_empty() {
        return Ok(());
    }

    let cashier = match sale.user_id {
        Some(id) => User::scoped().await?.find(id).await?,
        None => None,
    };
    let who = cashier.map_or_else(|| "A cashier".to_owned(), |cashier| cashier.name);
    let error = sale.error.as_deref().filter(|error| !php::empty(Some(error)));
    let body = format!(
        "{who}'s sale {} could not be posted: {}",
        super::name_of(sale),
        error.unwrap_or("unknown reason")
    );

    Message::warning("A till sale needs review", &body)
        .send_to(&recipients)
        .await
}

async fn recipients() -> laravel::Result<Vec<User>> {
    let mut recipients = Vec::new();
    for user in User::scoped().await?.get().await? {
        if user.is_active() && user.has_permission_to(RESOLVE_PERMISSION).await? {
            recipients.push(user);
        }
    }

    Ok(recipients)
}
