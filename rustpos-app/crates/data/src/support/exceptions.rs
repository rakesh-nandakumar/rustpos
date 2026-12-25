//! The exceptions point-filament throws, so that callers, screens and the parity runner see the
//! same class and message on both apps.

use laravel::db::DatabaseError;
use laravel::validation::InvalidInput;

/// A PHP exception by class name. It responds with a 500 like any uncaught PHP exception, unless
/// the caller turns it into a notification or a field error, as the PHP callers do.
#[derive(Clone, Debug, PartialEq, Eq, thiserror::Error)]
#[error("{message}")]
pub struct Exception {
    /// The fully qualified PHP class, such as `RuntimeException`.
    pub class: &'static str,
    pub message: String,
}

/// `throw new $class($message)`, for point-filament's own exception classes.
pub fn exception(class: &'static str, message: impl Into<String>) -> laravel::Error {
    Exception {
        class,
        message: message.into(),
    }
    .into()
}

/// What `PDOException::getMessage()` says for this MySQL error.
pub fn pdo_message(error: &DatabaseError) -> String {
    let DatabaseError::Database(server) = error else {
        return error.to_string();
    };
    let (Some(state), Some(number)) = (&server.code, server.mysql_errno) else {
        return error.to_string();
    };
    // From PDO's own list, which has no words for the other states.
    let name = match state.as_str() {
        "01000" => "Warning",
        "21S01" => "Insert value list does not match column list",
        "22001" => "String data, right truncated",
        "22003" => "Numeric value out of range",
        "22007" => "Invalid datetime format",
        "22012" => "Division by zero",
        "23000" => "Integrity constraint violation",
        "40001" => "Serialization failure",
        "42000" => "Syntax error or access violation",
        "42S02" => "Base table or view not found",
        "42S22" => "Column not found",
        "HY000" => "General error",
        _ => "<<Unknown error>>",
    };

    format!("SQLSTATE[{state}]: {name}: {number} {}", server.message)
}

/// `throw new RuntimeException($message)`.
pub fn runtime(message: impl Into<String>) -> laravel::Error {
    exception("RuntimeException", message)
}

/// `throw new InvalidArgumentException($message)`.
pub fn invalid_argument(message: impl Into<String>) -> laravel::Error {
    exception("InvalidArgumentException", message)
}

/// `throw new LogicException($message)`.
pub fn logic(message: impl Into<String>) -> laravel::Error {
    exception("LogicException", message)
}

/// `throw ValidationException::withMessages([$field => $message])`.
pub fn invalid(field: impl Into<String>, message: impl Into<String>) -> laravel::Error {
    InvalidInput::new().with(field, message).into()
}

/// Whether PHP's `catch ($class $e)` would catch `error`. It compares the class itself, so name
/// each subclass that the PHP `catch` also covers.
pub fn is(error: &laravel::Error, class: &str) -> bool {
    error
        .downcast_ref::<Exception>()
        .is_some_and(|exception| exception.class == class)
}

/// The PHP method that a call would need, but that nobody has ported yet.
#[derive(Clone, Copy, Debug, thiserror::Error)]
#[error("{0} isn't ported yet")]
pub struct NotPorted(pub &'static str);

/// Stands in for a PHP method that nobody has ported yet, so that its callers compile.
/// `migration/tools/progress.php` counts these: none may be left at the end.
pub fn not_ported<T>(method: &'static str) -> laravel::Result<T> {
    Err(NotPorted(method).into())
}
