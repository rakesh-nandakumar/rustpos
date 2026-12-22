<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two additions to purchase_orders, shipped together because both are part
 * of the same feature (docs/vellix-ai-order-recommendations.md):
 *
 *  - `confirmed_by` / `confirmed_at`: the new draft→confirmed step in the PO
 *    lifecycle (PurchaseOrderService::confirm()), mirroring grns.confirmed_by
 *    / confirmed_at exactly. A PO must be confirmed before it can be sent or
 *    received via GRN — see Status::PO_CONFIRMED.
 *  - `ai_generated` / `ai_summary`: whether Vellix AI's order recommendation
 *    engine filled some or all of this order's lines, and a snapshot of the
 *    run that produced them (mode, params, counts, generated_at) — shown on
 *    the PO detail page and carried into the confirm step's warning so a
 *    reviewer knows to double-check AI-filled quantities.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->foreignId('confirmed_by')->nullable()->after('status_id')->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            $table->boolean('ai_generated')->default(false)->after('notes');
            $table->json('ai_summary')->nullable()->after('ai_generated');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['confirmed_at', 'ai_generated', 'ai_summary']);
        });
    }
};
