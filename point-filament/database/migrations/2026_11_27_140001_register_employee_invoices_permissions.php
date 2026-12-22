<?php

use App\Models\Central\Tenant;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * HRIS → Employee Invoices: every sale each employee was on, with the
 * commission it earned them. Workspaces and roles that can see Employee Master
 * get to see it too, and whoever may export the Employee KPI report may
 * export it.
 */
return new class extends Migration
{
    private const GRANTS = [
        'hris_employees.access' => 'hris_employee_invoices.access',
        'reports_employee_kpi.export' => 'hris_employee_invoices.export',
    ];

    public function up(): void
    {
        MenuSync::run();

        $now = now();

        foreach (array_values(self::GRANTS) as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        $ids = DB::table('permissions')
            ->whereIn('name', array_merge(array_keys(self::GRANTS), array_values(self::GRANTS)))
            ->pluck('id', 'name');

        $affectedTenants = [];
        foreach (self::GRANTS as $source => $target) {
            if (! isset($ids[$source], $ids[$target])) {
                continue;
            }

            foreach (DB::table('tenant_permissions')->where('permission_id', $ids[$source])->pluck('tenant_id') as $tenantId) {
                DB::table('tenant_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId, 'permission_id' => $ids[$target], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $affectedTenants[$tenantId] = true;
            }

            foreach (DB::table('role_permissions')->where('permission_id', $ids[$source])->pluck('role_id') as $roleId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$target]]);
            }
        }

        foreach (array_keys($affectedTenants) as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Keep the catalog permissions and any later role assignments.
    }
};
