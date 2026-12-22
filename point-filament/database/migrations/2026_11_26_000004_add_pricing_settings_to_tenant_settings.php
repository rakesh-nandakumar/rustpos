<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->string('inventory_cost_price_mode', 20)->default('calculated');
            $table->string('inventory_free_goods_allocation', 10)->default('item');
            $table->boolean('pos_discount_limits_enabled')->default(true);
            $table->decimal('pos_cashier_discount_share', 5, 2)->default(50);
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn([
            'inventory_cost_price_mode', 'inventory_free_goods_allocation',
            'pos_discount_limits_enabled', 'pos_cashier_discount_share',
        ]));
    }
};
