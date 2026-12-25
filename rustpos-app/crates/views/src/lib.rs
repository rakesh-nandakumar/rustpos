//! What the views made from point-filament's Blade files need: PHP's texts, truth and comparisons
//! as filters and tests, and the HTML of Filament's components as functions.
//!
//! With [`ViewsServiceProvider`] registered, `laravel::view::view("invoices.print.a4", data)`
//! renders the template that `migration/tools/blade-to-jinja.php` made from
//! `invoices/print/a4.blade.php`. `resources/views/CONVERTING.md` lists the vocabulary.

mod components;
mod filters;
mod functions;
pub mod json;
pub mod php;
mod tests;

use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use minijinja::value::ValueKind;
use minijinja::{AutoEscape, Environment, Error, ErrorKind, Output, State, Value};

pub struct ViewsServiceProvider;

impl ServiceProvider for ViewsServiceProvider {
    fn register(&self, app: &mut Registrar) {
        app.views().minijinja(configure);
    }
}

/// Adds the views' vocabulary to an environment that has the framework's helpers.
pub fn configure(environment: &mut Environment<'static>) {
    // PHP swallows the newline after `?>`, and Blade's tags and comments end in one.
    environment.set_trim_blocks(true);
    environment.set_keep_trailing_newline(true);
    environment.set_formatter(print);
    filters::add(environment);
    tests::add(environment);
    functions::add(environment);
    components::add(environment);
}

/// Blade's `{{ $value }}`, and `{!! $value !!}` for a value marked as safe.
fn print(output: &mut Output<'_>, state: &State<'_, '_>, value: &Value) -> Result<(), Error> {
    match value.kind() {
        ValueKind::Undefined => return Err(Error::from(ErrorKind::UndefinedError)),
        ValueKind::Seq | ValueKind::Map => {
            return Err(Error::new(
                ErrorKind::BadSerialization,
                "a list has no text: PHP can't print it either",
            ));
        }
        _ => {}
    }
    let text = php::text(value);
    if state.auto_escape() == AutoEscape::None || value.is_safe() || value.as_object().is_some() {
        output.write_str(&text)?;
    } else {
        output.write_str(&php::escape(&text))?;
    }

    Ok(())
}
