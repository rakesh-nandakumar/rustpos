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
        $menuItem = DB::table('menu_items')
            ->where('module_key', 'isms_ta')
            ->first();

        if ($menuItem) {
            $actions = json_decode($menuItem->actions, true);
            if (! in_array('mark_random_as_ta', $actions)) {
                $actions[] = 'mark_random_as_ta';
                DB::table('menu_items')
                    ->where('module_key', 'isms_ta')
                    ->update(['actions' => json_encode($actions)]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $menuItem = DB::table('menu_items')
            ->where('module_key', 'isms_ta')
            ->first();

        if ($menuItem) {
            $actions = json_decode($menuItem->actions, true);
            $actions = array_values(array_filter($actions, fn ($action) => $action !== 'mark_random_as_ta'));
            DB::table('menu_items')
                ->where('module_key', 'isms_ta')
                ->update(['actions' => json_encode($actions)]);
        }
    }
};
