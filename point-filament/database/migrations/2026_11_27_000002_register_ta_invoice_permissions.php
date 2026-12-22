<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();
        foreach (['access', 'view', 'view_all', 'create', 'edit', 'print', 'add_payment', 'delete', 'update_order_status', 'export', 'discount'] as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'isms_ta_invoices.'.$action, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Preserve grants made by administrators after deployment.
    }
};
