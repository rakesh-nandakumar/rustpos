<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date')->index();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('branch_id')->nullable()->index();
            $table->integer('stock_quantity')->default(0);
            $table->decimal('stock_value', 10, 2)->default(0);
            $table->integer('reorder_level')->nullable();
            $table->decimal('sale_price_min', 10, 2)->nullable();
            $table->decimal('sale_price_max', 10, 2)->nullable();
            $table->timestamps();
            
            $table->index(['snapshot_date', 'branch_id']);
            $table->index(['snapshot_date', 'product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_snapshots');
    }
};
