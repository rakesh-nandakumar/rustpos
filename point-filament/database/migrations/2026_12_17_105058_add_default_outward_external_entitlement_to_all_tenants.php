<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'isms_stock_transfer.outward_external')->value('id');

        if ($permissionId) {
            $tenantIds = DB::table('tenants')->pluck('id');
            foreach ($tenantIds as $tenantId) {
                DB::table('tenant_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'isms_stock_transfer.outward_external')->value('id');

        if ($permissionId) {
            DB::table('tenant_permissions')->where('permission_id', $permissionId)->delete();
        }
    }
};
