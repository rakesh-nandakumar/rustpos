<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Master Control policy that decides whether a tenant's product form
 * shows the batch/serial/expiry tracking toggles at all. Most businesses run
 * one fixed shape (a pharmacy: always batch + expiry, never serial) and
 * should never have to think about the three toggles on every product; only
 * a tenant with genuinely mixed inventory needs to choose per product.
 *
 * Defaults to 'flexible' — today's existing per-product behaviour — for
 * every tenant, new and existing, so this ships with zero behaviour change
 * until a landlord deliberately locks one down in Master Control.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('inventory_tracking_mode', 30)->default('flexible');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('inventory_tracking_mode');
        });
    }
};
