<?php

use App\Models\Central\Tenant;
use App\Services\VisvamsInventoryImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * VISVAM TRADERS' staff list for the Employee Master. Each name is kept as
 * given, initials included, in first_name; the last name is left empty (it is
 * optional since 2026_12_15_000001_make_employee_last_name_optional).
 *
 * Runs on the test workspace (14) and the main one (13). A code already in
 * use there, even by a deleted employee, is left as it is, so the migration
 * can be run again safely.
 */
return new class extends Migration
{
    /** Employee code => name. */
    private const EMPLOYEES = [
        '3' => 'R. M. Indrani',
        '4' => 'S. Mohan',
        '11' => 'K. Kawya',
        '50' => 'G. Priyadharshini',
        '64' => 'N. Madhusha',
        '67' => 'G. Anushika',
        '73' => 'T. Jenifer',
        '76' => 'R. Logeshwary',
        '78' => 'C. Thushanthi',
    ];

    public function up(): void
    {
        foreach ([14, 13] as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);
            if (! $tenant || ! VisvamsInventoryImport::isVisvams($tenant)) {
                continue;
            }

            DB::transaction(function () use ($tenantId): void {
                $taken = DB::table('employees')->where('tenant_id', $tenantId)
                    ->pluck('employee_id')->map(fn ($code): string => trim((string) $code))->all();

                $now = now();
                $rows = [];
                foreach (self::EMPLOYEES as $code => $name) {
                    if (in_array((string) $code, $taken, true)) {
                        continue;
                    }

                    $rows[] = [
                        'tenant_id' => $tenantId,
                        'employee_id' => (string) $code,
                        'first_name' => $name,
                        'middle_name' => null,
                        'last_name' => null,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('employees')->insert($rows);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ([14, 13] as $tenantId) {
            $ids = DB::table('employees')->where('tenant_id', $tenantId)
                ->whereIn('employee_id', array_map('strval', array_keys(self::EMPLOYEES)))
                ->whereIn('first_name', array_values(self::EMPLOYEES))
                ->whereNull('last_name')
                ->pluck('id');

            if (DB::table('invoice_employees')->whereIn('employee_id', $ids)->exists()) {
                throw new RuntimeException('VISVAM employees cannot be removed: some are already on sales.');
            }

            DB::table('employees')->whereIn('id', $ids)->delete();
        }
    }
};
