<?php

use App\Services\MenuSync;
use App\Services\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            MenuSync::run();

            $names = PermissionCatalog::allPermissionNames();
            foreach ($names as $name) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('permissions')->whereIn('name', $names)->update(['deleted_at' => null]);
        });
    }

    public function down(): void
    {
        // Preserve permission choices made after deployment.
    }
};
