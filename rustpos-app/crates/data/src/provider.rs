use laravel::config::{Config, Env};
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

/// Adds this crate's configuration sections and model listeners to the application, which finds
/// only those of its own crate by itself.
#[derive(Clone, Copy, Debug)]
pub struct DataServiceProvider;

impl ServiceProvider for DataServiceProvider {
    fn config(&self, config: &mut Config, env: &Env) {
        config.discover(env!("CARGO_CRATE_NAME"), env);
    }

    fn register(&self, app: &mut Registrar) {
        app.discover(env!("CARGO_CRATE_NAME"));
    }
}
