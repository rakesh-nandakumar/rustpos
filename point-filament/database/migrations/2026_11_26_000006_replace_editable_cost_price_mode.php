<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cost Price is now either calculated or entered (the GRN as it was before).
 * The short-lived "calculated, can be changed" choice becomes "calculated".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenant_settings')
            ->where('inventory_cost_price_mode', 'editable')
            ->update(['inventory_cost_price_mode' => 'calculated']);
    }

    public function down(): void
    {
        // Nothing to restore: "editable" no longer exists.
    }
};
