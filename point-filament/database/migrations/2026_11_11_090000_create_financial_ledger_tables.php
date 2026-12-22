<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name');
            $table->string('type', 24);
            $table->string('normal_balance', 6);
            $table->string('classification', 48)->index();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('finance_journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('accounting_date');
            $table->string('status', 16)->default('posted');
            $table->string('source_type', 120);
            $table->string('source_id', 80);
            $table->string('source_signature', 64)->nullable();
            $table->string('idempotency_key', 160);
            $table->foreignId('reversal_of_id')->nullable()->constrained('finance_journal_entries')->restrictOnDelete();
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key'], 'finance_journal_idempotency_unique');
            $table->unique('reversal_of_id');
            $table->index(['tenant_id', 'branch_id', 'accounting_date'], 'finance_journal_period_index');
            $table->index(['tenant_id', 'source_type', 'source_id'], 'finance_journal_source_index');
        });

        Schema::create('finance_journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained('finance_journal_entries')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->decimal('debit', 16, 2)->default(0);
            $table->decimal('credit', 16, 2)->default(0);
            $table->string('description')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'account_id']);
        });

        Schema::create('finance_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->foreignId('offset_account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->date('recognition_date');
            $table->decimal('amount', 16, 2);
            $table->string('description');
            $table->string('attachment_path')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_status', 16)->default('unpaid');
            $table->string('status', 16)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('finance_journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'recognition_date'], 'finance_documents_period_index');
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['finance_documents', 'finance_journal_lines', 'finance_journal_entries', 'finance_accounts'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot roll back financial tables containing tenant data. Preserve a verified backup and use an explicit data-preserving migration.');
            }
        }
        Schema::dropIfExists('finance_documents');
        Schema::dropIfExists('finance_journal_lines');
        Schema::dropIfExists('finance_journal_entries');
        Schema::dropIfExists('finance_accounts');
    }
};
