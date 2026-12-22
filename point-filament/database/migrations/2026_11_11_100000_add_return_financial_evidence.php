<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('returns', function (Blueprint $table): void {
            $table->string('financial_request_key', 100)->nullable();
            $table->string('financial_request_hash', 64)->nullable();
            $table->unique(['tenant_id', 'financial_request_key'], 'returns_tenant_financial_request_unique');
        });

        Schema::table('return_items', function (Blueprint $table): void {
            $table->decimal('financial_net_amount', 18, 2)->nullable();
            $table->decimal('financial_vat_amount', 18, 2)->nullable();
            $table->decimal('financial_refund_amount', 18, 2)->nullable();
            $table->decimal('financial_cost_amount', 18, 2)->nullable();
            $table->decimal('financial_assumed_cost_amount', 18, 2)->nullable();
            $table->decimal('financial_base_quantity', 16, 4)->nullable();
            $table->decimal('financial_cost_unit_amount', 18, 6)->nullable();
            $table->string('financial_disposition', 30)->nullable();
        });

        Schema::table('damages', function (Blueprint $table): void {
            // Unknown cost on a damaged customer return is not a zero cost.
            $table->decimal('unit_cost', 18, 6)->nullable()->change();
            $table->decimal('total_damage_cost', 18, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        $hasEvidence = DB::table('return_items')->whereNotNull('financial_net_amount')
            ->orWhereNotNull('financial_vat_amount')->orWhereNotNull('financial_refund_amount')->orWhereNotNull('financial_cost_amount')
            ->orWhereNotNull('financial_assumed_cost_amount')->orWhereNotNull('financial_base_quantity')
            ->orWhereNotNull('financial_cost_unit_amount')->orWhereNotNull('financial_disposition')->exists();
        $hasRequestKeys = DB::table('returns')->whereNotNull('financial_request_key')
            ->orWhereNotNull('financial_request_hash')->exists();
        if ($hasEvidence || $hasRequestKeys) {
            throw new RuntimeException('Cannot roll back return financial evidence while it contains tenant data. Preserve a verified backup and use an explicit data-preserving migration.');
        }
        Schema::table('return_items', function (Blueprint $table): void {
            $table->dropColumn([
                'financial_net_amount', 'financial_vat_amount', 'financial_refund_amount', 'financial_cost_amount',
                'financial_assumed_cost_amount', 'financial_base_quantity',
                'financial_cost_unit_amount', 'financial_disposition',
            ]);
        });
        Schema::table('returns', function (Blueprint $table): void {
            $table->dropUnique('returns_tenant_financial_request_unique');
            $table->dropColumn(['financial_request_key', 'financial_request_hash']);
        });
        // Do not coerce unknown damage costs to zero or narrow fractional costs.
    }
};
