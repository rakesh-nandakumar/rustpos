<?php

use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Replaces VISVAM TRADERS' data in tenants 14 (test) and 13 (main) with the
 * data set in database/data/visvam-traders/ — the supplier master and the products
 * with their one supplier each. See VisvamsInventoryImport for what is
 * cleared and what is loaded.
 *
 * Each tenant is cleared and loaded in one transaction, so a failure leaves
 * that tenant exactly as it was. A failure is logged and does not block the
 * deployment; `php artisan visvams:import` runs it again (a tenant already
 * loaded is skipped).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The test workspace first, so a problem shows there before the main one.
        foreach ([14, 13] as $tenantId) {
            try {
                // Never forced: a tenant that has sales, receipts or payments of
                // its own on this server is left as it is ('kept_trading_records').
                $result = app(VisvamsInventoryImport::class)->run([$tenantId]);
                Log::info('VISVAM catalogue reload', ['tenant_id' => $tenantId, 'result' => $result[$tenantId] ?? null]);
                if (($result[$tenantId] ?? null) === 'kept_trading_records' && app()->runningInConsole()) {
                    fwrite(STDERR, "VISVAM catalogue reload skipped for tenant {$tenantId}: it has sales, receipts or payments of its own, so it was left untouched. Run `php artisan visvams:import --tenant={$tenantId} --force` to replace them too.\n");
                }
            } catch (Throwable $e) {
                Log::error("VISVAM catalogue reload failed for tenant {$tenantId}; the tenant was left unchanged. Run `php artisan visvams:import --tenant={$tenantId}` after fixing: ".$e->getMessage(), ['exception' => $e]);
                if (app()->runningInConsole()) {
                    fwrite(STDERR, "VISVAM catalogue reload failed for tenant {$tenantId} (left unchanged): {$e->getMessage()}\n");
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::table('visvams_imports')->whereIn('tenant_id', VisvamsInventoryImport::TENANTS)->where('import_key', VisvamsInventoryImport::KEY)->exists()) {
            throw new RuntimeException('The VISVAM catalogue cannot be rolled back automatically: its stock may have been sold. Restore the purge from Master Control → tenant → Data if needed.');
        }
    }
};
