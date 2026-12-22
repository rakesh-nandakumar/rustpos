<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grns', function (Blueprint $table): void {
            // How this receipt spread the saving from its free goods. Null on
            // receipts made before there was a choice: each item kept its own.
            $table->string('free_goods_allocation', 10)->nullable();
        });

        Schema::table('grn_items', function (Blueprint $table): void {
            // A Cost Price typed in over the calculated one, per received unit.
            $table->decimal('cost_override', 18, 6)->nullable();
            // The calculated Cost Price, kept even when it was typed over.
            $table->decimal('calculated_unit_cost', 18, 6)->nullable();
            // What the line is worth in stock. Differs from net_total (what the
            // supplier is owed for it) when the cost was typed in, or when free
            // goods were shared across the whole bill. Null on older receipts.
            $table->decimal('cost_total', 18, 6)->nullable();
            // The price levels as they stood when the goods were received.
            $table->decimal('markup_percentage', 5, 2)->nullable();
            $table->decimal('min_sale_price', 18, 2)->nullable();
            $table->decimal('discount_limit_price', 12, 2)->nullable();
        });

        Schema::table('stock_batches', function (Blueprint $table): void {
            $table->decimal('discount_limit_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_batches', fn (Blueprint $table) => $table->dropColumn('discount_limit_price'));
        Schema::table('grn_items', fn (Blueprint $table) => $table->dropColumn([
            'cost_override', 'calculated_unit_cost', 'cost_total', 'markup_percentage', 'min_sale_price', 'discount_limit_price',
        ]));
        Schema::table('grns', fn (Blueprint $table) => $table->dropColumn('free_goods_allocation'));
    }
};
