<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grns', function (Blueprint $table): void {
            $table->json('discounts')->nullable();
            foreach (['gross_total', 'free_discount_total', 'line_discount_total', 'bill_discount_total', 'net_total', 'total_cost'] as $column) {
                $table->decimal($column, 18, 2)->nullable();
            }
        });
        Schema::table('grn_items', function (Blueprint $table): void {
            $table->decimal('free_quantity', 12, 4)->default(0);
            $table->json('discounts')->nullable();
            foreach (['gross_total', 'free_discount_total', 'line_discount_total', 'bill_discount_total', 'net_total'] as $column) {
                $table->decimal($column, 18, 2)->nullable();
            }
            $table->decimal('effective_unit_cost', 18, 6)->nullable();
        });
        Schema::table('return_grn_items', function (Blueprint $table): void {
            // Returns must retain fractional acquisition costs after free goods
            // and bill-discount allocation, like inventory lots and sales COGS.
            $table->decimal('unit_cost', 18, 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('grn_items', fn (Blueprint $table) => $table->dropColumn([
            'free_quantity', 'discounts', 'gross_total', 'free_discount_total', 'line_discount_total',
            'bill_discount_total', 'net_total', 'effective_unit_cost',
        ]));
        Schema::table('grns', fn (Blueprint $table) => $table->dropColumn([
            'discounts', 'gross_total', 'free_discount_total', 'line_discount_total', 'bill_discount_total', 'net_total', 'total_cost',
        ]));
    }
};
