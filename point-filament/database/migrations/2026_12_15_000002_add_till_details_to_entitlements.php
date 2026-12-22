<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permissions = DB::table('permissions')
            ->whereIn('name', ['pos_till_details.access', 'pos_till_details.close'])
            ->pluck('id');

        if ($permissions->isEmpty()) {
            return;
        }

        $tenants = DB::table('tenants')->pluck('id');

        $entitlements = [];
        foreach ($tenants as $tenantId) {
            foreach ($permissions as $permissionId) {
                $entitlements[] = [
                    'tenant_id' => $tenantId,
                    'permission_id' => $permissionId,
                ];
            }
        }

        if ($entitlements !== []) {
            DB::table('tenant_permissions')->insertOrIgnore($entitlements);
        }

        // Clear entitlement cache for all tenants
        foreach ($tenants as $tenantId) {
            Cache::forget("tenant:{$tenantId}:entitlements");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('tenant_permissions')
            ->whereIn('permission_id', function ($query) {
                $query->whereIn('name', ['pos_till_details.access', 'pos_till_details.close']);
            })
            ->delete();
    }
};
