//! PHP's functions and Laravel's collection methods as filters.

pub mod lists;
mod numbers;
mod scripts;
pub mod texts;
mod values;

use minijinja::Environment;

pub fn add(environment: &mut Environment<'_>) {
    values::add(environment);
    numbers::add(environment);
    texts::add(environment);
    lists::add(environment);
    scripts::add(environment);
}
