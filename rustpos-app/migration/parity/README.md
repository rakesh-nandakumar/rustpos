# Parity: the answer key

A **scenario** describes one business action: who does it, when, against which fixture data, and which calls are made in which order. The PHP app runs it and records a **golden** file: what each call returned (or threw), every row inserted, updated or deleted, mail sent and jobs queued. Later the Rust app runs the same scenario, and `tools/parity` compares its record with the golden. Zero differences is the bar (guarantee G3).

Golden files are the answer key. Agents never edit them. Only `run-php.php record` writes them.

## Layout

| Path | What |
|---|---|
| `fixtures/<name>/` | Frozen database dumps scenarios run against (`schema.sql`, `data.sql`, `SHA256SUMS`, `FIXTURE.md`) |
| `scenarios/<wave>/<area>/<name>.json` | Scenarios, grouped by wave (`F`, `W1`…`W10`) |
| `golden/php/<scenario id>.json` | What PHP did |
| `flows/<wave>.md` | The rules each wave must keep, with sources; scenarios are written from these |
| `coverage/<engine>.json` | Covered and uncovered lines and branches per PHP file (last `cover` run) |
| `../tools/parity/load-fixture.sh` | Loads a fixture into `vellix_point_parity` and its numbered copies (`COPIES`, default 4) |
| `../tools/parity/run-php.php` | Runs scenarios on PHP: `record`, `check`, `twice`, `cover` |
| `../tools/get-coverage-tools.sh` | Downloads PCOV and Xdebug (needed once, for `cover`) |

## Running

```bash
cd rustpos-app/migration
bash tools/parity/load-fixture.sh demo
php tools/parity/run-php.php ../../point-filament twice  parity/scenarios   # same result twice?
php tools/parity/run-php.php ../../point-filament record parity/scenarios   # writes new goldens only
php tools/parity/run-php.php ../../point-filament check  parity/scenarios   # compare with goldens
php tools/parity/run-php.php ../../point-filament cover  parity/scenarios   # lines reached (PCOV)
php tools/parity/run-php.php ../../point-filament cover  parity/scenarios --engine=xdebug   # lines and branches
```

Scenarios run in parallel, one per database copy (`--jobs=N`, default 4). A run needs about 100 MB of memory, or 250 MB with Xdebug. PCOV is for the quick loop; the coverage gate (guarantee G2) uses Xdebug, because PCOV can't see branches.

The databases are on the private MySQL 8 (`bash tools/mysql8.sh start`, port 3307). A golden that differs is never overwritten unless `--force` is given, and that is the owner's call.

## Scenario format

```json
{
  "id": "W4/cart-discount/percentage-capped",
  "fixture": "demo",
  "tenant": "vellix",
  "actor": "admin@vellix.com",
  "branch": 1,
  "session": { "pos_till_id": 1 },
  "now": "2026-06-15 10:00:00",
  "seed": 1,
  "setup": [
    { "call": "App\\Models\\Promotions\\CartDiscount::create", "args": [{ "name": "..." }] }
  ],
  "steps": [
    { "call": "App\\Services\\CartDiscountService@computeDiscount", "args": [{ "$ref": "setup.0.result" }, 5000] }
  ],
  "mask": ["db.queued_sales.inserted.*.token"]
}
```

