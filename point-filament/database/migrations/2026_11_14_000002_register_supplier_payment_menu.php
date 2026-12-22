<?php

use App\Models\Central\Tenant;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            MenuSync::run();
            $now = now();
            foreach (['access', 'view', 'create', 'edit', 'delete', 'export'] as $action) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => 'isms_supplier_payments.'.$action, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('permissions')->where('name', 'like', 'isms_supplier_payments.%')->update(['deleted_at' => null]);

            // Carry the supplier register's existing verbs forward. Export is a new grant.
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');
            $tenants = [];
            $users = [];
            foreach (['access', 'view', 'create', 'edit', 'delete'] as $action) {
                $source = $ids['isms_suppliers.'.$action] ?? null;
                $target = $ids['isms_supplier_payments.'.$action];
                if (! $source) {
                    continue;
                }
                foreach (DB::table('tenant_permissions')->where('permission_id', $source)->pluck('tenant_id') as $tenantId) {
                    DB::table('tenant_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId, 'permission_id' => $target, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $tenants[$tenantId] = true;
                }
                foreach (DB::table('role_permissions')->where('permission_id', $source)->pluck('role_id') as $roleId) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $target]);
                    foreach (DB::table('user_roles')->where('role_id', $roleId)->pluck('user_id') as $userId) {
                        $users[$userId] = true;
                    }
                    foreach (DB::table('users')->where('role_id', $roleId)->pluck('id') as $userId) {
                        $users[$userId] = true;
                    }
                }
                foreach (DB::table('user_permission_overrides')->where('permission_id', $source)->get() as $override) {
                    DB::table('user_permission_overrides')->insertOrIgnore([
                        'user_id' => $override->user_id, 'permission_id' => $target, 'type' => $override->type,
                        'granted_by' => $override->granted_by, 'granted_at' => $override->granted_at,
                    ]);
                    $users[$override->user_id] = true;
                }
            }
            foreach (array_keys($tenants) as $tenantId) {
                Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
            }
            foreach (array_keys($users) as $userId) {
                Cache::forget("user:{$userId}:permissions");
            }
        });
    }

    public function down(): void
    {
        // Keep grants and audit history chosen after deployment.
    }
};
