<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->string('payment_number', 50);
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('status', 20);
            $table->date('settled_date')->nullable();
            $table->string('reference', 200)->nullable();
            $table->string('invoice_reference', 200)->nullable();
            $table->string('payee', 150)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account', 100)->nullable();
            $table->string('cheque_number', 50)->nullable();
            $table->string('cheque_bank', 100)->nullable();
            $table->string('cheque_branch', 100)->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('active_cheque_key', 64)->nullable();
            $table->text('status_reason')->nullable();
            $table->text('notes')->nullable();
            $table->json('custom_fields')->nullable();
            $table->string('attachment_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'payment_number']);
            $table->unique(['tenant_id', 'active_cheque_key']);
            $table->index(['tenant_id', 'branch_id', 'payment_date']);
            $table->index(['tenant_id', 'status', 'cheque_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payments');
    }
};
