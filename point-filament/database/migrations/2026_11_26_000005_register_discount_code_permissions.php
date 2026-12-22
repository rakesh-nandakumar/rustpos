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
        MenuSync::run();

        $now = now();
        $names = array_map(
            fn (string $action): string => 'pos_discount_codes.'.$action,
            ['access', 'create', 'reveal', 'revoke'],
        );

        foreach ($names as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Tenants that sell at a till were entitled before this existed, and a
        // ceiling without it would hide it even from a full administrator.
        // Who may approve a discount is for an administrator to say, so no
        // existing role is given it.
        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        $posAccessId = DB::table('permissions')->where('name', 'pos.access')->value('id');

        if ($posAccessId === null) {
            return;
        }

        foreach (DB::table('tenant_permissions')->where('permission_id', $posAccessId)->pluck('tenant_id') as $tenantId) {
            foreach ($ids as $permissionId) {
                DB::table('tenant_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId, 'permission_id' => $permissionId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Keep the catalog permissions and any later role assignments.
    }
};
