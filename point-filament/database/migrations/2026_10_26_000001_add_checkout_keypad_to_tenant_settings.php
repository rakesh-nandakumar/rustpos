<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control → POS → "Checkout keypad", for the touchscreen layout.
 *
 * On (the default, so every tenant keeps the checkout it has today): the
 * checkout sheet opens wide, with taking the money in a column of its own -
 * the amount's keypad and one-tap cash amounts beside the sale details.
 * Off: the checkout is the one narrow column it used to be - payment sits with
 * everything else, the amount is typed, and Exact fills in what is owed.
 * Keyboard billing has its own payment panel and is not affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('pos_checkout_keypad')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('pos_checkout_keypad');
        });
    }
};
