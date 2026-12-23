//! How long a customer's phone and names may be: `Customer::phoneMaxLength()`,
//! `CustomerContact::phoneMaxLength()` and `CustomerContact::nameMaxLength()`.
//!
//! They aren't on the models, because `column_width` isn't in the models' crate.

use crate::column_width;
use crate::models::customers::{Customer, CustomerContact};

/// `Customer::phoneMaxLength()`.
pub async fn customer_phone() -> laravel::Result<i64> {
    column_width::of("customers", "phone", Customer::PHONE_MAX).await
}

/// `CustomerContact::phoneMaxLength()`.
pub async fn contact_phone() -> laravel::Result<i64> {
    column_width::of("customer_contacts", "phone", CustomerContact::PHONE_MAX).await
}

/// `CustomerContact::nameMaxLength()`.
pub async fn contact_name() -> laravel::Result<i64> {
    column_width::of("customer_contacts", "name", CustomerContact::NAME_MAX).await
}
