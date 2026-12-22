<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reorder level a product's branch stock has to fall to before it is
 * flagged low — on the dashboard's low-stock widget, the Inventory report,
 * and (see docs/vellix-ai-order-recommendations.md) as the one signal Vellix
 * AI's order recommendation engine always honours regardless of sales
 * history. `reorder_quantity` is the fixed amount to order once that
 * happens; left blank, Vellix AI works the quantity out from sales velocity
 * and the supplier's lead time instead.
 *
 * Both nullable, both opt-in: a product with neither set behaves exactly as
 * today (LowStockWidget's hardcoded 5-unit threshold still applies).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('reorder_level', 12, 4)->nullable()->after('is_expiry_tracked');
            $table->decimal('reorder_quantity', 12, 4)->nullable()->after('reorder_level');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['reorder_level', 'reorder_quantity']);
        });
    }
};
