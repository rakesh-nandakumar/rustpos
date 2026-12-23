# Checkpoint 1: retire list and port-or-retire decisions

Generated from `ledger.tsv` by `tools/checkpoint-list.php`. Do not edit by hand; change `ledger-overrides.tsv` and regenerate.

Owner decisions, 2026-12-23: the whole retire list approved; every one-off import tool ported (VISVAM import, review and refresh, `legacy:migrate`, the Ribundu seeder); the Master Control "Seed Stock Units" button ported.

- **retire**: approved; not ported to v2. The reason and the grep evidence are in each row's ledger note.
- **retire?** / **decide**: still waiting for the owner.
- **port (decided)**: one-off tools the owner chose to port (W10).

## `retire` (133 rows)

### Code and files

| Rows | Reason | Items |
|---|---|---|
| 1 | published copy: identical (ignoring line endings) to resources/css/filament/central/tenant-preview.css, which CentralPanelProvider.php:95 registers with Css::make; filament:assets writes this copy. | `public/css/app/tenant-preview.css` |
| 1 | published copy: identical (ignoring line endings) to resources/js/preview-bridge.js, which CentralPanelProvider.php:96 registers with Js::make; filament:assets writes this copy. | `public/js/app/preview-bridge.js` |
| 1 | only code use is @vite in welcome.blade.php (itself dead) and the vite.config.js input; TenantTheme/ThemePalette only mention it in comments. | `resources/css/app.css` |
| 1 | only code use is @vite in welcome.blade.php (itself dead) and the vite.config.js input. | `resources/js/app.js` |
| 1 | only imported by resources/js/app.js (axios global; stock Laravel skeleton). | `resources/js/bootstrap.js` |
| 51 | Filament package asset written by filament:assets (composer.json:69 runs filament:upgrade); not byte-equal to current vendor/dist, so a stale generated copy; app-owned assets live in public/{js,css}/app | `public/css/filament/filament/app.css`, `public/fonts/filament/filament/inter/index.css`, `public/fonts/filament/filament/inter/inter-cyrillic-ext-wght-normal-IYF56FF6.woff2`, `public/fonts/filament/filament/inter/inter-cyrillic-ext-wght-normal-RDJLJC7W.woff2`, `public/fonts/filament/filament/inter/inter-cyrillic-wght-normal-AEIMKLZJ.woff2`, `public/fonts/filament/filament/inter/inter-cyrillic-wght-normal-JEOLYBOO.woff2`, `public/fonts/filament/filament/inter/inter-greek-ext-wght-normal-EOVOK2B5.woff2`, `public/fonts/filament/filament/inter/inter-greek-ext-wght-normal-VYKKCRCB.woff2` and 43 more |
| 1 | builds a cPanel release zip of the PHP app (Laravel + vendor + .env). | `app/Console/Commands/BuildRelease.php` |
| 1 | browser wrappers over artisan migrate / menu:sync / documents:resync-sequences / migrate:tenant "for hosts without shell access"; each has a CLI command. | `app/Http/Controllers/MaintenanceController.php` |
| 10 | zero references (no $exporter or ->exporter() use). | `app/Filament/Exports/CashMovementExporter.php`, `app/Filament/Exports/LoyaltyProgramExporter.php`, `app/Filament/Exports/MainCategoryExporter.php`, `app/Filament/Exports/ProductBundleExporter.php`, `app/Filament/Exports/ProductSerialExporter.php`, `app/Filament/Exports/ReturnDocExporter.php`, `app/Filament/Exports/StockAdjustmentExporter.php`, `app/Filament/Exports/StockBatchExporter.php` and 2 more |
| 1 | trait used by nobody. | `app/Filament/Resources/SalesOrderResource/Concerns/ResolvesOrderProductLots.php` |
| 1 | no references: grep -rnw Kpi app resources tests routes config database finds only its own file (HasKpiHeader does not use it) | `app/Filament/Support/Kpi.php` |
| 1 | no references: grep -rn MoneyTriad app resources tests routes config database finds only its own file | `app/Filament/Support/MoneyTriad.php` |
| 1 | model for DB view daily_sales_summary; no references: grep -rnw DailySalesSummary app routes resources tests finds only its own file (the view stays PHP-owned schema) | `app/Models/DailySalesSummary.php` |
| 1 | no references and no table: grep -rnw Project app finds only the file; the Task class it points to does not exist; no projects table in migration/schema/shared-schema dump or database/migrations | `app/Models/Project.php` |
| 1 | only user is tests/Feature/Reports/SalesItemSummaryTest.php, which imports App\Filament\Pages\Reports\SalesItemSummaryReport; that class does not exist (grep -rn SalesItemSummaryReport app routes resources database finds nothing) | `app/Models/SalesItemSummary.php` |
| 1 | superseded: AppSettings service now reads tenant_settings (its docblock says so); zero references to the model. | `app/Models/Settings/AppSetting.php` |
| 1 | abstract base with no subclass. | `app/Filament/Pages/Reports/StubReport.php` |
| 1 | stub: file holds only a namespace and a docblock saying "DISABLED: Converted to CashMovementsReport page"; no class is declared. | `app/Filament/Resources/CashMovementResource.php` |
| 1 | not registered: InvoiceTemplateResource::getPages() lists only ManageInvoiceTemplate; zero references. | `app/Filament/Central/Resources/InvoiceTemplateResource/Pages/ListInvoiceTemplates.php` |
| 1 | page of the stub CashMovementResource (class does not exist); zero references: grep -rnw ListCashMovements app routes resources tests finds only its own file | `app/Filament/Resources/CashMovementResource/Pages/ListCashMovements.php` |
| 1 | not registered: TillResource::getPages() lists only index and edit; zero references. | `app/Filament/Resources/TillResource/Pages/CreateTill.php` |
| 1 | one-off debug script for hard-coded user id 156. | `check_user.php` |
| 1 | unauthenticated browser cache-clear (config, cache, route, view). | `GET\|HEAD clear` |
| 5 | browser maintenance route (MaintenanceController) duplicating an artisan command (migrate, menu:sync, documents:resync-sequences, migrate:tenant); landlord-only, no in-app link. | `GET\|HEAD migrate`, `GET\|HEAD migrate/documents-resync`, `GET\|HEAD migrate/menu`, `GET\|HEAD migrate/tenant`, `GET\|HEAD migrate/tenant/{tenant}` |
| 14 | dev-only demo data generators; nothing calls them. | `database/seeders/Demo/BranchSeeder.php`, `database/seeders/Demo/CatalogSeeder.php`, `database/seeders/Demo/Concerns/GeneratesDemoData.php`, `database/seeders/Demo/CreditNoteSeeder.php`, `database/seeders/Demo/CustomerSeeder.php`, `database/seeders/Demo/LoyaltyVoucherSeeder.php`, `database/seeders/Demo/PaymentSeeder.php`, `database/seeders/Demo/PurchasingSeeder.php` and 6 more |
| 1 | PHP overlay-ZIP deploy helper (and its tests); v2 ships as a Rust binary with its own deploy. | `app/Support/Deployment/RetiredFiles.php` |
| 1 | unused view: nothing renders filament.central.tenant.theme-preview (EditTenant uses logo-preview, invoice-preview and partials.preview-bridge only). | `resources/views/filament/central/tenant/theme-preview.blade.php` |
| 1 | unused view: the Livewire component NonMovingStockTable renders livewire.non-moving-stock-table; nothing renders filament.pages.analysis.non-moving-stock-table. | `resources/views/filament/pages/analysis/non-moving-stock-table.blade.php` |
| 1 | unused view: the Livewire component ZeroStockTable renders livewire.zero-stock-table; nothing renders filament.pages.analysis.zero-stock-table. | `resources/views/filament/pages/analysis/zero-stock-table.blade.php` |
| 1 | unused view: 2-line @extends of the report base; ReturnBox page does not set $view, so it uses filament.pages.reports.report. | `resources/views/filament/pages/reports/return-box.blade.php` |
| 1 | unused view: no Page sets it as $view (report pages inherit filament.pages.reports.report). | `resources/views/filament/pages/reports/sales-summary-report.blade.php` |
| 1 | only user is StubReport ($view), which has no subclass. | `resources/views/filament/pages/reports/stub.blade.php` |
| 1 | no references: grep -rn "styled-filter" app resources tests finds only the file itself (no view() call, include, JS or CSS hook) | `resources/views/filament/partials/styled-filter-export.blade.php` |
| 1 | unused view: nothing renders filament.resources.supplier.view. | `resources/views/filament/resources/supplier/view.blade.php` |
| 1 | unused view: BarcodeLabelResource uses filament.tables.columns.barcode-label-image instead. | `resources/views/filament/tables/columns/barcode-image.blade.php` |
| 8 | byte-identical (ignoring line endings) to the stock Laravel framework view of the same name, and no ->links( or pagination:: call exists in app/resources/routes. | `resources/views/vendor/pagination/bootstrap-4.blade.php`, `resources/views/vendor/pagination/bootstrap-5.blade.php`, `resources/views/vendor/pagination/default.blade.php`, `resources/views/vendor/pagination/semantic-ui.blade.php`, `resources/views/vendor/pagination/simple-bootstrap-4.blade.php`, `resources/views/vendor/pagination/simple-bootstrap-5.blade.php`, `resources/views/vendor/pagination/simple-default.blade.php`, `resources/views/vendor/pagination/simple-tailwind.blade.php` |
| 1 | Laravel skeleton welcome page, never rendered: route "/" redirects, and grep -rn "view(.welcome" app routes finds nothing | `resources/views/welcome.blade.php` |
| 1 | unused view: no view("barcode-labels.product-print") call; ProductBarcodePrintController reuses barcode-labels.print. | `resources/views/barcode-labels/product-print.blade.php` |

### Tests

| Rows | Reason | Items |
|---|---|---|
| 1 | tests the /migrate browser route; goes if that route is retired | `tests/Feature/Auth/GuestRedirectTest.php` |
| 7 | imports App\Filament\Pages\Reports\SalesItemSummaryReport, which does not exist (grep -rn SalesItemSummaryReport app routes resources database finds only this test) | `tests/Feature/Reports/SalesItemSummaryTest.php` |
| 1 | stock Laravel skeleton test (asserts true is true; touches no app code). | `tests/Unit/ExampleTest.php` |
| 3 | PHP overlay-ZIP deploy helper (and its tests); v2 ships as a Rust binary with its own deploy. | `tests/Unit/RetiredFilesTest.php` |

## `port (decided)` (35 rows)

### Code and files

| Rows | Reason | Items |
|---|---|---|
| 1 | `visvams:import`: replaces VISVAM TRADERS tenants 13/14 catalogue, suppliers and opening stock from database/data/visvam-traders (skips a tenant already loaded) | `app/Console/Commands/ImportVisvamsInventory.php` |
| 1 | `legacy:migrate`: rebuilds the product catalogue and opening stock (one confirmed GRN per branch) from latest-data/*.json (GNJ, JMC, OE auto parts) | `app/Console/Commands/MigrateLegacyData.php` |
| 1 | `visvams:review`: exports the VISVAM source rows flagged for review, scoped to tenant 13 or 14 | `app/Console/Commands/ReviewVisvamsInventory.php` |
| 1 | kill-switch config for the one-off Ribundu (PBI Food City) catalogue seeder; port or retire with RibunduCatalogueSeeder | `config/ribundu.php` |
| 1 | ledger row of a VISVAM import run (kept across backups and test clones) | `app/Models/Inventory/VisvamsImport.php` |
| 1 | one-time load of the PBI Food City barcode workbook and price list into the `ribundu` tenant; off by default (config/ribundu.php) | `database/seeders/RibunduCatalogueSeeder.php` |
| 1 | Master Control "seed stock" action: adds ~100 units to every priced lot without a GRN (adjustment movement); test/demo tooling | `app/Services/StockSeederService.php` |
| 1 | restarts VISVAM tenants afresh on the 2026-12-15 item sheet: purges products, stock and all transactions, reloads catalogue and stock | `app/Services/VisvamsCatalogueRefresh.php` |
| 1 | purges VISVAM tenants 13/14 (data-purge engine, with backup) then loads suppliers, categories, products and opening stock from the visvam-traders JSON, one transaction per tenant | `app/Services/VisvamsInventoryImport.php` |
| 1 | category taxonomy data for RibunduCatalogueSeeder only (its only reference) | `app/Support/Ribundu/CatalogueTaxonomy.php` |
| 1 | reads and hash-checks the first VISVAM JSON data set (suppliers and products); touches no database | `app/Support/Visvams/CatalogueSource.php` |
| 1 | reads and hash-checks the 2026-12-15 VISVAM item sheet; touches no database | `app/Support/Visvams/ItemsSource.php` |

### Tests

| Rows | Reason | Items |
|---|---|---|
| 23 | tests the one-off VISVAM import; follows the owner decision on the Visvams services Port the service-level assertions; the PHP migration steps these tests run stay PHP-owned. | `tests/Feature/Migrations/VisvamsBatchTrackingTest.php`, `tests/Feature/Migrations/VisvamsCatalogueRefreshTest.php`, `tests/Feature/Migrations/VisvamsCatalogueSourceTest.php`, `tests/Feature/Migrations/VisvamsInventoryImportTest.php` |
