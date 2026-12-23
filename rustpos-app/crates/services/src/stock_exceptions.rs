//! `App\Exceptions\InsufficientStockException` and `App\Exceptions\StockReferenceException`. Their
//! callers use the data they carry, so each is a type of its own: catch one with
//! `error.downcast_ref::<InsufficientStockException>()`, not with `exceptions::is`.

use data::support::php;
use laravel::errors::Status;
use serde_json::{Value, json};

/// A movement would take more stock than the branch has.
#[derive(Clone, Debug, PartialEq, thiserror::Error, Status)]
#[error("{message}")]
#[status(422)]
pub struct InsufficientStockException {
    pub branch_id: u64,
    pub product_id: u64,
    pub available: f64,
    pub requested: f64,
    pub message: String,
}

impl InsufficientStockException {
    pub const PHP_CLASS: &'static str = "App\\Exceptions\\InsufficientStockException";

    /// With PHP's default message.
    pub fn new(branch_id: u64, product_id: u64, available: f64, requested: f64) -> Self {
        let message = format!(
            "Insufficient stock for product #{product_id} at branch #{branch_id} (available {}, requested {}).",
            php::float_to_string(available),
            php::float_to_string(requested),
        );

        Self {
            branch_id,
            product_id,
            available,
            requested,
            message,
        }
    }

    pub fn with_message(self, message: impl Into<String>) -> Self {
        Self {
            message: message.into(),
            ..self
        }
    }

    /// The JSON of PHP's `render()`, which answers with a 422.
    pub fn body(&self) -> Value {
        json!({
            "message": self.message,
            "error": "insufficient_stock",
            "context": {
                "branch_id": self.branch_id,
                "product_id": self.product_id,
                "available": self.available,
                "requested": self.requested,
            },
        })
    }
}

/// A sale, return or damage names a lot or a serial that doesn't exist or doesn't fit the product.
#[derive(Clone, Debug, PartialEq, Eq, thiserror::Error)]
#[error("{message}")]
pub struct StockReferenceException {
    /// The form field to show the message on.
    pub field: &'static str,
    pub product_id: Option<u64>,
    pub message: String,
}

impl StockReferenceException {
    pub const PHP_CLASS: &'static str = "App\\Exceptions\\StockReferenceException";
    pub const FIELD_SERIAL: &'static str = "serial_ids";
    pub const FIELD_LOT: &'static str = "stock_batch_id";
    pub const FIELD_EXPIRY: &'static str = "expiry_date";

    pub fn lot(product_id: Option<u64>, message: impl Into<String>) -> Self {
        Self::on(Self::FIELD_LOT, product_id, message)
    }

    pub fn serial(product_id: Option<u64>, message: impl Into<String>) -> Self {
        Self::on(Self::FIELD_SERIAL, product_id, message)
    }

    pub fn expiry(product_id: Option<u64>, message: impl Into<String>) -> Self {
        Self::on(Self::FIELD_EXPIRY, product_id, message)
    }

    fn on(field: &'static str, product_id: Option<u64>, message: impl Into<String>) -> Self {
        Self {
            field,
            product_id,
            message: message.into(),
        }
    }
}
