<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A default discount on an unlisted item code (2026_12_14_000004), next to its
 * default price: ringing the code up puts it on the line straight away, even
 * when the price is only typed afterwards.
 *
 * `default_discount_type` is the line discount's own pair of kinds: 'percentage'
 * (10 = 10% of the line) or 'fixed' (an amount off EACH unit, the way
 * InvoiceService::computeLineDiscount() reads a fixed discount). Both null =
 * no discount. The cashier can still change or clear it on the line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unlisted_item_codes', function (Blueprint $table): void {
            $table->string('default_discount_type', 20)->nullable()->after('default_price');
            $table->decimal('default_discount_value', 12, 2)->nullable()->after('default_discount_type');
        });
    }

    public function down(): void
    {
        Schema::table('unlisted_item_codes', function (Blueprint $table): void {
            $table->dropColumn(['default_discount_type', 'default_discount_value']);
        });
    }
};
