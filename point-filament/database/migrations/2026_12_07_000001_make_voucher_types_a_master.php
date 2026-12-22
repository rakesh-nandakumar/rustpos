<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Voucher types become a master the business maintains itself (Promotions &
 * Loyalty → Voucher Types) instead of a fixed seeded list.
 *
 * Each type now carries the defaults a voucher of that type starts from, so
 * a voucher (in the back office, or issued on the spot at the till) is filled
 * in by picking its type. A voucher keeps its own copy of every value: changing
 * a type later never changes vouchers already issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_types', function (Blueprint $table) {
            $table->string('description', 500)->nullable()->after('name');
            $table->foreignId('discount_type_id')->nullable()->after('is_balance_based')
                ->constrained('discount_types')->nullOnDelete();
            // Rate-based types: the discount (amount or %). Balance-based
            // types: the value loaded on the voucher.
            $table->decimal('default_value', 12, 2)->default(0)->after('discount_type_id');
            $table->decimal('minimum_purchase', 12, 2)->default(0)->after('default_value');
            $table->decimal('maximum_discount', 12, 2)->nullable()->after('minimum_purchase');
            $table->unsignedInteger('usage_limit')->nullable()->after('maximum_discount');
            // How long a voucher of this type stays valid after it is issued;
            // null = no end date.
            $table->unsignedInteger('validity_days')->nullable()->after('usage_limit');
            $table->boolean('is_partial_redemption')->default(false)->after('validity_days');
            $table->boolean('is_stackable')->default(false)->after('is_partial_redemption');
            $table->boolean('is_active')->default(true)->after('is_stackable');
        });

        // Existing types start from the same defaults a new workspace is
        // seeded with: a rate-based type takes a fixed amount off, a
        // balance-based one can be spent a little at a time.
        DB::table('voucher_types')->where('is_balance_based', false)->whereNull('discount_type_id')->update([
            'discount_type_id' => DB::raw("(select dt.id from discount_types dt where dt.code = 'fixed' and dt.tenant_id = voucher_types.tenant_id limit 1)"),
        ]);
        DB::table('voucher_types')->where('is_balance_based', true)->update(['is_partial_redemption' => true]);
    }

    public function down(): void
    {
        Schema::table('voucher_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_type_id');
            $table->dropColumn([
                'description', 'default_value', 'minimum_purchase', 'maximum_discount', 'usage_limit',
                'validity_days', 'is_partial_redemption', 'is_stackable', 'is_active',
            ]);
        });
    }
};
