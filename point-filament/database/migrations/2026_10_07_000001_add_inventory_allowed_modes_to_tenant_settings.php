<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which tracking shapes a "Custom — choose per product" tenant offers on the
 * product form (Master Control → Inventory). The shapes are the five a product
 * can have: none, batch, batch + expiry, batch + serial, batch + expiry +
 * serial. A JSON list of those keys; null means "all of them", which is what
 * every tenant had before this existed, so nothing changes until a landlord
 * unticks something. Ignored while the tenant is locked to one fixed shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->json('inventory_allowed_modes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('inventory_allowed_modes');
        });
    }
};
