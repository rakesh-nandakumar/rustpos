<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control → POS → "Credit sales": whether the till may complete a sale
 * that leaves something owing on a registered customer's account.
 *
 * Off for every tenant (existing and new) until a landlord switches it on. The
 * per-customer side of the rule — customers.allow_credit (on by default) and
 * customers.credit_limit (0 = no limit) — already exists, so once a tenant is
 * switched on, every customer they already have can buy on credit straight
 * away, within their own limit. See PosSettings::creditSalesEnabled().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenant_settings', 'pos_credit_sales_enabled')) {
            return;
        }

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('pos_credit_sales_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tenant_settings', 'pos_credit_sales_enabled')) {
            return;
        }

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('pos_credit_sales_enabled');
        });
    }
};
