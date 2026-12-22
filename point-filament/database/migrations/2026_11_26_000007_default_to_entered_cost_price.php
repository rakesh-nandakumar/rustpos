<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Entered costs - the system as it always was - are the default. Calculated
 * costs, with supplier price lists, price levels and discount authorization
 * codes, are switched on per business in Master Control → Inventory.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->string('inventory_cost_price_mode', 20)->default('entered')->change();
        });

        // Every business is back on the system it had; calculated costs are
        // now something Master Control turns on.
        DB::table('tenant_settings')->update(['inventory_cost_price_mode' => 'entered']);
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->string('inventory_cost_price_mode', 20)->default('calculated')->change();
        });
    }
};
