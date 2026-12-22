<?php

use App\Models\Lookups\GrnStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Default pricing on the product master.
 *
 * Each product carries the prices a new GRN line starts from:
 *
 *  - default_supplier_price: what the supplier charges per unit, before any discount.
 *  - default_selling_price:  the Final Selling Price.
 *  - max_discount / max_discount_type: the most a cashier may take off the Final
 *    Selling Price on their own, as a fixed amount or a percentage. Only the
 *    product form changes it; a GRN never does.
 *
 * Existing products (VISVAM TRADERS among them) are filled in from what the
 * database already knows, in this order, and never over a value already there:
 *
 *  1. The product's supplier prices (product_suppliers), which is where the
 *     VISVAM catalogue import put its cost, selling price and max discount.
 *  2. The newest confirmed GRN line's Supplier Price, for a product with none.
 *  3. The newest lot's selling price and the discount it leaves (selling price
 *     minus its cashier discount limit, as a fixed amount), for a product with
 *     no selling price yet.
 *
 * A product with no source for a value keeps it blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'default_selling_price')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->decimal('default_supplier_price', 12, 2)->nullable()->after('markup_percentage');
                $table->decimal('default_selling_price', 12, 2)->nullable()->after('default_supplier_price');
                $table->decimal('max_discount', 12, 2)->nullable()->after('default_selling_price');
                $table->string('max_discount_type', 10)->default('fixed')->after('max_discount');
            });
        }

        $this->fillFromSupplierPrices();
        $this->fillSupplierPriceFromReceipts();
        $this->fillSellingPriceFromLots();
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'default_selling_price')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
                'default_supplier_price', 'default_selling_price', 'max_discount', 'max_discount_type',
            ]));
        }
    }

    /** The product's supplier prices: one row per product since one_supplier_per_product. */
    private function fillFromSupplierPrices(): void
    {
        $row = fn (string $column): string => "(SELECT ps.{$column} FROM product_suppliers ps WHERE ps.product_id = products.id ORDER BY ps.id LIMIT 1)";

        DB::update(
            'UPDATE products SET default_supplier_price = '.$row('supplier_price').'
             WHERE default_supplier_price IS NULL AND '.$row('supplier_price').' IS NOT NULL'
        );

        // A selling price travels with its discount: never one from each source.
        DB::update(
            'UPDATE products SET default_selling_price = '.$row('sale_price').',
                 max_discount = COALESCE('.$row('max_discount').', 0),
                 max_discount_type = COALESCE('.$row('max_discount_type').", 'fixed')
             WHERE default_selling_price IS NULL AND ".$row('sale_price').' IS NOT NULL'
        );
    }

    /** What a supplier last charged, before discounts, on a confirmed receipt. */
    private function fillSupplierPriceFromReceipts(): void
    {
        $charged = 'SELECT COALESCE(gi.batch_cost, gi.unit_cost) FROM grn_items gi
            JOIN grns g ON g.id = gi.grn_id
            WHERE gi.product_id = products.id AND g.grn_status_id = ?
              AND COALESCE(gi.batch_cost, gi.unit_cost) IS NOT NULL
            ORDER BY gi.id DESC LIMIT 1';

        DB::update(
            "UPDATE products SET default_supplier_price = ({$charged}) WHERE default_supplier_price IS NULL AND ({$charged}) IS NOT NULL",
            [GrnStatus::CONFIRMED, GrnStatus::CONFIRMED],
        );
    }

    /** The newest priced lot, with the discount its cashier limit leaves. */
    private function fillSellingPriceFromLots(): void
    {
        $lot = fn (string $expression): string => "(SELECT {$expression} FROM stock_batches sb
            WHERE sb.product_id = products.id AND sb.sale_price IS NOT NULL AND sb.sale_price > 0
            ORDER BY sb.id DESC LIMIT 1)";

        DB::update(
            'UPDATE products SET default_selling_price = '.$lot('sb.sale_price').',
                 max_discount = COALESCE('.$lot('CASE WHEN sb.discount_limit_price IS NOT NULL AND sb.discount_limit_price <= sb.sale_price
                     THEN sb.sale_price - sb.discount_limit_price ELSE 0 END').", 0),
                 max_discount_type = 'fixed'
             WHERE default_selling_price IS NULL AND ".$lot('sb.sale_price').' IS NOT NULL'
        );
    }
};
