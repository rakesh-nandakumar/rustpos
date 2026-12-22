<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cash advance on a sales order enters the till drawer the moment it is
 * taken, not when the order is eventually invoiced — see
 * SalesOrderService::syncPayments(). This column pins each cash advance to the
 * `cash_movements` ledger row it produced, so an advance later removed from
 * the order can find and reverse exactly the movement it made. Null for every
 * non-cash tender (card, bank, cheque, credit note), which never touch the
 * drawer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_payments', function (Blueprint $table) {
            $table->foreignId('cash_movement_id')
                ->nullable()
                ->after('credit_note_id')
                ->constrained('cash_movements')
                ->cascadeOnUpdate()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_movement_id');
        });
    }
};
