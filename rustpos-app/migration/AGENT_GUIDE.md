# Agent guide: point-filament → rustpos-app

Read this before any packet. `../AGENTS.md` and `.agents/skills/` still apply.

## Ground rules

1. PHP is frozen. Never edit anything under `point-filament/`. If PHP looks wrong, port what it does and report it.
2. Match PHP's behaviour exactly, including rounding, ordering, null handling, and messages.
3. Answer-key files are read-only. A failing answer key means the Rust code is wrong, or the key goes to a reviewer.
4. Never leave a `TODO`, a skipped test, or an `unwrap()` on user input behind.
5. Mark a ledger row `converted`, never `done`. Only CI writes `done`.
6. Report in ten lines or fewer: what you converted, which gates ran, what failed. Say so plainly if you skipped something.
7. Fail twice on one packet, then stop and hand it back.

Money, stock, locking, tenancy, and security code is written by OPUS only. Other models may display it, never compute or write it.
Stop and hand the packet back if it turns out to need that.

## The two databases

| Connection | Holds | Who changes its schema |
| --- | --- | --- |
| `shared` (default) | Everything the PHP app owns | PHP only |
| `rustpos_runtime` | Rust's sessions, cache, jobs, features, and migration records | Rust |

- `migrate`, `migrate:fresh`, and `db:seed` are refused unless you pass `--database rustpos_runtime` (`src/support/schema_guard.rs`).
- `database/schema/shared-schema.sql` is the PHP schema. Tests build their own copy from it. Do not edit it by hand.
- `database/fixtures/reference.sql` is the seeded reference data, with credentials replaced. Every login's password is `password`.
- Never copy rows from `point-filament/database/seeders/data/` or `ribundu-data/` into code, tests, or fixtures. They hold real people's data.

## Dates: the trap

PHP does **not** store UTC. `IdentifyTenant` sets PHP's timezone to the tenant's own (`locale.timezone`), so web requests
write tenant-local wall-clock time into `created_at` and every other date column. Console commands, queued jobs, and Master Control never run
that middleware, so they write UTC into the same columns.

The framework does the opposite: `laravel::now()` is UTC, and `Timestamp` fields named `created_at` / `updated_at` fill themselves in UTC.

- Do not use `Timestamp` or `laravel::now()` for a column on the `shared` connection. Use the tenant clock that Step 4 provides.
- The `shared` connection sets the session's `time_zone` to `SYSTEM`, as PHP leaves it, so `TIMESTAMP` columns convert the same way for both apps.
- Times keep whole seconds.

## Local setup

- MySQL 8.4 on `127.0.0.1:3306`, user and password `pos`. PHP uses `pos_scratch`, Rust tests use `rustpos_test_*`.
- Gates: `cargo fmt --check`, `cargo clippy --all-targets -- -D warnings`, `cargo test`, `npm run types:check`, `php tools/ledger check`.
