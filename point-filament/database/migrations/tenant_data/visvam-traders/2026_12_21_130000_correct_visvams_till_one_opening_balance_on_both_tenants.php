<?php

use App\Models\Central\Tenant;
use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Corrects the mistakenly entered 136,060.00 opening float on Visvam Traders'
 * Till 1. Check both the test and main tenants because either may be displayed
 * by the archived invoices page. Other sessions and amounts are untouched.
 */
return new class extends Migration
{
    private const TENANTS = [14, 13];
    private const TILL_NAME = 'Till 1';
    private const WRONG_AMOUNT = 136060.00;
    private const CORRECT_AMOUNT = 13060.00;

    public function up(): void
    {
        foreach (self::TENANTS as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);

            if (! $tenant || ! VisvamsInventoryImport::isVisvams($tenant)) {
                $this->report($tenantId, 'tenant_missing_or_not_visvams', 0);
                continue;
            }

            $updated = DB::table('pos_sessions')
                ->join('tills', 'tills.id', '=', 'pos_sessions.till_id')
                ->where('tills.tenant_id', $tenantId)
                ->where('tills.name', self::TILL_NAME)
                ->where('pos_sessions.opening_balance', self::WRONG_AMOUNT)
                ->update(['pos_sessions.opening_balance' => self::CORRECT_AMOUNT]);

            $this->report($tenantId, 'checked', $updated);
        }
    }

    public function down(): void
    {
        // Do not restore the mistaken opening amount automatically.
    }

    private function report(int $tenantId, string $result, int $updated): void
    {
        Log::info('VISVAM Till 1 opening balance correction', [
            'tenant_id' => $tenantId,
            'result' => $result,
            'sessions_updated' => $updated,
        ]);

        if (app()->runningInConsole()) {
            fwrite(STDOUT, "VISVAM Till 1 opening balance, tenant {$tenantId}: {$result}; sessions updated: {$updated}\n");
        }
    }
};
