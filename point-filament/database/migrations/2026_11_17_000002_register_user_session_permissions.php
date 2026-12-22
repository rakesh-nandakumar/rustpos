<?php

use App\Models\Permission;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();

        foreach (['view_sessions', 'view_all_sessions'] as $action) {
            Permission::firstOrCreate(['name' => 'user_management_users.'.$action]);
        }
    }

    public function down(): void
    {
        // Preserve permission choices made after this upgrade.
    }
};
