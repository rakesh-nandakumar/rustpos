<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Vellix AI recommended for this line, kept alongside whatever quantity
 * the buyer actually ordered (`ordered_quantity`, unchanged) so a later
 * review can see whether — and by how much — a human overrode the
 * recommendation.
 *
 * `ai_reason` is the App\Services\Ai\RecommendationExplainer output: a
 * `signal` code, a list of plain-English `reasons[]`, and the `metrics{}`
 * that produced them (on-hand, incoming, committed, velocity, days of
 * cover, lead time, reorder level, target) — shown as "AI reasoning" on the
 * PO detail page. Both columns are null for a line added by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->decimal('ai_recommended_quantity', 12, 4)->nullable()->after('unit_cost');
            $table->json('ai_reason')->nullable()->after('ai_recommended_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['ai_recommended_quantity', 'ai_reason']);
        });
    }
};
