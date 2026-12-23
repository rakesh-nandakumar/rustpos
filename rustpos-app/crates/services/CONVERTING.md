# Converting a service (`app/Services`, `app/Support`, model methods)

Read `migration/AGENT_GUIDE.md` first. The worked example is `crates/data/src/services/document_number_service.rs` (PHP: `app/Services/DocumentNumberService.php`), with its parity adapter `tests/parity/calls/document_number_service.rs`.

## Where code goes

| PHP | Rust |
|---|---|
| `App\Services\InvoiceService` | `crates/services/src/invoice_service.rs` |
| `App\Services\Pos\PosCheckoutService` | `crates/services/src/pos/pos_checkout_service.rs` |
| A service that a model's hooks call: `CostTracking`, `SupplierPricing`, `ProductBarcodes`, `ProductTrackingSettings`, `PriceSettings`, `PosSettings`, `AppSettings`, `PermissionCatalog`, `AuditLog`, `CardMachineService`, `StorageConfig`, `TenantStorage`, `DocumentNumberService` | `crates/data/src/services/…` (re-exported, so callers in `services` still write `crate::cost_tracking`) |
| `App\Support\Pricing\PriceLevels` | `crates/data/src/support/pricing/price_levels.rs` |
| A model's own methods | The hand-written part of that model's file, below `// @end-generated`. Delete the `TODO(port)` line when it's done. |
| `App\Services\CurrentContext` | Done: `crates/data/src/tenancy/context.rs` |

One module per PHP class, named in snake case. A class with no state becomes free functions (`invoice_service::cancel(..)`). A class built with data (a DTO, a planner) becomes a struct with methods.

`crates/data` takes over a minute to compile, because it holds 135 models. `crates/services` takes seconds. Put code in `services` unless a model needs it, and finish your `data` edits in few, large steps.

## Names and signatures

Other agents call your functions before they exist, so signatures follow from the PHP:

1. The name is the PHP method name in snake case.
2. The parameters are the PHP parameters, in the same order. Leave out injected services.
3. Every function that reaches the database, directly or not, is `async` and returns `laravel::Result<T>`. A pure calculation is a plain function.
4. Types:

| PHP | Rust parameter | Rust return |
|---|---|---|
| `int $productId` (an id) | `u64` | `u64` |
| `?int $branchId` | `Option<u64>` | `Option<u64>` |
| `int` count | `i64` | `i64` |
| `float` | `f64` | `f64` |
| `string` / `?string` | `&str` / `Option<&str>` | `String` / `Option<String>` |
| `Invoice $invoice` that the function only reads | `&Invoice` | `Invoice` |
| `Invoice $invoice` that the function changes | `&mut Invoice` | |
| `array` with known keys | `&InvoiceData` (a struct with those keys, `Option` where PHP uses `?? null`) | a struct |
| `array` list | `&[Line]` | `Vec<Line>` |
| `Collection<Model>` | `&[Model]` | `Vec<Model>` |
| `Carbon` | `civil::DateTime` / `civil::Date` | same |

   Derive `Clone, Debug, Default, Serialize, Deserialize` on data structs and keep PHP's key names as field names, so parity scenarios decode into them. Add `#[serde(default)]` to the struct.
5. Default parameters: pass `Option`, or add a second function `name_with(..)` when most callers use the default.

**You need a function that isn't ported yet?** If another package owns its class, add the module with only that function, with the signature these rules give, and the body `exceptions::not_ported("App\\Services\\Class@method")`. The owner fills it in. Never port a class that isn't yours, and never write a second copy.

## Money, quantities and rounding

PHP calculates in floats and rounds with `round()`. Port that exactly: a "cleaner" decimal calculation gives other cents.

- Read a decimal column into a calculation with `php::float(&model.total)`. Write a result with `php::decimal(value)?`.
- `round($x, 2)` is `php::round(x, 2)`. Never use `f64::round` or `Decimal::round`.
- Keep the order of additions and multiplications, and every intermediate `round`. `a * b / 100` is not `a * (b / 100)`.
- `$a ?: $b` is not `$a ?? $b`. `0`, `0.0`, `''`, `'0'`, `[]` and `null` are all falsy. Use `php::empty` or write the comparison out.
- `(int) $x` on a float cuts off the fraction (`x as i64`). `(int) '12abc'` is 12: `php::int`.
- `==` between a number and a string compares numbers. Look at what the values really are.
- `number_format` is `php::number_format`.

## Queries

- Every query on a tenant's model starts with `Model::scoped().await?`. This is PHP's `Model::query()` with all of its global scopes.
- `Model::find($id)` is `Model::scoped().await?.find(id).await?`. **Never** use the generated `Model::query()`, `Model::find()`, `Model::all()`, `first_or_create()` and so on: they skip the scopes. A test rejects them.
- `withoutGlobalScope(TenantScope::class)` and the like: `Model::scoped_without(Without { tenant: true, ..Default::default() })`. `withoutGlobalScopes()`: `Model::unscoped()`. `withTrashed()`: `Model::with_trashed()`.
- `DB::table('x')` is `shared::table("x")`. It has no scopes in PHP either.
- `whereHas`, `with`, `withSum` and so on: see the framework docs (`model-relationships.md`). A relation loaded through `with` doesn't get the related model's *branch* scope; the generated comment on the relation says when PHP applies one.
- Read `queries.md` and `models.md` before you write a query you haven't written here before.

## Writes

