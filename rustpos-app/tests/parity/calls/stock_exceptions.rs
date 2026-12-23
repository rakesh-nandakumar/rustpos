use app::services::stock_exceptions::{InsufficientStockException, StockReferenceException};
use app::support::exceptions;

/// The stock exceptions carry data, so each is a type of its own. The runner compares the class and
/// message, which this gives it.
pub fn by_class(error: laravel::Error) -> laravel::Error {
    if let Some(exception) = error.downcast_ref::<InsufficientStockException>() {
        return exceptions::exception(InsufficientStockException::PHP_CLASS, &exception.message);
    }
    if let Some(exception) = error.downcast_ref::<StockReferenceException>() {
        return exceptions::exception(StockReferenceException::PHP_CLASS, &exception.message);
    }

    error
}
