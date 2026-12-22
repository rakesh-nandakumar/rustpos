<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_period_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('period', 32);
            $table->string('scope_signature', 64);
            $table->json('filters');
            $table->json('snapshot');
            $table->string('source_signature', 64);
            $table->string('status', 16)->default('closed');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->foreignId('previous_id')->nullable()->constrained('finance_period_snapshots')->restrictOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'starts_on', 'ends_on'], 'finance_period_range_index');
        });

        Schema::create('finance_period_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('snapshot_id')->constrained('finance_period_snapshots')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->unique(['snapshot_id', 'branch_id']);
            $table->index(['tenant_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        foreach (['finance_period_branches', 'finance_period_snapshots'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot roll back financial period tables containing tenant data. Preserve a verified backup and use an explicit data-preserving migration.');
            }
        }
        Schema::dropIfExists('finance_period_branches');
        Schema::dropIfExists('finance_period_snapshots');
    }
};
