<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grn_prn_credit_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->foreignId('grn_prn_credit_id')->constrained('grn_prn_credits')->restrictOnDelete();
            $table->foreignId('return_grn_item_id')->constrained('return_grn_items')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 14, 2);
            $table->timestamps();
            $table->unique(['grn_prn_credit_id', 'return_grn_item_id'], 'prn_credit_item_unique');
            $table->index('return_grn_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grn_prn_credit_items');
    }
};