- `Model::create([...])` is `create!(Model { .. })`; `$model->update([...])` is `update!(model { .. })`. The hooks fill in the tenant, branch, user and time columns.
- **Bulk updates and `increment()`** skip hooks in both apps, but Eloquent still sets `updated_at`. Add it: `query.update(stamps::touch(values!{ .. }))`.
- `$model->delete()` on a soft-deleted model is `model.trash().await?`.
- `now()` is `clock::now()`, and `today()` is `clock::today()`. **Never store `laravel::now()`**: PHP stores local time.
- JSON columns are `PhpJson`.

## Transactions and locks

- `DB::transaction(fn () => ..)` is `shared::transaction(async |_| { .. })`. Queries inside it join the transaction by themselves.
- `lockForUpdate()` is `.lock_for_update()`. Take the same locks in the same order as PHP, or the two apps can deadlock.
- `DB::afterCommit` is `db::after_commit` (see `database.md`).

## Errors

| PHP | Rust |
|---|---|
| `throw new RuntimeException($m)` | `Err(exceptions::runtime(m))` |
| `throw new InvalidArgumentException($m)` | `Err(exceptions::invalid_argument(m))` |
| `ValidationException::withMessages(['x' => $m])` | `Err(exceptions::invalid("x", m))` |
| An own class, `throw new CheckoutRejected($m)` | `Err(exceptions::exception("App\\Exceptions\\CheckoutRejected", m))`; if it carries data, its own `thiserror` type |
| `catch (CheckoutRejected $e)` | `exceptions::is(&error, "App\\Exceptions\\CheckoutRejected")` |

Copy each message letter for letter. Users and tests see it.

## Prove it

1. `cargo check -p rustpos-services --message-format short` while you work. The PHP tests in `point-filament/tests` that name your class (`grep -rl`) show the intended rules and good cases for scenarios.
2. Add `tests/parity/calls/<class>.rs` with a line per public method, and register it in `calls/mod.rs`. Return a model with `args::model(&row)`.
3. Write scenarios in `migration/parity/scenarios/<wave>/<class>/<name>.json`: at least one per public method that writes, one per branch that changes money or stock, and one per exception. `migration/parity/README.md` has the format, and `migration/schema/demo-data.*.sql` has the data. Prefer a few scenarios with many steps: each step's result is compared.

   Put everything that only prepares data in `setup`, never in `steps`. PHP runs the setup, and the Rust runner puts the resulting rows back, so a setup may call any PHP class or model, ported or not: `App\\Models\\X::create`, `App\\Services\\GrnService@confirm`. Point to its results with `{"$ref": "setup.0.result"}`.
4. Record PHP's answers (from `rustpos-app/migration`): `php tools/parity/run-php.php ../../point-filament record parity/scenarios/<wave>/<class>`. The golden files are PHP's answers. **Never edit one, and never use `--force`.** If a scenario itself is wrong, delete that golden, fix the scenario and record again.
5. See what your scenarios miss: `php tools/parity/run-php.php ../../point-filament cover parity/scenarios/<wave>/<class> --for=app/Services/<Class>.php` lists the PHP lines that no scenario reaches. Add scenarios until only lines are left that can't be reached (name them in your report).
6. `PARITY=<wave>/<class> cargo test --test parity -- --nocapture`. Every scenario must say `PASS`.

If PHP's behaviour looks like a bug, copy it anyway and report it.

## Working next to other agents

Each package works in its own copy of the code, so nobody breaks anybody else's build. `migration/packages.tsv` says which package owns each PHP class; `php migration/tools/package.php <package>` lists yours with sizes.

```bash
cd rustpos-app
php migration/tools/work.php open C-catalogue      # makes .work/C-catalogue; edit code only there
php migration/tools/work.php sync C-catalogue      # merges what others published into your copy
php migration/tools/work.php publish C-catalogue   # syncs, checks that everything compiles, copies your work to the main folder
```

- Run `cargo` inside your copy. Edit Rust code only there. Scenarios and golden files are written straight to the main folder's `migration/parity/`, and both runners read them there.
- Publish early and often: after each class that compiles, even before its scenarios pass, so that others can call it. Sync before you start a class.
- Edit only the files of your own package, plus one line in a `mod.rs` or `calls/mod.rs`. Every public function that others may call keeps the signature that the rules above give.
- An edit in `crates/data` makes your next test build slow (about a minute). Collect your edits there and check them with `cargo check -p rustpos-data` first.
- Builds of different agents wait for each other ("Blocking waiting for file lock"). That's normal. Give cargo commands a timeout of 10 minutes, or run them in the background. Don't start a second target folder: memory and disk are short.
- Don't run `cargo clean`, `cargo fmt` on the whole workspace (`rustfmt <your files>` is fine), or any git command that changes something.
- The databases are on MySQL 8, port 3307 (`bash migration/tools/mysql8.sh start` if it's down; never stop it). Use only the `*_parity` ones, and only through the two runners, which wait for each other by themselves. To look at data: `migration/tools/.bin/mysql8/mysql-8.0.46-winx64/bin/mysql -uroot -h127.0.0.1 -P3307 vellix_point_scratch -e "SELECT .."`.
- Never touch `C:\Users\rakes\Desktop\point-filament` (the owner's other copy). The source is `rustpos/point-filament`, and it's read-only.

## Hand back

Publish first. Then report in under 250 words: classes ported, scenarios passing out of the total, PHP lines that no scenario reaches, functions you left as `not_ported` or `TODO(port)`, and any PHP that looked wrong (file and line).
