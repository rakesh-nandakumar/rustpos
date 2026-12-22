<?php

use App\Services\MenuSync;
use App\Services\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();

        // Register Customer Payments report permissions
        foreach (['reports_customer_payments.access', 'reports_customer_payments.export'] as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Register Profit & Loss report permissions
        foreach (['reports_profit_loss.access', 'reports_profit_loss.export'] as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')
            ->whereIn('name', ['reports_customer_payments.access', 'reports_customer_payments.export', 'reports_profit_loss.access', 'reports_profit_loss.export'])
            ->delete();
    }
};
