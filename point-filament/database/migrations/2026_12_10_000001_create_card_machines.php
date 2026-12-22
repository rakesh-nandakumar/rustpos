<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card machines: the bank's card terminals at the counter, kept the way a till
 * keeps its drawer, except that nothing is counted by hand and nothing opens
 * or closes. See docs/card-machines.md.
 *
 *  - `card_machines`: the master. One row per terminal, in a branch, with the
 *    bank's own identifiers (terminal ID / merchant ID) so a settlement slip
 *    or a bank statement line can be matched to it.
 *  - `card_machine_movements`: the machine's ledger, one row per change. Its
 *    expected balance (what the bank should still settle) is always the sum of
 *    this ledger, never a stored figure: card sales in; reversals, refunds and
 *    settlements out; adjustments and settlement variances either way.
 *  - `card_machine_settlements`: each batch settled (or money withdrawn) off a
 *    machine, with what the ledger expected, what the bank settled, the
 *    difference and why, and any bank commission taken.
 *  - `transactions.card_machine_id` / `returns.card_machine_id`: the machine a
 *    card payment was taken on, or a card refund given back through.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_machines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('identifier', 20); // CM-0001
            $table->string('name', 100);
            $table->foreignId('branch_id')->nullable()->constrained('warehouses')->nullOnDelete();
            // The acquiring bank / provider ("Commercial Bank", "Sampath").
            $table->string('provider', 100)->nullable();
            // The bank's identifiers, printed on every slip.
            $table->string('terminal_id', 50)->nullable();
            $table->string('merchant_id', 50)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'identifier']);
            $table->index(['branch_id', 'is_active']);
        });

        Schema::create('card_machine_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('settlement_number', 30);
            $table->foreignId('card_machine_id')->constrained('card_machines')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('warehouses')->nullOnDelete();
            // The terminal's own batch number, from its settlement slip.
            $table->string('batch_number', 50)->nullable();
            // Frozen as at settling: the ledger's balance at that moment.
            $table->decimal('expected_amount', 12, 2);
            // What the terminal / bank settled.
            $table->decimal('settled_amount', 12, 2);
            // settled - expected.
            $table->decimal('variance', 12, 2)->default(0);
            // A shortfall left on the machine for the next settlement (a late
            // sale that fell into the next batch) rather than written off.
            $table->decimal('carried_forward', 12, 2)->default(0);
            // The bank's commission (MDR), and what reaches the bank account.
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2);
            $table->string('reason', 40)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('bank_reference', 100)->nullable();
            $table->timestamp('settled_at');
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'settlement_number']);
            $table->index(['card_machine_id', 'settled_at']);
        });

        Schema::create('card_machine_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->foreignId('card_machine_id')->constrained('card_machines')->restrictOnDelete();
            $table->enum('type', ['in', 'out']);
            $table->enum('source', ['sale', 'reversal', 'refund', 'adjustment', 'settlement', 'variance']);
            $table->decimal('amount', 12, 2);
            $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('return_id')->nullable()->constrained('returns')->nullOnDelete();
            $table->foreignId('settlement_id')->nullable()->constrained('card_machine_settlements')->nullOnDelete();
            // The till shift the card was taken on, for its Z-report.
            $table->foreignId('pos_session_id')->nullable()->constrained('pos_sessions')->nullOnDelete();
            $table->string('reason', 40)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['card_machine_id', 'created_at']);
            $table->index(['card_machine_id', 'source']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('card_machine_id')->nullable()->after('payment_method_id')
                ->constrained('card_machines')->nullOnDelete();
        });

        Schema::table('returns', function (Blueprint $table) {
            $table->foreignId('card_machine_id')->nullable()->after('refund_method_id')
                ->constrained('card_machines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_machine_id');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_machine_id');
        });

        Schema::dropIfExists('card_machine_movements');
        Schema::dropIfExists('card_machine_settlements');
        Schema::dropIfExists('card_machines');
    }
};
