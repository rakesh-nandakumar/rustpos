<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deals on products in bulk: everything, or groups of products (a supplier, a
 * main category, a sub category, or any of them together), less the products
 * left out of the deal. The rule is kept, not a row per product: a catalogue
 * can hold tens of thousands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table): void {
            $table->boolean('applies_to_all')->default(false)->after('discount_value');
        });

        Schema::table('deal_products', function (Blueprint $table): void {
            // The product is left out of the deal, whatever group it is in.
            $table->boolean('is_exempt')->default(false)->after('product_id');
        });

        Schema::create('deal_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->foreignId('deal_id')->constrained('deals')->cascadeOnDelete();
            // Cascade, never null on delete: a group that lost its supplier
            // would otherwise widen to every supplier's products.
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('main_category_id')->nullable()->constrained('main_categories')->cascadeOnDelete();
            $table->foreignId('sub_category_id')->nullable()->constrained('sub_categories')->cascadeOnDelete();
            $table->timestamps();
        });

        // The end date is the deal's last day, but was stored as the midnight
        // that day begins with, so the deal stopped a day early.
        DB::table('deals')->whereNotNull('ends_at')->orderBy('id')->get(['id', 'ends_at'])->each(function (object $deal): void {
            [$date, $time] = array_pad(explode(' ', (string) $deal->ends_at), 2, '00:00:00');

            if (str_starts_with($time, '00:00:00')) {
                DB::table('deals')->where('id', $deal->id)->update(['ends_at' => $date.' 23:59:59']);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deal_groups');

        // Without the column an exempt product would become one of the deal's.
        DB::table('deal_products')->where('is_exempt', true)->delete();

        Schema::table('deal_products', fn (Blueprint $table) => $table->dropColumn('is_exempt'));
        Schema::table('deals', fn (Blueprint $table) => $table->dropColumn('applies_to_all'));
    }
};
