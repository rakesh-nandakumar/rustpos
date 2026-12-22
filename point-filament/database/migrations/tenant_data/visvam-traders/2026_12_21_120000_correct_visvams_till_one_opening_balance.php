<?php

use App\Models\Central\Tenant;
use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Corrects VISVAM TRADERS Till 1 sessions opened with the mistakenly entered
 * 136,060.00 opening float. Only matching sessions are changed, so other tills
 * and any session with a different opening amount are left untouched.
 */
return new class extends Migration
{
    private const TENANT_ID = 13;
    private const TILL_NAME = 'Till 1';
    private const WRONG_AMOUNT = 136060.00;
    private const CORRECT_AMOUNT = 13060.00;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);

        if (! $tenant || ! VisvamsInventoryImport::isVisvams($tenant)) {
            $this->report('tenant_missing_or_not_visvams', 0);

            return;
        }

        $updated = DB::table('pos_sessions')
            ->join('tills', 'tills.id', '=', 'pos_sessions.till_id')
            ->where('tills.tenant_id', self::TENANT_ID)
            ->where('tills.name', self::TILL_NAME)
            ->where('pos_sessions.opening_balance', self::WRONG_AMOUNT)
            ->update(['pos_sessions.opening_balance' => self::CORRECT_AMOUNT]);

        $this->report('corrected', $updated);
    }

    public function down(): void
    {
        // Do not restore the erroneous amount automatically.
    }

    private function report(string $result, int $updated): void
    {
        Log::info('VISVAM Till 1 opening balance correction', [
            'tenant_id' => self::TENANT_ID,
            'result' => $result,
            'sessions_updated' => $updated,
        ]);

        if (app()->runningInConsole()) {
            fwrite(STDOUT, "VISVAM Till 1 opening balance: {$result}; sessions updated: {$updated}\n");
        }
    }
};
