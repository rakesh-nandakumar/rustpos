<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Removes payroll report from the system:
     * - Removes permission (isms_payroll)
     * - Removes from role_permissions table
     * - Removes from user_permissions table
     * - Removes from user_permission_overrides table
     * - Removes from tenant_permissions table
     */
    public function up(): void
    {
        // Get permission ID for payroll
        $permissionId = DB::table('permissions')
            ->where('name', 'isms_payroll')
            ->value('id');

        if (!$permissionId) {
            return;
        }

        // Remove from role_permissions
        DB::table('role_permissions')
            ->where('permission_id', $permissionId)
            ->delete();

        // Remove from user_permissions
        DB::table('user_permissions')
            ->where('permission_id', $permissionId)
            ->delete();

        // Remove from user_permission_overrides
        DB::table('user_permission_overrides')
            ->where('permission_id', $permissionId)
            ->delete();

        // Remove from tenant_permissions
        DB::table('tenant_permissions')
            ->where('permission_id', $permissionId)
            ->delete();

        // Remove permission
        DB::table('permissions')
            ->where('id', $permissionId)
            ->delete();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // This migration is destructive and cannot be easily reversed
        // The permission would need to be re-seeded from the original seeder
    }
};
