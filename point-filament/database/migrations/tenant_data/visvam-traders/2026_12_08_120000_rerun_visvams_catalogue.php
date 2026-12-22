<?php

use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reloads VISVAM TRADERS from scratch in tenants 14 (test) and 13 (main) with
 * the data set in database/data/visvam-traders/, as it is now.
 *
 * Unlike 2026_11_27_180001_reload_visvams_catalogue this one is forced: every
 * product, category, stock lot and movement, supplier, purchasing document,
 * sale, receipt and payment the workspace has is cleared before the data set
 * is loaded again (users, branches, tills, customers and settings are kept).
 * The data-purge engine keeps a backup, restorable from Master Control →
 * tenant → Data. See VisvamsInventoryImport.
 *
 * Each tenant is cleared and loaded in one transaction, so a failure leaves
 * that tenant exactly as it was — and this migration then fails, so it stays
 * pending: run `php artisan migrate:tenant visvam-traders` again after fixing
 * (a tenant already reloaded is skipped). A tenant that is missing here, or
 * that is not VISVAM's by name, is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The test workspace first, so a problem shows there before the main one.
        foreach ([14, 13] as $tenantId) {
            $result = app(VisvamsInventoryImport::class)->run([$tenantId], force: true)[$tenantId] ?? null;

            Log::info('VISVAM catalogue rerun', ['tenant_id' => $tenantId, 'import_key' => VisvamsInventoryImport::KEY, 'result' => $result]);
            if (app()->runningInConsole()) {
                fwrite(STDOUT, "VISVAM catalogue rerun, tenant {$tenantId}: {$result}\n");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('visvams_imports')->whereIn('tenant_id', VisvamsInventoryImport::TENANTS)->where('import_key', VisvamsInventoryImport::KEY)->exists()) {
            throw new RuntimeException('The VISVAM catalogue rerun cannot be rolled back automatically: its stock may have been sold. Restore the purge from Master Control → tenant → Data if needed.');
        }
    }
};
