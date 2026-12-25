use app::services::stock_exceptions::{InsufficientStockException, StockReferenceException};
use app::support::exceptions;
use laravel::model::ModelNotFound;
use laravel::validation::InvalidInput;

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
        let class = match *model {
            "Branch" => "Branch".to_owned(),
            "Customer" => format!("Customers\\{model}"),
            "Product" | "ProductBundle" => format!("Catalog\\{model}"),
            "CreditNote" => format!("Returns\\{model}"),
            "ExpenseCategory" | "OtherIncomeCategory" | "Expense" | "OtherIncome" => format!("Finance\\{model}"),
            "Invoice" | "InvoiceItem" | "PosSession" | "Quotation" | "Repair" => format!("Sales\\{model}"),
            _ => format!("Inventory\\{model}"),
        };
        // PHP only names the key after `find()`. Its till shift is looked for with `whereKey()`.
        let key = key
            .as_deref()
            .filter(|_| class != "Sales\\PosSession")
            .map_or_else(|| ".".to_owned(), |key| format!(" {key}"));

        return exceptions::exception(
            "Illuminate\\Database\\Eloquent\\ModelNotFoundException",
            format!("No query results for model [App\\Models\\{class}]{key}"),
        );
    }
    let aborted = match error.status().as_u16() {
        403 | 422 if error.downcast_ref::<InvalidInput>().is_none() => {
            "Symfony\\Component\\HttpKernel\\Exception\\HttpException"
        }
        404 => "Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException",
        _ => return error,
    };

    exceptions::exception(aborted, "")
}
