# VISVAM opening inventory

The deployment imports the same catalogue and opening balances into **tenant 14 (test) first, then tenant 13 (main)**. It never substitutes another tenant ID or creates tenants. Missing local destination tenants are skipped by the migration. Tests create the exact destination IDs in an isolated database.

## Source preservation and identity

| Source | Original rows | Distinct literal item codes |
| --- | ---: | ---: |
| Supplier Wise Stock Summary | 13,991 | 11,865 |
| Zero Stock Report | 55,514 | 40,011 |
| Combined | 69,505 | 47,114 |

Each tenant receives **47,114 products**, with the original code as both SKU and barcode. Different codes remain separate even when descriptions match. Leading zeros are significant. This preserves the previous site's supplier-specific codes without guessing which truncated descriptions represent the same physical product. There are **5,143 products** with matching normalized descriptions across different codes and suppliers; these are flagged `possible_supplier_specific_code`, never automatically merged.

Every original row is retained in `visvams_import_rows`, with its literal supplier label, source filename, source row, original JSON, product/supplier links and review flags. Original report metadata, including printed dates, grand totals and extraction warnings, is retained in `visvams_imports.source_reports`. All **3,400 negative source rows** remain available, including duplicates and contradictions. The reviewed source files are fingerprinted before any writes.

## Resolution rules

- **Repeated supplier summary codes:** identical quantities describe the same stock snapshot. Receive the balance once, not once per supplier label. There are 2,126 repeated rows in that source.
- **Price labels:** the supplier summary's labels are reversed. Its `sales_price` becomes operational Cost Price, and its `cost_price` becomes operational Selling Price. This mapping is corroborated by 4,760 overlapping code/location entries in the zero-stock report. That report's `cost_price` and `unit_price` retain their normal meanings. Every original label/value remains unchanged in the source audit; corrected products are flagged.
- **Contradictory balances:** a positive supplier-summary balance takes precedence for that location. Otherwise use the location-specific zero report; repeated identical balances are not added, and conflicting zero-report balances use the lowest quantity. All contradictions are flagged. Code `479601504051` describes different goods between reports: Stores opening balance uses the summary's 15 units, while the conflicting -4 remains in the audit.
- **Extreme inconsistent balance:** code `4792037313258` reports Stores quantity **4,172,037,313,218** and total **7,313,218**. Both are retained, but its operational opening quantity is **0, held for review**. The next-largest reported line is only 1,682 units; posting either suspect value would dominate valuation. Verify its physical balance, then post a normal documented stock adjustment. Do not edit the immutable import movement.
- **Other code/description/price conflicts:** keep one product per literal code; the first supplier-summary description is preferred, otherwise the first zero-report description. The location's selected balance determines its price. Different names, prices, suppliers, zero prices, and possible supplier-specific codes are flagged. This is deterministic and does not invent extra products or stock.
- **Units:** reports do not identify units of measure. Whole-quantity codes use `EACH`; the 33 codes with fractional source quantities use an explicitly named `VISVAM-LEGACY` fractional unit. No kilogram/litre conversion is inferred.
- **Locations:** preserve separate `Stores` and `SUPERMARKET` branches within each tenant. Existing differently named branches remain untouched. Ambiguous, deleted or inactive matching branches stop the import.

## Result per destination tenant

| Location | Product/location balances | Positive balances | Negative balances |
| --- | ---: | ---: | ---: |
| Stores | 43,636 | 11,838 | 3,398 |
| SUPERMARKET | 30,770 | 49 | 0 |

The 74,406 balances include zero-quantity pricing lots, allowing catalogue/pricing management for goods not currently in stock. Each has a matching stock lot, branch balance, and immutable opening bin-card movement. The 3,398 operational negative balances differ from 3,400 negative source rows because one is a repeated identical balance and one contradicts a positive summary balance; both original rows are preserved for review. Never add snapshot balances across reports.

## Posting, retries and review

The audit tables (`2026_11_17_120000_create_visvams_import_tables.php`) are part of the schema and run on normal deployment. The import migrations are VISVAM's tenant data, in `database/migrations/tenant_data/visvam-traders/`, run with `php artisan migrate:tenant visvam-traders` (or `GET /migrate/tenant/visvam-traders`). CLI operations:

```sh
php artisan visvams:import                  # test first, then main; safe retry
php artisan visvams:import --tenant=14      # one designated destination
php artisan visvams:review 13 --limit=100   # flagged original rows as JSON lines
php artisan visvams:review 13 --limit=0 > visvams-main-review.jsonl
```

Each tenant is imported in one transaction, with a tenant-row lock preventing concurrent imports. A completed run is skipped after checking its source fingerprints and audit/movement counts, so reruns do not receive stock twice. Incomplete history, existing destination SKU/barcode conflicts (including deleted products and alternate-unit barcodes), disabled cost tracking, or a policy requiring unavailable expiry/serial data stops that tenant's transaction without overwriting existing business data. The import never creates supplier payable balances, GRNs, purchases, expenses, sales, payments or profit. Costs are retained on the lots for later sale-cost snapshots.

Historical deficits are supported only when establishing these opening balances. Normal outgoing stock movements still cannot create or deepen a deficit; positive incoming movements may reduce an existing deficit even when they do not fully clear it. Negative lots are not sellable. The original movement is never changed as later receipts or adjustments reconcile stock.

Automatic rollback is refused after posting because imported goods may already have been sold. The source audit tables are also protected from migration rollback once any import exists.

The source audit and import runs participate in tenant database export/restore. Opening movements reference the import model so their run IDs are remapped along with product and supplier IDs.

## Verification

The integration test runs the actual import migration with both real tenant IDs against the complete source files. It checks exact counts and balances, raw-row preservation, held quantities, corrected prices, tenant ownership, ledger/lot agreement, rerun safety, protected rollback, negative-stock sales protection/recovery, and zero opening profit/payables. Run it on an isolated SQLite file (not the application database):

```powershell
New-Item -ItemType File storage/framework/testing/visvams-test.sqlite -Force
$env:DB_DATABASE = (Join-Path (Get-Location) 'storage/framework/testing/visvams-test.sqlite')
php artisan test --compact tests/Feature/Migrations/VisvamsInventoryImportTest.php tests/Feature/Migrations/VisvamsInventorySourcesTest.php
```
