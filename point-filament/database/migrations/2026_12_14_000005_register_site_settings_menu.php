<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = ['site_settings.access', 'site_settings.edit'];

    public function up(): void
    {
        $tenantIds = DB::table('tenants')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $now = now();

        DB::transaction(function () use ($tenantIds, $now): void {
            MenuSync::run();

            foreach (self::PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            DB::table('permissions')->whereIn('name', self::PERMISSIONS)->update(['deleted_at' => null]);

            $permissionIds = DB::table('permissions')
                ->whereIn('name', self::PERMISSIONS)
                ->pluck('id', 'name');

            $entitlements = [];
            foreach ($tenantIds as $tenantId) {
                foreach (self::PERMISSIONS as $name) {
                    $entitlements[] = [
                        'tenant_id' => $tenantId,
                        'permission_id' => $permissionIds[$name],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if ($entitlements !== []) {
                DB::table('tenant_permissions')->insertOrIgnore($entitlements);
            }

            $managerRoleIds = DB::table('roles')
                ->where('name', 'Manager')
                ->whereIn('tenant_id', $tenantIds)
                ->pluck('id');
            $roleGrants = [];
            foreach ($managerRoleIds as $roleId) {
                foreach (self::PERMISSIONS as $name) {
                    $roleGrants[] = ['role_id' => $roleId, 'permission_id' => $permissionIds[$name]];
                }
            }
            if ($roleGrants !== []) {
                DB::table('role_permissions')->insertOrIgnore($roleGrants);
            }
        });

        foreach ($tenantIds as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey($tenantId));
        }
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
    }

    public function down(): void
    {
        // Preserve menu permissions and grants once tenants can use the page.
    }
};
