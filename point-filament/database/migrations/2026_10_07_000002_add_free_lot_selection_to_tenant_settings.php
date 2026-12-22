<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control → POS → "Cashiers may pick any lot".
 *
 * On (the default, for every tenant): at the till a batch-tracked product may
 * be sold from ANY lot that still has stock - older or newer, cheaper or
 * dearer - so a customer's quantity can be split across lots at their own
 * prices, and no lot is ever greyed out for not being "the next one to sell".
 * Off: the old rule - only the next lot to sell (soonest expiry for
 * expiry-tracked products, oldest receipt otherwise) can be picked, unless the
 * cashier holds the inventory_batches.override permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('pos_free_lot_selection')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('pos_free_lot_selection');
        });
    }
};
