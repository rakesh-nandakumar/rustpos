<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `returns.exchange_cash_back`: the part of an exchange return the replacement
 * did not cover, given back in cash with approval (App\Services\Returns\PosExchange).
 * Null or 0: the replacement covered the whole return amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('returns', 'exchange_cash_back')) {
            Schema::table('returns', function (Blueprint $table) {
                $table->decimal('exchange_cash_back', 15, 2)->nullable()->after('exchange_invoice_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('returns', 'exchange_cash_back')) {
            Schema::table('returns', function (Blueprint $table) {
                $table->dropColumn('exchange_cash_back');
            });
        }
    }
};