| Field | Meaning |
|---|---|
| `id` | Same as the file path under `scenarios/`, without `.json` |
| `tenant`, `actor` | Tenant slug, and the user's email. The user is set without login side effects. |
| `central` | Instead of `actor`: a central admin's email. The steps run in the landlord's panel, without a tenant. |
| `rejections` | `true` records every message, the reason and the facts of a refused checkout, and not only its first message |
| `branch`, `session` | Current branch (`CurrentContext::setBranch`) and session values |
| `now` | Frozen clock, in UTC: PHP's `now()` and the database's `NOW()` |
| `seed` | Seeds `mt_rand` (default 1) |
| `setup` | Calls that prepare data. Only PHP runs them: the golden keeps the rows they changed, and the Rust runner puts those rows back. So a setup may use code that isn't ported yet. It must not throw. |
| `steps` | The calls under test. Their results, and the rows they changed after the setup, are compared. |
| `steps[].call` | `Class@method` resolves the class from the container. `Class::method` is a static call. |
| `steps[].now`, `setup[].now` | Moves the frozen clock (UTC) before this call. The steps start at the scenario's `now`. |
| `steps[].args` | A list (positional) or an object (named arguments). Values are JSON, or one of the special forms below. |
| `mask` | Dot paths (`*` matches any key) whose values are replaced with `"<masked>"`, for values that are random by design. Use sparingly and give the reason in the scenario's file name or id. |

Special argument forms:

| Form | Becomes |
|---|---|
| `{"$ref": "0.result.id"}` | A value from an earlier step's result (`data_get` path). `setup.0.result.id` reads a setup call's result. |
| `{"$model": "App\\Models\\User", "where": {"email": "..."}}` | First matching model, ordered by key |
| `{"$query": "SELECT id FROM ... LIMIT 1", "bindings": []}` | First column of the first row. Write SQL that works on MySQL and PostgreSQL. |
| `{"$new": "Class", "args": {...}}` | `new Class(...args)` |
| `{"$carbon": "2026-06-15 09:00:00"}` | A Carbon date |

## Golden format

```json
{
  "id": "...",
  "setup": { "results": [...], "db": {...}, "next_ids": { "<table>": 12 } },
  "steps": [ { "result": ... } | { "exception": { "class": "...", "message": "...", "errors": {...} } } ],
  "db":   { "<table>": { "inserted": [row, ...], "updated": [{"key": {...}, "changes": {"col": [before, after]}}], "deleted": [row, ...] } },
  "mail": [ { "to": ["..."], "subject": "..." } ],
  "jobs": [ { "class": "...", "count": 1 } ],
  "files": { "<disk>/<path>": { "bytes": 5, "sha1": "..." } }
}
```

- Steps stop at the first exception.
- Results: models become `{"$model": class, "attributes": {...raw...}, "relations": {...}}`. Dates become `Y-m-d H:i:s`, enums their value, other objects `{"$object": class, "props": {...}}`. PHP floats are written with full precision (`10.0` stays `10.0`).
- `db` lists every table whose rows changed. All tables are compared before and after, so changes made by foreign keys (`ON DELETE CASCADE`, `SET NULL`) are recorded too. Framework tables (`cache`, `cache_locks`, `sessions`, `jobs`, `job_batches`, `failed_jobs`) are left out. Rows are raw database values, ordered as the database returns them.
- `files` lists what the run stored. Every disk is an empty folder during a run, so point-filament's own `storage/` is never touched.
- New row ids are identical across runs and apps, because each run resets `AUTO_INCREMENT` on the tables it wrote to.

## Deterministic values (the Rust runner must do the same)

| What | Sequence |
|---|---|
| UUIDs | `00000000-0000-4000-8000-000000000001`, `…002`, … (one counter shared with the next two rows) |
| ULIDs | `01J` + the counter, zero-padded to 26 characters |
| Random strings of length n | `sprintf('%08d', counter)` repeated, cut to n |
| `mt_rand` | Seeded with `seed` |

Values from `random_int()` / `random_bytes()` can't be seeded. Mask those fields.

## Comparing PHP and Rust (`tools/parity`, built with the first Rust worked example)

The comparison is exact, with three rules:
- **Numbers:** a JSON number and a numeric string are equal when their decimal values are equal (`"10.50"` = `10.5`). This applies only to numeric database columns and to numeric results, never to formatted text.
- **Booleans:** `true`/`false` equal `1`/`0` in `tinyint(1)` columns.
- **JSON columns:** compared as parsed JSON.
