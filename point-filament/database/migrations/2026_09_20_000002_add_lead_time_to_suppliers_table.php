<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many days this supplier usually takes to deliver, in days. Read by
 * Vellix AI's order recommendation engine (App\Services\Ai) to work out how
 * far ahead of a stockout to place an order; null falls back to the
 * tenant-wide default (TenantSetting::AI_DEFAULTS['default_lead_time_days']).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedSmallInteger('lead_time_days')->nullable()->after('payment_terms_id');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('lead_time_days');
        });
    }
};
