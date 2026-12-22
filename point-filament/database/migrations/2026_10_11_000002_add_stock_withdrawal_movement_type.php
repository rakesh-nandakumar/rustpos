<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $tenantIds = DB::table('tenants')->pluck('id');
        foreach ($tenantIds as $tenantId) {
            DB::table('movement_types')->updateOrInsert(
                ['tenant_id' => $tenantId, 'code' => 'stock_withdrawal'],
                ['name' => 'Stock Withdrawal', 'direction' => 'out', 'sort_order' => 85, 'is_active' => true, 'updated_at' => $now, 'created_at' => $now],
            );
        }
    }

    public function down(): void
    {
        DB::table('movement_types')->where('code', 'stock_withdrawal')->delete();
    }
};
