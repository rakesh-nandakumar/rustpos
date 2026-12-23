use laravel::config::{Config, Env};
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

/// Adds this crate's configuration sections and views to the application, which finds only those of
/// its own crate by itself.
#[derive(Clone, Copy, Debug)]
pub struct ServicesServiceProvider;

impl ServiceProvider for ServicesServiceProvider {
    fn config(&self, config: &mut Config, env: &Env) {
        config.discover(env!("CARGO_CRATE_NAME"), env);
    }

    fn register(&self, app: &mut Registrar) {
        app.views().namespace("services", laravel::embed!("resources/views"));
    }
}
