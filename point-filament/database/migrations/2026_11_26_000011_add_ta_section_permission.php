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
        DB::table('permissions')->insertOrIgnore([
            'name' => 'isms_ta.mark_as_ta',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('permissions')
            ->where('name', 'isms_ta_invoices.mark_as_ta')
            ->delete();

        $menuItem = DB::table('menu_items')
            ->where('module_key', 'isms_ta_invoices')
            ->first();

        if ($menuItem) {
            $actions = json_decode($menuItem->actions, true);
            $actions = array_values(array_filter($actions, fn ($action) => $action !== 'mark_as_ta'));
            DB::table('menu_items')
                ->where('module_key', 'isms_ta_invoices')
                ->update(['actions' => json_encode($actions)]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Restore the old permission
        DB::table('permissions')->insert([
            'name' => 'isms_ta_invoices.mark_as_ta',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $menuItem = DB::table('menu_items')
            ->where('module_key', 'isms_ta_invoices')
            ->first();

        if ($menuItem) {
            $actions = json_decode($menuItem->actions, true);
            if (! in_array('mark_as_ta', $actions)) {
                $actions[] = 'mark_as_ta';
                DB::table('menu_items')
                    ->where('module_key', 'isms_ta_invoices')
                    ->update(['actions' => json_encode($actions)]);
            }
        }

        DB::table('permissions')
            ->where('name', 'isms_ta.mark_as_ta')
            ->delete();
    }
};
