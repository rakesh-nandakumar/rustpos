<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer side of the credit-limit feature already built for suppliers
 * (see Supplier::$credit_limit / SupplierService::isOverLimit()). `allow_credit`
 * gates whether this customer may leave anything unpaid at all; `credit_limit`
 * caps how much they may owe across open invoices and sales orders at once,
 * with 0 meaning no limit — the exact same convention `suppliers.credit_limit`
 * already uses.
 *
 * `allow_credit` defaults to true (not false): every customer in this system
 * has always been able to leave an invoice unpaid, with no gate at all. This
 * feature adds the ability to CAP or DENY that per customer; it must not
 * retroactively cut off every existing customer's standing credit the moment
 * it ships. A tenant that wants the stricter "off unless explicitly allowed"
 * posture sets it per customer going forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('allow_credit')->default(true)->after('is_active');
            $table->decimal('credit_limit', 12, 2)->default(0)->after('allow_credit');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['allow_credit', 'credit_limit']);
        });
    }
};
