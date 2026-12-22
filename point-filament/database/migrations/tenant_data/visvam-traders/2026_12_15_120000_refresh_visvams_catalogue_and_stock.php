<?php

use App\Services\VisvamsCatalogueRefresh;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Starts VISVAM TRADERS afresh in tenants 14 (test) and 13 (main) on the item
 * sheet of 2026-12-15,
 * database/data/visvam-traders/visvam_traders_items_with_suppliers.json.
 *
 * Cleared: every product (except the system Packaging & Add-ons ones), all
 * stock (lots, branch stock, the Bin Card, adjustments, withdrawals,
 * transfers, damages) and every transaction (invoices and POS sales,
 * receipts, held sales, sales orders, quotations, returns and credit notes,
 * repairs, discount codes, till shifts, card machine ledgers, GRNs, purchase
 * orders, supplier returns, supplier payments, expenses and other income).
 * Supplier and customer ledgers and balances are reset to zero, and document
 * numbering starts again. Then the sheet is loaded, with its quantities as
 * opening stock; a product keeps the category its item code had.
 *
 * Kept: categories, unlisted item codes, supplier and customer records, users,
 * branches, tills and settings. The data-purge engine keeps a backup,
 * restorable from Master Control → tenant → Data; the old balances are saved
 * beside it. See VisvamsCatalogueRefresh.
 *
 * A till shift still open is closed by the refresh just before it is cleared
 * (the purge will not delete an open one); how many is recorded on the run.
 * Tills in use should reload afterwards and open a new shift.
 *
 * The workspace is paused while it runs (a few minutes per tenant), as for a
 * database transfer: its pages and till syncs answer 503 until it finishes.
 *
 * Each tenant is cleared and loaded in one transaction, so a failure leaves
 * that tenant exactly as it was, and this migration then fails and stays
 * pending: run `php artisan migrate:tenant visvam-traders` again after fixing
 * (a tenant already refreshed is skipped). A tenant that is missing here, or
 * that is not VISVAM's by name, is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The test workspace first, so a problem shows there before the main one.
        foreach ([14, 13] as $tenantId) {
            $result = app(VisvamsCatalogueRefresh::class)->run([$tenantId])[$tenantId] ?? null;

            Log::info('VISVAM catalogue refresh', ['tenant_id' => $tenantId, 'import_key' => VisvamsCatalogueRefresh::KEY, 'result' => $result]);
            if (app()->runningInConsole()) {
                fwrite(STDOUT, "VISVAM catalogue refresh, tenant {$tenantId}: {$result}\n");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('visvams_imports')->whereIn('tenant_id', VisvamsCatalogueRefresh::TENANTS)->where('import_key', VisvamsCatalogueRefresh::KEY)->exists()) {
            throw new RuntimeException('The VISVAM fresh start cannot be rolled back automatically: its stock may have been sold. Restore the purge from Master Control → tenant → Data if needed.');
        }
    }
};
