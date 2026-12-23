//! point-filament's own settings that ported code reads: `config/app.php`, `config/tenancy.php`
//! and the prefix of its cache.

use laravel::config::Section;

/// What `config/app.php` and `config/cache.php` say in point-filament.
#[derive(Clone, Debug, Section)]
pub struct PhpApp {
    /// `config('app.locale')`.
    #[env("APP_LOCALE", default = "en")]
    pub locale: String,

    /// `config('cache.prefix')`: `CACHE_PREFIX` of point-filament, or its `APP_NAME` as a slug
    /// followed by `-cache-`. Rust deletes PHP's cache keys, so both apps must agree on it.
    #[env("PHP_CACHE_PREFIX", default = "laravel-cache-")]
    pub cache_prefix: String,
}

impl PhpApp {
    /// `config('app.timezone')`, which point-filament doesn't read from the environment.
    pub const TIMEZONE: &'static str = "UTC";
}

/// `config/tenancy.php`.
#[derive(Clone, Debug, Section)]
pub struct Tenancy {
    /// `path` or `subdomain`.
    #[env("TENANCY_ROUTING", default = "path")]
    pub routing: String,

    #[env("TENANCY_CENTRAL_DOMAINS", default = "admin.localhost,localhost,127.0.0.1")]
    central_domains: String,

    #[env("TENANCY_CENTRAL_DOMAIN", default = "admin.localhost")]
    pub central_domain: String,

    #[env("TENANCY_CENTRAL_PREFIX", default = "admin")]
    pub central_prefix: String,

    #[env("TENANCY_APP_DOMAIN", default = "localhost")]
    pub app_domain: String,

    #[env(
        "TENANCY_RESERVED_SLUGS",
        default = "admin,storage,build,up,impersonate,migrate,seed,pin-login,images,vendor,css,fonts,js"
    )]
    reserved_slugs: String,

    #[env("TENANCY_STORAGE_PREFIX", default = "tenants")]
    pub storage_prefix: String,
}

impl Tenancy {
    /// `config('tenancy.central_domains')`.
    pub fn central_domains(&self) -> Vec<&str> {
        list(&self.central_domains)
    }

    /// `config('tenancy.reserved_slugs')`.
    pub fn reserved_slugs(&self) -> Vec<&str> {
        list(&self.reserved_slugs)
    }
}

/// `array_filter(array_map('trim', explode(',', $text)))`.
fn list(text: &str) -> Vec<&str> {
    text.split(',')
        .map(str::trim)
        .filter(|item| !item.is_empty() && *item != "0")
        .collect()
}
