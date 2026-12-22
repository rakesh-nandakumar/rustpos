<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Unlisted items" — the rush-hour buffer for stock that is physically on the
 * counter but not yet in the system.
 *
 * A shop that has taken delivery but not yet raised the GRN cannot sell the
 * goods at all today: there is no product to scan and no lot to price from. An
 * unlisted line closes that gap. It is a free-form line — a name, a unit, a
 * quantity and a price typed at the till — that sells and prints exactly like
 * any other line, and is reconciled later when the product and its GRN are
 * entered properly.
 *
 * WHAT IT DELIBERATELY IS NOT: stock. An unlisted line has no `product_id`, so
 * it never reaches BranchStock, StockMovement, a lot, a serial or a bin card.
 * InvoiceService::sellLine() has always sold a product-less line as free-form
 * with no stock movement (that is how made-to-order sales-order lines convert);
 * this flag simply makes the intent explicit and reportable, so "what did we
 * sell off-book this week" is one indexed query rather than an inference from
 * a null column.
 *
 * `is_unlisted` is kept SEPARATE from `sales_order_items.is_custom` on purpose.
 * A custom line is made-to-order work the customer specified; an unlisted line
 * is ordinary stock the system has not caught up with. Reusing `is_custom`
 * would dump every till shortcut into the Custom Orders listing, which reads
 * that column literally.
 *
 * The whole feature is off until a landlord turns it on per tenant
 * (`pos_unlisted_items_enabled`), because a shop with tight stock discipline
 * will not want a documented way to sell something the system has never heard
 * of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            // Defaults OFF: an existing tenant's stock discipline must not
            // change because they took an upgrade.
            $table->boolean('pos_unlisted_items_enabled')->default(false)->after('pos_vouchers_enabled');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->boolean('is_unlisted')->default(false)->after('product_id');
        });

        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->boolean('is_unlisted')->default(false)->after('is_custom');
        });

        Schema::table('held_sale_items', function (Blueprint $table) {
            $table->boolean('is_unlisted')->default(false)->after('product_bundle_id');
            // A held unlisted line has a unit of measure and nothing else to
            // recover it from — there is no product to fall back to — so the
            // held snapshot has to carry it or a resumed sale loses the "KG".
            $table->foreignId('unit_id')->nullable()->after('is_unlisted')->constrained('unit_of_measures')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('held_sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn('is_unlisted');
        });

        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->dropColumn('is_unlisted');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropColumn('is_unlisted');
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('pos_unlisted_items_enabled');
        });
    }
};
