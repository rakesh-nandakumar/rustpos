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
        DB::table('permissions')->insertOrIgnore([
            'name' => 'pos.edit_price',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $posAccessId = DB::table('permissions')->where('name', 'pos.access')->value('id');
        $priceEditId = DB::table('permissions')->where('name', 'pos.edit_price')->value('id');

        if ($posAccessId === null) {
            return;
        }

        // Tenant entitlements are a ceiling above roles. Existing POS tenants
        // were provisioned before this permission existed, so even a Full
        // Administrator could not see the editor. Roles still decide who can
        // use it; this only makes it grantable for POS-enabled tenants.
        foreach (DB::table('tenant_permissions')->where('permission_id', $posAccessId)->pluck('tenant_id') as $tenantId) {
            DB::table('tenant_permissions')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'permission_id' => $priceEditId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Keep the catalog permission and any later tenant role assignments.
    }
};
