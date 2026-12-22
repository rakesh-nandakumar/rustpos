<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('permissions')->where('name', 'reports_cashier_wise_sales')->value('id');
        if (!$id) {
            return;
        }
        DB::table('role_permissions')->where('permission_id', $id)->delete();
        DB::table('user_permissions')->where('permission_id', $id)->delete();
        DB::table('user_permission_overrides')->where('permission_id', $id)->delete();
        DB::table('tenant_permissions')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }

    public function down(): void
    {
    }
};
