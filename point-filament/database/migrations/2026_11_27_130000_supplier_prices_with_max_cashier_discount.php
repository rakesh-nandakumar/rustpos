<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The product's supplier prices list every supplier again (no default supplier),
 * and each one's cashier discount is entered as an amount off the Selling Price
 * (Max. Cashier Discount) instead of as a price. The Cashier Discount Limit is
 * worked out from it: Selling Price - Max. Cashier Discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_suppliers', 'max_discount')) {
            Schema::table('product_suppliers', function (Blueprint $table): void {
                // The most a cashier may take off this supplier's Selling Price
                // without a discount authorization code.
                $table->decimal('max_discount', 12, 2)->nullable();
            });
        }

        // A limit already entered becomes the discount it stood for.
        if (Schema::hasColumn('product_suppliers', 'discount_limit_price')) {
            DB::table('product_suppliers')
                ->whereNotNull('sale_price')
                ->whereNotNull('discount_limit_price')
                ->whereColumn('discount_limit_price', '<=', 'sale_price')
                ->whereNull('max_discount')
                ->update(['max_discount' => DB::raw('ROUND(sale_price - discount_limit_price, 2)')]);

            Schema::table('product_suppliers', fn (Blueprint $table) => $table->dropColumn('discount_limit_price'));
        }

        // Every supplier's prices fill in its own GRNs again.
        if (Schema::hasColumn('products', 'default_supplier_id')) {
            Schema::table('products', fn (Blueprint $table) => DB::getDriverName() === 'sqlite'
                ? $table->dropColumn('default_supplier_id')
                : $table->dropConstrainedForeignId('default_supplier_id'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('product_suppliers', 'discount_limit_price')) {
            Schema::table('product_suppliers', fn (Blueprint $table) => $table->decimal('discount_limit_price', 12, 2)->nullable());

            DB::table('product_suppliers')
                ->whereNotNull('sale_price')
                ->whereNotNull('max_discount')
                ->update(['discount_limit_price' => DB::raw('ROUND(sale_price - max_discount, 2)')]);
        }

        if (Schema::hasColumn('product_suppliers', 'max_discount')) {
            Schema::table('product_suppliers', fn (Blueprint $table) => $table->dropColumn('max_discount'));
        }

        // The default supplier is not brought back: which one each product had is gone.
    }
};
