# Mubarak invoice opening stock

Migration `2026_12_05_000001_import_mubarak_invoice_opening_stock.php` imports invoice `INV-2026-000131` (73 lines) and `INV-2026-000132` (3 lines) into tenant 16, only when its name or slug is `diamond`. The reviewed source contains 76 distinct invoice codes and 1,509 units. If tenant 16 is absent, the migration skips it; migrations already recorded as run do not automatically rerun when a tenant is later created.

Confirm the destination tenant and branch exist before deploying, then run `php artisan migrate --force` as part of deployment.

The invoice codes are SKUs, not assumed barcodes. Products are placed under General > Imported Auto Parts > General and received into the active Guruthalawa Branch. Each line's selling price is its invoice rate **before** the 10% invoice discount, as requested. Cost prices are unknown and remain blank; cost-based profit and inventory valuation cannot be fully determined until costs are supplied.

One confirmed GRN is created per invoice, without a supplier payable or payment. The invoice discount is not applied. The import verifies its source totals, refuses conflicting product codes or incompatible tenant settings (including required receipt costs), runs transactionally, and checks prior GRNs before retrying. Posted inventory cannot be automatically rolled back.
