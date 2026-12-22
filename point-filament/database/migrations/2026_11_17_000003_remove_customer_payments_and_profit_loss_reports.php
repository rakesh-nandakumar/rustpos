<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        // Remove menu items
        DB::table('menu_items')
            ->where('name', 'Customer Payments')
            ->delete();

        DB::table('menu_items')
            ->where('name', 'Profit & Loss')
            ->delete();

        // Also remove customer-payments-new menu item (duplicate customer report entry)
        DB::table('menu_items')
            ->where('route_name', 'reports.customer-payments-new')
            ->delete();

        // Remove permissions
        $permissionIds = DB::table('permissions')
            ->whereIn('name', [
                'reports_customer_payments.access',
                'reports_customer_payments.export',
                'reports_profit_loss.access',
                'reports_profit_loss.export',
            ])
            ->pluck('id');

        // Remove from role_permissions
        DB::table('role_permissions')
            ->whereIn('permission_id', $permissionIds)
            ->delete();

        // Remove from tenant_permissions
        DB::table('tenant_permissions')
            ->whereIn('permission_id', $permissionIds)
            ->delete();

        // Remove from user_permission_overrides
        DB::table('user_permission_overrides')
            ->whereIn('permission_id', $permissionIds)
            ->delete();

        // Remove permissions
        DB::table('permissions')
            ->whereIn('name', [
                'reports_customer_payments.access',
                'reports_customer_payments.export',
                'reports_profit_loss.access',
                'reports_profit_loss.export',
            ])
            ->delete();

        // Remove report page files if they exist
        $filesToDelete = [
            app_path('Filament/Pages/Reports/CustomerPaymentsReport.php'),
            app_path('Filament/Pages/Reports/ProfitLossReport.php'),
        ];

        foreach ($filesToDelete as $file) {
            if (File::exists($file)) {
                File::delete($file);
            }
        }
    }

    public function down(): void
    {
        // This migration is destructive and cannot be safely rolled back
        // The menu seeder would need to be re-run to restore these items
    }
};
