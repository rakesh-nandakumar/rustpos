<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->string('inventory_cost_tracking_mode', 20)->default('optional');
        });

        Schema::table('stock_batches', function (Blueprint $table): void {
            $table->decimal('batch_cost', 18, 6)->nullable()->change();
            // Existing lot prices are not automatically evidence of cost at receipt.
            $table->boolean('cost_verified')->default(false);
            $table->decimal('cost_verified_value', 18, 6)->nullable();
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->decimal('unit_cost', 18, 6)->nullable()->change();
        });

        Schema::table('grn_items', function (Blueprint $table): void {
            $table->boolean('zero_cost_verified')->default(false);
            $table->text('unknown_cost_reason')->nullable();
            $table->decimal('cost_conversion_factor', 16, 6)->nullable();
            $table->decimal('cost_base_quantity', 16, 4)->nullable();
            $table->decimal('cost_base_unit_amount', 18, 6)->nullable();
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->decimal('cost_base_quantity', 16, 4)->nullable();
            $table->decimal('cost_conversion_factor', 16, 6)->nullable();
            $table->decimal('cost_unit_amount', 18, 6)->nullable();
            $table->decimal('cost_total_amount', 18, 2)->nullable();
            $table->boolean('cost_known')->default(false);
            $table->string('cost_snapshot_signature', 64)->nullable();
            $table->unsignedBigInteger('cost_source_grn_item_id')->nullable();
        });
    }

    public function down(): void
    {
        // Never silently discard cost evidence or a tenant's explicit policy.
        $invoiceEvidence = DB::table('invoice_items')->whereNotNull('cost_base_quantity')
            ->orWhereNotNull('cost_conversion_factor')->orWhereNotNull('cost_unit_amount')
            ->orWhereNotNull('cost_total_amount')->orWhereNotNull('cost_source_grn_item_id')
            ->orWhereNotNull('cost_snapshot_signature')->orWhere('cost_known', true)->exists();
        $receiptEvidence = DB::table('grn_items')->whereNotNull('cost_base_quantity')
            ->orWhereNotNull('cost_conversion_factor')->orWhereNotNull('cost_base_unit_amount')
            ->orWhereNotNull('unknown_cost_reason')->orWhere('zero_cost_verified', true)->exists();
        $batchEvidence = DB::table('stock_batches')->where('cost_verified', true)->orWhereNotNull('cost_verified_value')->exists();
        $configured = DB::table('tenant_settings')->where('inventory_cost_tracking_mode', '!=', 'optional')->exists();
        if ($invoiceEvidence || $receiptEvidence || $batchEvidence || $configured) {
            throw new RuntimeException('Cannot roll back profit cost evidence while tenant data uses it. Preserve a verified backup and use an explicit data-preserving migration.');
        }

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropColumn(['cost_base_quantity', 'cost_conversion_factor', 'cost_unit_amount', 'cost_total_amount', 'cost_known', 'cost_snapshot_signature', 'cost_source_grn_item_id']);
        });
        Schema::table('grn_items', function (Blueprint $table): void {
            $table->dropColumn(['zero_cost_verified', 'unknown_cost_reason', 'cost_conversion_factor', 'cost_base_quantity', 'cost_base_unit_amount']);
        });
        Schema::table('stock_batches', function (Blueprint $table): void {
            $table->dropColumn(['cost_verified', 'cost_verified_value']);
            // Do not narrow existing fractional costs on rollback.
        });
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn('inventory_cost_tracking_mode');
        });
    }
};
