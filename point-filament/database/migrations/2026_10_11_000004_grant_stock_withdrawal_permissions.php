<?php

use App\Models\Central\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $names = ['pos.stock_withdrawal', 'pos_stock_withdrawals.access'];

        foreach ($names as $name) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')->whereIn('name', $names)->pluck('id', 'name');
        $posAccessId = DB::table('permissions')->where('name', 'pos.access')->value('id');

        // Existing POS tenants were provisioned before this feature existed.
        // Grant its entitlement once; per-user roles still control withdrawal.
        if ($posAccessId !== null) {
            foreach (DB::table('tenant_permissions')->where('permission_id', $posAccessId)->pluck('tenant_id') as $tenantId) {
                foreach ($permissionIds as $permissionId) {
                    DB::table('tenant_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'permission_id' => $permissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
            }
        }

        // Keep the history page reachable for custom roles that already have
        // the dedicated permission to perform withdrawals.
        foreach (DB::table('role_permissions')->where('permission_id', $permissionIds['pos.stock_withdrawal'])->pluck('role_id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionIds['pos_stock_withdrawals.access'],
            ]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'pos_stock_withdrawals.access')->delete();
    }
};
