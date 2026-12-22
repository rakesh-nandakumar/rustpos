<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('menu_items')->insert([
            'parent_id' => null,
            'name' => 'TA',
            'icon' => 'tag',
            'route_name' => null,
            'module_key' => null,
            'actions' => json_encode([]),
            'order' => 12,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $taSectionId = DB::getPdo()->lastInsertId();

        DB::table('menu_items')->insert([
            'parent_id' => $taSectionId,
            'name' => 'Mark as TA',
            'icon' => null,
            'route_name' => null,
            'module_key' => 'isms_ta',
            'actions' => json_encode(['mark_as_ta']),
            'order' => 1,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('menu_items')
            ->where('module_key', 'isms_ta')
            ->delete();

        DB::table('menu_items')
            ->where('name', 'TA')
            ->where('icon', 'tag')
            ->delete();
    }
};
