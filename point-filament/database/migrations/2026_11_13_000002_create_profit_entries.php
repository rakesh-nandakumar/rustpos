<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['expense_categories', 'other_income_categories'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('name', 100);
                $table->string('code', 30)->nullable();
                $table->string('classification', 30);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'name']);
                $table->unique(['tenant_id', 'code']);
            });
        }
        foreach (['expenses' => 'expense', 'other_incomes' => 'income'] as $name => $kind) {
            Schema::create($name, function (Blueprint $table) use ($kind): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
                $table->foreignId('category_id')->constrained($kind === 'expense' ? 'expense_categories' : 'other_income_categories')->restrictOnDelete();
                $table->decimal('amount', 18, 2);
                $table->date($kind.'_date');
                $table->string('reference', 100)->nullable();
                $table->text('description')->nullable();
                $table->string('payment_status', 16);
                $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->restrictOnDelete();
                $table->string('attachment_path')->nullable();
                if ($kind === 'expense') {
                    $table->boolean('is_template')->default(false);
                    $table->boolean('is_active')->default(true);
                    $table->string('recurrence', 10)->nullable();
                    $table->date('next_occurrence_date')->nullable();
                    $table->foreignId('template_id')->nullable()->constrained('expenses')->restrictOnDelete();
                    // Kept separately from the editable incurred date. Deleting
                    // or rescheduling an occurrence must not generate it twice.
                    $table->date('occurrence_date')->nullable();
                    $table->unique(['tenant_id', 'template_id', 'occurrence_date'], 'expenses_occurrence_unique');
                    $table->index(['tenant_id', 'is_template', 'next_occurrence_date']);
                }
                $table->timestamps();
                $table->softDeletes();
                $table->index(['tenant_id', 'branch_id', $kind.'_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('other_incomes');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('other_income_categories');
        Schema::dropIfExists('expense_categories');
    }
};
