<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Minimum Selling Price can be entered on a GRN line instead of being worked
 * out from the cost and the product's markup — for goods with no markup, or a
 * floor of the operator's own. Left blank, it is cost + markup as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('grn_items', 'min_sale_price_entered')) {
            Schema::table('grn_items', function (Blueprint $table): void {
                // Whether min_sale_price was entered on the line, rather than
                // worked out from its cost and markup when it was saved.
                $table->boolean('min_sale_price_entered')->default(false);
            });
        }

        if (! Schema::hasColumn('stock_batches', 'min_sale_price')) {
            Schema::table('stock_batches', function (Blueprint $table): void {
                // The Minimum Selling Price entered for the lot. Null: cost + the
                // product's markup, worked out live.
                $table->decimal('min_sale_price', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_batches', 'min_sale_price')) {
            Schema::table('stock_batches', fn (Blueprint $table) => $table->dropColumn('min_sale_price'));
        }

        if (Schema::hasColumn('grn_items', 'min_sale_price_entered')) {
            Schema::table('grn_items', fn (Blueprint $table) => $table->dropColumn('min_sale_price_entered'));
        }
    }
};
