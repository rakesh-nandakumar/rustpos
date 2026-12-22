<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cheque Writer: printing onto the bank's own cheque leaves, and a register of
 * what was printed. See docs/cheque-writer.md.
 *
 *  - `cheque_accounts`: the bank accounts cheques are drawn on, with how this
 *    business's printer takes that bank's leaf (`feed`, the overall nudge, and
 *    a nudge per field).
 *  - `cheques`: one row per leaf written. What was printed is copied onto the
 *    row (bank, branch, account number, words), so a later change to the
 *    account never rewrites an issued cheque. `active_number` is the cheque
 *    number while the cheque stands and NULL once cancelled, so one number can
 *    only be issued once at a time per account.
 *
 * It does not touch supplier payments, ledgers or till cash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cheque_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('bank_key', 30);
            // The bank's name at the time, or the typed one when it is not listed.
            $table->string('bank_name', 100);
            $table->string('branch_name', 100)->nullable();
            $table->string('account_number', 40);
            $table->string('account_name', 100)->nullable();
            // The "company seal": printed above the signature when asked for.
            $table->string('seal_text', 200)->nullable();
            $table->string('last_cheque_number', 20)->nullable();
            // The leaf already has "20" printed in the year boxes.
            $table->boolean('century_printed')->default(false);
            $table->string('feed', 20)->default('cheque');
            $table->decimal('offset_x', 5, 1)->default(0);
            $table->decimal('offset_y', 5, 1)->default(0);
            $table->json('field_offsets')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'bank_key', 'account_number']);
        });

        Schema::create('cheques', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('cheque_account_id')->constrained('cheque_accounts')->restrictOnDelete();
            $table->string('bank_key', 30);
            $table->string('bank_name', 100);
            $table->string('branch_name', 100)->nullable();
            $table->string('account_number', 40);
            $table->string('cheque_number', 20);
            $table->string('active_number', 20)->nullable();
            $table->date('cheque_date');
            $table->string('payee', 150);
            $table->decimal('amount', 14, 2);
            $table->string('amount_in_words', 255);
            $table->string('details', 255)->nullable();
            $table->boolean('is_account_payee')->default(true);
            $table->boolean('is_crossed')->default(true);
            $table->boolean('has_company_seal')->default(false);
            $table->boolean('four_digit_year')->default(false);
            $table->string('status', 20)->default('issued');
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('print_count')->default(0);
            $table->timestamp('last_printed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'cheque_account_id', 'active_number'], 'cheques_active_number_unique');
            $table->index(['tenant_id', 'cheque_date']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cheques');
        Schema::dropIfExists('cheque_accounts');
    }
};
