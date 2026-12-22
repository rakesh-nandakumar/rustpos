<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refund With Exchange at the till (App\Services\Returns\PosExchange).
 *
 *   - `returns.exchange_invoice_id`: the replacement sale an exchange return
 *     paid towards. Unique, so one return can only ever be spent on one sale.
 *     No foreign key: adding one makes SQLite rebuild `returns`, which the
 *     reporting views read (see the test setup notes), and the link is only
 *     ever written by PosExchange inside the checkout transaction.
 *   - `held_sales.exchange`: the return staged on a held bill (what comes
 *     back, how, and the credit it gives), so a held exchange resumes whole.
 *
 * Both columns are new and nullable: existing rows mean "not an exchange".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('returns', 'exchange_invoice_id')) {
            Schema::table('returns', function (Blueprint $table) {
                $table->unsignedBigInteger('exchange_invoice_id')->nullable()->after('refund_amount');
                $table->unique('exchange_invoice_id', 'returns_exchange_invoice_id_unique');
            });
        }

        if (! Schema::hasColumn('held_sales', 'exchange')) {
            Schema::table('held_sales', function (Blueprint $table) {
                $table->json('exchange')->nullable()->after('note');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('returns', 'exchange_invoice_id')) {
            Schema::table('returns', function (Blueprint $table) {
                $table->dropUnique('returns_exchange_invoice_id_unique');
                $table->dropColumn('exchange_invoice_id');
            });
        }

        if (Schema::hasColumn('held_sales', 'exchange')) {
            Schema::table('held_sales', function (Blueprint $table) {
                $table->dropColumn('exchange');
            });
        }
    }
};
