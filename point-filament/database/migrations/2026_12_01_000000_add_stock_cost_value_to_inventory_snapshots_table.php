<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_snapshots', function (Blueprint $table): void {
            $table->decimal('stock_cost_value', 14, 2)->nullable()->after('stock_value');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_snapshots', function (Blueprint $table): void {
            $table->dropColumn('stock_cost_value');
        });
    }
};
