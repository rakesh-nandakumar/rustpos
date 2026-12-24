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

/// `config('filesystems.disks.r2')`: the bucket for what the storage settings leave open.
#[derive(Clone, Debug, Section)]
pub struct R2 {
    #[env("CLOUDFLARE_R2_ACCESS_KEY_ID")]
    pub key: Option<String>,

    #[env("CLOUDFLARE_R2_SECRET_ACCESS_KEY")]
    pub secret: Option<String>,

    /// R2 has no regions. Without one, it's `auto`.
    #[env("CLOUDFLARE_R2_REGION")]
    pub region: Option<String>,

    #[env("CLOUDFLARE_R2_BUCKET")]
    pub bucket: Option<String>,

    /// The bucket's public host.
    #[env("CLOUDFLARE_R2_URL")]
    pub url: Option<String>,

    #[env("CLOUDFLARE_R2_ENDPOINT")]
    pub endpoint: Option<String>,
}

/// What the environment decides of `config/tenancy-purge.php`.
#[derive(Clone, Debug, Section)]
pub struct TenancyPurge {
    /// The days that a purged tenant's backup is kept.
    #[env("TENANT_PURGE_RETENTION_DAYS", default = 90)]
    pub retention_days: i64,

    /// The folder of point-filament's private files (`storage/app/private`). While both apps run,
    /// each must find the backups that the other one wrote. Without it, they go to the `local` disk.
    #[env("TENANT_PURGE_BACKUP_ROOT")]
    pub backup_root: Option<String>,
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
