# Demo seeders: harness copy

These are copies of `point-filament/database/seeders/Demo/*` as frozen at workspace commit `9efc002`. They are dev-only test data. In point-filament they aren't called from anywhere, and some no longer match rules the app added later. Rather than edit the frozen PHP app, we keep a fixed copy here. It is run by `../seed-demo.php` against the scratch database only.

Mechanical change applied to every file: namespace `Database\Seeders\Demo` → `Migration\DemoSeeders`.

To see every difference from the originals:

```bash
diff -r c:/Users/rakes/Desktop/rustpos/point-filament/database/seeders/Demo c:/Users/rakes/Desktop/rustpos/rustpos-app/migration/tools/demo-seeders
```

## Rules for fixing

1. Change the seeder's **inputs** (data it passes to services) only. Never work around a business rule by writing rows directly when a service exists for it.
2. Never edit `point-filament/`.
3. Keep fixes minimal, and log each one below with the app rule that made it necessary.

## Fixes

| # | File | What changed | Why (app rule it now meets) |
|---|---|---|---|
| H1 | `../seed-demo.php` (runner) | Supplier credit limits set to 0 (no limit) after `SupplierSeeder`, restored after the last seeder | `GrnService::confirm` rejects receipts that put a supplier over its credit limit (`SupplierService::isOverLimit`); opening-stock receipts are far above the random demo limits |
| S1 | `PurchasingSeeder.php` (`openingStock`, `restocks`) | Header `'reference' => 'Opening stock'` / `'Restock'` replaced by `'note' => ...` (reference left blank) | `GrnService::grnNumber`: `reference` is the GRN number and must be unique; blank means the app issues the next free number. The label moves to the free-text `note` header key |
| S2 | `PurchasingSeeder.php` (`purchaseOrderFlow`) | Added `PurchaseOrderService::confirm($po, $adminId)` before `send($po)` (drafts still skip both) | `PurchaseOrderService::send` throws "Only confirmed purchase orders can be sent"; POs now need the draft→confirmed review step first |
| S3 | `SalesSeeder.php` (`seedPosSessions`) | `PosSessionService::close(...)` now also passes `reason: 'counting_difference'` (counted amount unchanged) | `PosSessionService::closingNote`: a counted-vs-expected variance needs a reason or note; the demo's random counted cash never equals the expected balance. Key is from `ReasonOptions::tillVariance()` |
| S4 | `SalesSeeder.php` (`seedPosSessions`) | Per-branch till-session dates are now 13 distinct days, sorted oldest first (same recent-weighted spread), instead of 13 independent random dates | `PosSessionService::open` requires the opening balance to equal `previousClosingBalance`, taken from the till's latest closed session by `closed_at`; random backdates made that session differ from the one just closed in the seeder's chain |
| S5 | `ReversalSeeder.php` (`reversePurchaseOrder`) | Added `PurchaseOrderService::confirm($po, Auth::id())` before `send($po)` | Same rule as S2: `PurchaseOrderService::send` needs a confirmed PO |
| S6 | `ReversalSeeder.php` (`reverseReturn`) | Looks up the branch's open till session and passes it as `pos_session_id` in the return header (skips like the lot check if none) | `ReturnService::create`: a cash refund must be attributed to an open till session (`pos_session_id` header, else the device's active session, which a CLI seeder has none of) |
| H2 | `../seed-demo.php` (runner) | Grants the demo tenant the full entitlement ceiling via `TenantProvisioner::grantEntitlements($tenant)` before seeding | `HasPermissions::tenantAllows`: on a fresh install the default tenant only holds the 21 permissions that existed when its migration ran, so `pos.checkout` and other modules were off for everyone |
| H3 | `../seed-demo.php`, `../boot-point-filament.php`, `../setup-scratch-db.sh` | `FREEZE_NOW` (default 2026-12-23 09:00:00 UTC) freezes PHP's clock and the DB session's `NOW()`; `SEED` (default 1) seeds `mt_rand` and Faker and makes UUIDs/ULIDs/random strings counter-based | Reproducible fixtures: the same data on every rebuild, so the MySQL 8 and PostgreSQL fixtures match the MariaDB one and scenarios keep pointing at the same rows |
| S7 | all seeder copies | `->random(` → `->demoRandom(` (macro in the runner, draws from `mt_rand`); `random_int(` → `mt_rand(` | `Collection::random()` and `random_int()` use PHP's secure engine, which cannot be seeded |
