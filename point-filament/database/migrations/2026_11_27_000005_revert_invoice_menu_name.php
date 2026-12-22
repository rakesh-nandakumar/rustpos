<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();
        DB::table('menu_items')
            ->where('name', 'Normal Invoices')
            ->update(['name' => 'Invoices']);
    }

    public function down(): void
    {
        DB::table('menu_items')
            ->where('name', 'Invoices')
            ->update(['name' => 'Normal Invoices']);
    }
};
