<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `pos.view_till_cash` — seeing the drawer's cash at the till (App\Support\TillCash).
 *
 * Only the permission row is created. On purpose, no tenant is entitled to it
 * and no role is given it: the till hides the figure from everyone until a
 * tenant is entitled (Central → Tenant → permissions) and a role is granted
 * it. insertOrIgnore: a fresh database already has it from the seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'name' => 'pos.view_till_cash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Keep the permission and any role that was granted it since.
    }
};
