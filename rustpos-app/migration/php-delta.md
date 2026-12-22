# PHP changes since the freeze

Baseline: commit `9efc002`, `point-filament` tree `97a7837e0f21ec40f3373b49bf377bf0d5b44877`.
Check for drift with `git diff --stat 9efc002 -- point-filament`.

List every PHP bug fix made after the baseline, and tick it once Rust has it too.

| Date | PHP commit | Files | What changed | Mirrored in Rust |
| --- | --- | --- | --- | --- |

## Bugs found in the frozen PHP

Ported as they are unless the owner decides otherwise.

| # | Where | Problem |
| --- | --- | --- |
| 1 | `2026_05_31_021534_seed_missing_document_sequences`, `2026_11_11_103305_create_daily_sales_summary_view` | A fresh install fails on every engine tested. The first uses `CAST(… AS INTEGER)`, which MySQL 8.0, 8.4 and 9 reject. The second selects the same grouped expression twice, which MariaDB 10.6 to 11.8 reject under `ONLY_FULL_GROUP_BY`. |
| 2 | `routes/web.php`, `/clear` | Anyone can clear the application's caches without signing in. |
| 3 | `tests/Feature/Tenancy/AccessControlSeederTest.php` line 66 | A stray `}` is a syntax error, so none of this file's tests can run. |
| 4 | `tests/Feature/Loyalty/ViewCustomerLoyaltyTest.php` line 44, `tests/Feature/Filament/CustomerResourceTest.php` line 38 | Both declare a global `customerUser()`, so `composer test` stops with a fatal error. Run the files separately. |
| 5 | `app/Filament/Pages/Reports/SalesAccumulationReport.php` line 343 | Uses `FiltersLayout` without importing it, so the page answers 500. |
| 6 | `app/Filament/Resources/LoyaltyProgramResource.php` line 20 | Imports `Filament\Forms\Components\Tabs`, which Filament 5 does not have, so creating or editing a loyalty program answers 500. |

## PHP test suite at the baseline

2,812 tests ran. `php-failing-tests.csv` lists the ones that fail; the ledger marks each of them.
Most assert screens, columns or labels that have since changed. Port what the answer key records, never a failing assertion.
Not run: `AccessControlSeederTest.php` (bug 3). `SalesOrderAutoInvoiceTest.php` needs a helper from `SalesOrderResourceTest.php`, so run the two together.
