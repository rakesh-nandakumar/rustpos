<?php

use App\Models\Central\Tenant;
use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Switches on Master Control → POS → "Steady cash float" for VISVAM TRADERS,
 * tenants 14 (test) and 13 (main): their tills start every day with the same
 * cash, so the Open Till dialog suggests the previous opening balance instead
 * of showing the closing one.
 *
 * Only that switch changes. A tenant that is missing, or is not VISVAM's by
 * name, is left alone. It can be changed again in Master Control at any time.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->set(true);
    }

    public function down(): void
    {
        $this->set(false);
    }

    private function set(bool $on): void
    {
        if (! Schema::hasColumn('tenant_settings', 'pos_steady_cash_float')) {
            throw new RuntimeException('The steady cash float setting does not exist yet. Run the schema migrations first (php artisan migrate, or GET /migrate), then this one.');
        }

        // The test workspace first, so a problem shows there before the main one.
        foreach ([14, 13] as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);

            if (! $tenant || ! VisvamsInventoryImport::isVisvams($tenant)) {
                $result = $tenant ? 'not_visvams' : 'tenant_missing';
            } else {
                $tenant->settingsRow()->updateOrCreate([], ['pos_steady_cash_float' => $on]);
                $tenant->flushEntitlementCache();
                $result = $on ? 'on' : 'off';
            }

            Log::info('VISVAM steady cash float', ['tenant_id' => $tenantId, 'result' => $result]);
            if (app()->runningInConsole()) {
                fwrite(STDOUT, "VISVAM steady cash float, tenant {$tenantId}: {$result}\n");
            }
        }
    }
};
