//! Queries on the database shared with point-filament.

use laravel::db::{self, Builder, Connection, Transaction};

/// The name of point-filament's database connection, set up in `config/database.rs`.
pub const SHARED: &str = "shared";

/// Laravel's `DB::connection()`.
pub fn connection() -> laravel::Result<Connection> {
    db::connection(SHARED)
}

/// Laravel's `DB::table($table)`: no tenant, branch or soft-delete scope applies.
pub fn table(name: &str) -> Builder {
    db::table(name.to_owned()).connection(SHARED)
}

/// Laravel's `DB::transaction($callback)`. Nested calls are savepoints, as in PHP.
pub async fn transaction<T, F>(callback: F) -> laravel::Result<T>
where
    F: AsyncFnOnce(&mut Transaction<'_>) -> laravel::Result<T>,
{
    connection()?.transaction(callback).await
}
