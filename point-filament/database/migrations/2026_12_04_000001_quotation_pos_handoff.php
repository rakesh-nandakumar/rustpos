<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quotations are completed at the till instead of being invoiced directly:
 *
 * - a quotation may be for no customer (a walk-in);
 * - a line may be an unlisted item (no catalogue product, as at the POS);
 * - "Send to POS" parks the quotation as a held sale at its branch, and the
 *   quotation remembers which one so the till can honour the quoted prices
 *   and mark the quotation invoiced when that sale is checked out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->foreignId('held_sale_id')->nullable()->after('converted_invoice_id')->constrained('held_sales')->nullOnDelete();
            $table->timestamp('sent_to_pos_at')->nullable()->after('held_sale_id');
        });

        Schema::table('quotation_items', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
            $table->boolean('is_unlisted')->default(false)->after('product_id');
            $table->foreignId('unit_id')->nullable()->after('is_unlisted')->constrained('unit_of_measures')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotation_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn('is_unlisted');
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('held_sale_id');
            $table->dropColumn('sent_to_pos_at');
        });
    }
};
