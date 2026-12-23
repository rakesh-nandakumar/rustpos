use app::services::stock_exceptions::{InsufficientStockException, StockReferenceException};
use app::support::exceptions;
use laravel::model::ModelNotFound;

/// Errors that aren't an `Exception` with a PHP class. The runner compares the class and message,
/// which this gives them.
pub fn by_class(error: laravel::Error) -> laravel::Error {
    if let Some(exception) = error.downcast_ref::<InsufficientStockException>() {
        return exceptions::exception(InsufficientStockException::PHP_CLASS, &exception.message);
    }
    if let Some(exception) = error.downcast_ref::<StockReferenceException>() {
        return exceptions::exception(StockReferenceException::PHP_CLASS, &exception.message);
    }
    if let Some(ModelNotFound { model, key }) = error.downcast_ref() {
        let namespace = match *model {
            "Invoice" | "InvoiceItem" => "Sales",
            _ => "Inventory",
        };
        let key = key.as_deref().unwrap_or_default();

        return exceptions::exception(
            "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
            format!("No query results for model [App\\Models\\{namespace}\\{model}] {key}"),
        );
    }
    if error.status() == 403 {
        return exceptions::exception("Symfony\\Component\\HttpKernel\\Exception\\HttpException", "");
    }

    error
}
