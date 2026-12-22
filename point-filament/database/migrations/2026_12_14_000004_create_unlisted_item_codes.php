<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unlisted item codes: a shortcut into the unlisted item builder.
 *
 * An unlisted line (2026_09_06) is typed from scratch every time: a name, a
 * unit, the categories, a quantity and a price. A shop that sells the same
 * kinds of uncatalogued goods all day ("stationery", "cosmetics", "aluminium
 * ware") pays for that on every bill. A code names one of those kinds once, in
 * the master: type `*1` in the till's search box, press Enter, and the builder
 * opens already filled in with the code's name, unit, categories and default
 * price, ready for the quantity and price of this sale. It is still an
 * unlisted line - no product, no stock movement - only quicker to ring up.
 *
 * `product_id` links a code to an existing catalogue product, for businesses
 * that already modelled these as products ("2 COSMETIC ITEM" at Rs 1 in the
 * Visvam catalogue). The link is only for reporting: the Unlisted Item Sales
 * report counts that product's sales under the code, so what was sold before
 * and after the code existed reads as one figure.
 *
 * `invoice_items.unlisted_item_code_id` / `held_sale_items.unlisted_item_code_id`
 * remember which code a line was rung up with; nulled, not cascaded, if the
 * code is removed (the master refuses to delete a code that has been sold).
 * Like the category columns, they are written only when a code was used, so
 * an ordinary line writes exactly the row it always did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unlisted_item_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            // What the cashier types: "*1", "*2", "2", "ST". Stored upper case.
            $table->string('code', 30);
            // The line's name on the bill; the cashier can change it per sale.
            $table->string('name', 100);
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('main_category_id')->nullable()->constrained('main_categories')->nullOnDelete();
            $table->foreignId('sub_category_id')->nullable()->constrained('sub_categories')->nullOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('unit_of_measures')->nullOnDelete();
            // Pre-filled as the unit price; null = the cashier types it.
            $table->decimal('default_price', 12, 2)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
        });

        // The constraint is left off on SQLite (the test database): adding one
        // there rebuilds the table, which the sales views over invoice_items
        // forbid - the same as invoice_items.voucher_id.
        foreach (['invoice_items', 'held_sale_items'] as $lines) {
            Schema::table($lines, function (Blueprint $table): void {
                $table->foreignId('unlisted_item_code_id')->nullable()->after('is_unlisted');

                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->foreign('unlisted_item_code_id')->references('id')->on('unlisted_item_codes')->nullOnDelete();
                } else {
                    $table->index('unlisted_item_code_id');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['held_sale_items', 'invoice_items'] as $lines) {
            Schema::table($lines, function (Blueprint $table): void {
                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign(['unlisted_item_code_id']);
                } else {
                    $table->dropIndex(['unlisted_item_code_id']);
                }
                $table->dropColumn('unlisted_item_code_id');
            });
        }

        Schema::dropIfExists('unlisted_item_codes');
    }
};
