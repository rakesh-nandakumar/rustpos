<?php

use App\Models\Central\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Existing tenants and custom roles were provisioned before Employee Master
 * and Employee KPI existed. Carry equivalent access forward without granting
 * employee personal data to cashiers or widening a role's existing verbs.
 */
return new class extends Migration
{
    private const GRANTS = [
        'user_management_users.access' => 'hris_employees.access',
        'user_management_users.view' => 'hris_employees.view',
        'user_management_users.create' => 'hris_employees.create',
        'user_management_users.edit' => 'hris_employees.edit',
        'user_management_users.delete' => 'hris_employees.delete',
        'reports_sales.access' => 'reports_employee_kpi.access',
        'reports_sales.export' => 'reports_employee_kpi.export',
    ];

    public function up(): void
    {
        $now = now();

        foreach (array_values(self::GRANTS) as $name) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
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
                    'tenant_id' => $tenantId,
                    'permission_id' => $ids[$target],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $affectedTenants[$tenantId] = true;
            }

            foreach (DB::table('role_permissions')->where('permission_id', $ids[$source])->pluck('role_id') as $roleId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $ids[$target],
                ]);
            }
        }

        foreach (array_keys($affectedTenants) as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Preserve permission and role changes made after deployment.
    }
};
