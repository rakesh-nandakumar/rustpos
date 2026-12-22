<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Master Control "Vellix AI" tab — tenant-wide parameters for the order
 * recommendation engine (App\Services\Ai\OrderRecommendationEngine). See
 * TenantSetting::AI_DEFAULTS for the same defaults applied in PHP for a
 * tenant with no settings row yet, and docs/vellix-ai-order-recommendations.md
 * for what each parameter feeds into.
 *
 * `recommendations_enabled` defaults true: every tenant gets Vellix AI from
 * day one, on the PO create page, the AI Recommendations hub and the
 * dashboard widget, unless a landlord switches it off here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('ai_recommendations_enabled')->default(true);
            $table->unsignedSmallInteger('ai_default_lead_time_days')->default(7);
            $table->unsignedSmallInteger('ai_safety_stock_days')->default(3);
            $table->unsignedSmallInteger('ai_order_cover_days')->default(14);
            $table->unsignedSmallInteger('ai_velocity_window_days')->default(30);
            $table->unsignedSmallInteger('ai_slow_moving_days')->default(60);
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn([
                'ai_recommendations_enabled',
                'ai_default_lead_time_days',
                'ai_safety_stock_days',
                'ai_order_cover_days',
                'ai_velocity_window_days',
                'ai_slow_moving_days',
            ]);
        });
    }
};
