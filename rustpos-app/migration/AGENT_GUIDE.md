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

## Answer key

`parity/scenarios/<wave>/*.yaml` say what to do; `parity/answers/` holds what PHP did. Never edit an answer by hand: CI runs every scenario on PHP again and fails when one differs.

```sh
php tools/parity record w3/        # run the scenarios whose name contains `w3/` on PHP and save the answers
php tools/parity coverage app/Services/GrnService   # after `record`: the PHP lines no scenario reached
php tools/parity check             # run them on Rust and list every difference
```

Every scenario starts from the shop in `parity/world.yaml`. Read it first: its names (`@case`, `@cashier`, `@main`) work everywhere.

```yaml
covers: [app/Services/GrnService.php]
as: cashier                  # a user from the shop, `guest`, or a list of permissions: [pos.access, pos.checkout]
branch: '@main'
cases:
  what should happen, in plain words:
    given:                   # rows only this case needs
      late: {tills: {identifier: TILL-00041, name: Imported till, branch_id: '@main'}}
    change:                  # changes to rows the shop already has
      tenant_settings#1: {invoice_vat_enabled: 1}
    fails: ValidationException   # only when the error is the point
    call: GrnService.confirm     # or several `steps`; `$1` is the first step's result
    args: {grn: '@late', confirmedByUserId: '@owner'}
```

- Lookup rows go by code: `@statuses:supplier/active`, `@payment_methods:cash`, `@roles:Cashier`.
- Arguments follow the PHP parameter names. An id becomes the model the parameter asks for; a map becomes the object.
- The default time is 02:15 in Colombo, which is still the day before in UTC. Keep it unless the case is about time.
- Read what was recorded. A scenario that passes for the wrong reason is worse than none.
