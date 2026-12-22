<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();
        DB::table('permissions')->insertOrIgnore(['name' => 'inventory_batches.edit', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void {}
};
