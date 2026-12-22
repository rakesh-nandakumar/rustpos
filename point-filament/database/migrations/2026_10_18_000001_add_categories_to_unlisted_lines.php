<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A main and a sub category on "unlisted item" lines.
 *
 * A catalog line is filed under its product's categories. An unlisted line has
 * no product (see the 2026_09_06 migration), so until now it had nowhere to say
 * what kind of goods it was - and "what did we sell off-book this week, and of
 * what" could only be answered by reading the free-text name. The operator who
 * types the line now picks the categories in the same builder, and the line
 * carries them from the held sale, through the order, onto the invoice.
 *
 * BOTH ARE OPTIONAL, INDEPENDENTLY. An unlisted line exists for the rush hour:
 * nothing about picking a category may stand between the cashier and the sale,
 * so a line may name neither, a main category alone, or both. (A sub category
 * on its own is accepted too, and its main category is filled in from it -
 * see App\Support\LineCategory.)
 *
 * The three tables are the three places an unlisted line lives: the held cart,
 * the sales order, and the invoice. A column on only some of them would drop
 * the choice at the first hand-off. Nulled, not cascaded, when a category is
 * force-deleted: the line is a sale record and must outlive its category.
 *
 * Nothing writes these columns unless a category was actually chosen (see
 * LineCategory::columns()), so ordinary lines do not depend on this migration
 * having run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('held_sale_items', function (Blueprint $table) {
            $table->foreignId('main_category_id')->nullable()->after('is_unlisted')->constrained('main_categories')->nullOnDelete();
            $table->foreignId('sub_category_id')->nullable()->after('main_category_id')->constrained('sub_categories')->nullOnDelete();
        });

        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->foreignId('main_category_id')->nullable()->after('is_unlisted')->constrained('main_categories')->nullOnDelete();
            $table->foreignId('sub_category_id')->nullable()->after('main_category_id')->constrained('sub_categories')->nullOnDelete();
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('main_category_id')->nullable()->after('is_unlisted')->constrained('main_categories')->nullOnDelete();
            $table->foreignId('sub_category_id')->nullable()->after('main_category_id')->constrained('sub_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_category_id');
            $table->dropConstrainedForeignId('main_category_id');
        });

        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_category_id');
            $table->dropConstrainedForeignId('main_category_id');
        });

        Schema::table('held_sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_category_id');
            $table->dropConstrainedForeignId('main_category_id');
        });
    }
};
