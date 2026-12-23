//! The exceptions point-filament throws, so that callers, screens and the parity runner see the
//! same class and message on both apps.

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
    error.downcast_ref::<Exception>().is_some_and(|exception| exception.class == class)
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
