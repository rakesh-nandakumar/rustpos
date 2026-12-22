<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_boms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('production_bom_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('production_bom_id')->constrained('production_boms')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity_per_unit', 16, 4);
            $table->timestamps();
            $table->unique(['production_bom_id', 'product_id'], 'production_bom_component_unique');
        });

        Schema::create('production_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('production_bom_id')->constrained('production_boms')->restrictOnDelete();
            $table->decimal('planned_quantity', 16, 4);
            $table->decimal('completed_quantity', 16, 4)->default(0);
            $table->decimal('scrap_quantity', 16, 4)->default(0);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'status'], 'production_order_scope_index');
        });

        Schema::create('production_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('finished_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('output_batch_id')->nullable()->constrained('stock_batches')->restrictOnDelete();
            $table->json('output_serial_ids')->nullable();
            $table->decimal('completed_quantity', 16, 4);
            $table->decimal('scrap_quantity', 16, 4)->default(0);
            $table->decimal('materials_cost', 18, 2)->nullable();
            $table->decimal('labor_cost', 18, 2)->default(0);
            $table->decimal('overhead_cost', 18, 2)->default(0);
            $table->decimal('total_cost', 18, 2)->nullable();
            $table->decimal('unit_cost', 18, 6)->nullable();
            $table->boolean('cost_known')->default(false);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'created_at'], 'production_run_scope_index');
        });

        Schema::create('production_material_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('production_run_id')->constrained('production_runs')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('stock_batch_id')->constrained('stock_batches')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('unit_cost', 18, 6)->nullable();
            $table->decimal('extended_cost', 18, 2)->nullable();
            $table->boolean('cost_known')->default(false);
            $table->json('serial_ids')->nullable();
            $table->timestamps();
        });

        $rows = [
            ['production_material', 'Production material consumption', 'out', 160],
            ['production_output', 'Production completed goods', 'in', 170],
            ['production_material_reversal', 'Production material reversal', 'in', 180],
            ['production_output_reversal', 'Production output reversal', 'out', 190],
        ];
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($rows as [$code, $name, $direction, $sort]) {
                DB::table('movement_types')->insertOrIgnore([
                    'tenant_id' => $tenantId, 'code' => $code, 'name' => $name,
                    'direction' => $direction, 'sort_order' => $sort, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (['production_material_allocations', 'production_runs', 'production_orders', 'production_bom_items', 'production_boms'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot roll back production tables containing tenant data. Preserve a verified backup and use an explicit data-preserving migration.');
            }
        }
        Schema::dropIfExists('production_material_allocations');
        Schema::dropIfExists('production_runs');
        Schema::dropIfExists('production_orders');
        Schema::dropIfExists('production_bom_items');
        Schema::dropIfExists('production_boms');
        // Existing stock movements retain their movement type references.
    }
};
