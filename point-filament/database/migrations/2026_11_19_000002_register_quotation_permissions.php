<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();
        foreach (['access', 'view', 'create', 'edit', 'confirm', 'invoice', 'print'] as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'isms_quotations.'.$action, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Confirmation and invoicing are deliberately assigned by an administrator.
        // Existing custom roles and tenant entitlement ceilings are preserved.
    }

    public function down(): void
    {
        // Preserve grants made by administrators after deployment.
    }
};
